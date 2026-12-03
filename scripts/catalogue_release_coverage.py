"""Report observed dataset coverage without certifying unread PDF tables."""
import collections
import json
from pathlib import Path

base = Path(__file__).resolve().parents[1]
data = json.loads((base / 'data/catalogue/releases/catalogue-review-2026.12.02.1/dataset.json').read_text('utf8'))
models = {row['model_key']: row for row in data['models']}
counts = collections.defaultdict(collections.Counter)
pages = collections.defaultdict(set)
for row in data['statements']:
    source = models[row['model_key']]['source_sha256']
    counts[source][row['kind']] += 1
    if row['kind'] != 'mention':
        pages[source].add(row['pdf_page'])
lines = ['# Độ phủ dataset catalogue theo PDF', '',
         'Đếm các dòng đã có trong snapshot MySQL Local; không xác nhận đã đọc hết bảng PDF. Các trang còn lại phải đối chiếu/OCR. Số bảng chưa có thống kê đáng tin cậy được ghi chưa đo.', '',
         '| Nguồn | PDF | Trang | Trang có fact đối chứng | Specs | Features | Relations | Mentions | Bảng chưa trích |',
         '|---|---|---:|---:|---:|---:|---:|---:|---|']
for source in data['sources']:
    key = source['sha256']
    c = counts[key]
    lines.append(f"| {source['source_code']} | {source['filename']} | {source['page_count']} | {len(pages[key])} | {c['spec']} | {c['feature']} | {c['relation']} | {c['mention']} | Chưa đo; cần duyệt toàn bộ bảng |")
lines += ['', 'Daikin: chưa có PDF trong bộ nguồn này. Không tạo adapter/giá trị được tuyên bố đã xác minh cho nguồn chưa có.',
          '', 'Trạng thái công bố: toàn bộ statement needs_review. Mã model có scope khác nhau có thể có nhiều danh tính; không dùng tổng số model làm số SKU bán hàng.']
(base / 'docs/audits/catalogue-pdf-coverage.md').write_text('\n'.join(lines)+'\n', encoding='utf8')
print('coverage sources:', len(data['sources']))
