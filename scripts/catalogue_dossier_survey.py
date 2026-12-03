"""Read every supplied PDF page and emit a private review manifest.

Requires PyMuPDF. This script never creates Product or verified facts.
"""

import argparse
import csv
import hashlib
import json
from collections import defaultdict
from pathlib import Path

import fitz


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("catalogue_root", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    root = args.catalogue_root.resolve()
    sources_path = root / "data" / "Sources.csv"
    sources = list(csv.DictReader(sources_path.open(encoding="utf-8-sig", newline="")))
    by_hash = {row["sha256"].lower(): row for row in sources}
    candidates: dict[tuple[str, int], set[str]] = defaultdict(set)
    for name in ("Specs.csv", "Features.csv", "Relations.csv"):
        with (root / "data" / name).open(encoding="utf-8-sig", newline="") as stream:
            for row in csv.DictReader(stream):
                candidates[(row["source"], int(row["page"]))].add(row["model"])

    files = []
    for path in sorted((root / "Catalogue pdf").rglob("*.pdf")):
        digest = hashlib.sha256(path.read_bytes()).hexdigest()
        source = by_hash.get(digest)
        source_code = source["source"] if source else "F28"
        document = fitz.open(path)
        pages = []
        for index, page in enumerate(document):
            text = page.get_text("text")
            lowered = text.casefold()
            if len(text.strip()) < 100:
                kind = "image_review_required"
            elif any(term in lowered for term in ("combination", "bảng kết nối", "kết hợp", "connectable")):
                kind = "combination_candidate"
            elif any(term in lowered for term in ("feature", "tính năng", "chức năng", "đặc tính")):
                kind = "feature_candidate"
            elif any(term in lowered for term in ("specification", "thông số", "capacity", "công suất")):
                kind = "technical_candidate"
            else:
                kind = "marketing_or_other"
            regions = {}
            for model in sorted(candidates[(source_code, index + 1)]):
                rects = page.search_for(model, quads=False)
                if rects:
                    regions[model] = [round(value, 2) for value in rects[0]]
            pages.append({
                "pdf_page": index + 1,
                "native_chars": len(text),
                "image_count": len(page.get_images(full=False)),
                "page_kind": kind,
                "model_regions": regions,
            })
        files.append({
            "source_code": source_code,
            "sha256": digest,
            "relative_path": path.relative_to(root).as_posix(),
            "filename": path.name,
            "brand": source["brand"] if source else "Panasonic",
            "catalog_title": source["catalog"] if source else "Chưa đối chiếu ấn bản",
            "market": source["market"] if source else "Chưa xác định",
            "page_count": len(document),
            "pages": pages,
            "reference_matched": source is not None,
        })
    if len(files) != len(list((root / "Catalogue pdf").rglob("*.pdf"))):
        raise RuntimeError("PDF inventory changed during survey.")
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(
        json.dumps({"schema_version": 1, "files": files}, ensure_ascii=False, separators=(",", ":")),
        encoding="utf-8",
    )
    print(json.dumps({
        "pdfs": len(files),
        "pages": sum(item["page_count"] for item in files),
        "matched_sources": sum(item["reference_matched"] for item in files),
        "needs_review_pages": sum(page["page_kind"] == "image_review_required"
                                  for item in files for page in item["pages"]),
        "output": str(args.output),
    }, ensure_ascii=False))


if __name__ == "__main__":
    main()
