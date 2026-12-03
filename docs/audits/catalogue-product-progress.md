# Catalogue dossier — tiến độ kiểm chứng 02-12-2026

**Cập nhật 03-12-2026:** trạng thái phát hành, push và clone remote mới nhất ở [catalogue-release-v1.33.21.md](catalogue-release-v1.33.21.md). Các mục chưa push/chưa clone dưới đây là lịch sử vòng trước.

## Cập nhật v2 — thay thế blocker backup/503 cũ bên dưới

- Backup MySQL: `storage/app/private/catalogue-backups/local-before-v2-20261202.sql`, 387.723.378 bytes; SHA-256 `d6abe3ed0f700334098db13ed11e13f3c45e966e0d2994026dd6d9e6d83e78a5`. Restore thử thành công vào DB riêng `codex_catalogue_restore_20261202`.
- Sau migrate+ingest Local, mọi giá trị Product (378), CatalogSource (212), CatalogModel (36.453), CatalogModelField (656.507), SiteSetting (234) khớp bản restore. Bằng chứng private: `parity-after-migrate-ingest.json`.
- Đã chạy ba migration dossier Local. `php scripts/catalogue_local_smoke.php`: request qua Laravel kernel với SuperAdmin có sẵn trả HTTP 200, có tiêu đề và không 503. Không tạo tài khoản/token mới.
- Khóa danh tính dùng model nguyên văn thay lookup bỏ dấu câu; 3.243 danh tính thay 3.228. Tất cả 7.500 statement vẫn needs_review, không tạo Product.
- Gói `data/catalogue/releases/catalogue-review-2026.12.02.1/` lấy từ MySQL Local; manifest có số lượng theo hãng và fingerprint logic `6b74fa75cd409ded0288775398724d1557ff01282b2ea2ba0fab1d501965b532`.
- Trên bản restore MySQL có legacy: apply 12.072 dòng, verify PASS; lần hai 0 insert/12.072 unchanged/0 conflict. Receipt chỉ ghi sau verify trong transaction. Runbook `docs/catalogue-dataset-release.md`.
- MySQL trống `codex_catalogue_clean_20261202`: migrate → apply → verify PASS, 12.072 dòng và cùng fingerprint. Đây là DB sạch từ working tree hiện tại, chưa phải clone từ remote (A19 vẫn chưa đạt).
- Test mới nhất: 8 passed/50 assertions. Reader độc lập so ba file xuất MySQL mới: PASS/12.072 dòng. Các checksum ở bảng cũ phía dưới thuộc file SQLite trước đây; dùng kết quả script reader mới để lấy checksum MySQL hiện tại.
- Commit/push/remote clone chưa thực hiện, version vẫn 1.33.20. A18 có gói trong working tree, chưa coi là phát hành Git. A23: Chưa kiểm chứng trên live.
- PDF dependency để duyệt/công bố chưa có locator bất biến bàn giao; extraction đầy đủ và A01–A17 còn PARTIAL. Gói review nạp không cần PDF/OCR, nhưng không thể dùng để tự công bố Product. Những mục dưới đây ghi lịch sử vòng trước.

Baseline: main, 5b0cf9ef470f24f77d5df8f7bec8609374124f72, VERSION 1.33.20. Thay đổi chưa commit/tag/push. Kế hoạch: `catalogue-product-locked-plan.md`.

## Đã thực hiện

- Tạo bảng dossier riêng: nguồn, model, statement, trang, batch và audit duyệt; quyền view/import/export/review. Không thay Product ID/SKU/slug hoặc nạp Product từ regex.
- Thêm `/admin/catalogue-dossier`: upload, preview, kiểm tra toàn vẹn, nhập transaction, export CSV/XLSX/JSON, chọn Product, duyệt liên kết và từng statement. Chuỗi `unresolved_mention` bị chặn công bố.
- Public detail, search và compare đọc thông tin được duyệt. Các statement cùng điều kiện từ nhiều nguồn được giữ song song trên compare.
- Sửa lỗi CSV MIME ở form, thiếu WithPagination, JSON tọa độ bị encode hai lần, tên export trùng trong cùng giây, thiếu trạng thái hoàn tất cố định trên màn hình. Preview state được khóa trong Livewire; tệp được lưu private và so lại checksum trước khi nhập.
- Thêm chặn đường dẫn PDF ngoài thư mục nguồn; kiểm tra file XLSX thật, giới hạn archive/cells và cấm formula qua SpreadsheetFileGuard hiện hữu.

## Bằng chứng

| Phép kiểm | Kết quả | Phạm vi |
|---|---|---|
| `php artisan test --no-ansi` | 804 passed, 1 skipped; 4.818 assertions | Trước các sửa cuối của dossier; không coi là full-suite của snapshot cuối |
| `npm run test:browser:isolated` | 87 passed, 2 skipped | 89 kịch bản regression hiện hữu, trước khi thêm spec dossier |
| `vendor/bin/phpunit tests/Feature/CatalogueProductExchangeTest.php --testdox` | 7 passed; 45 assertions | Round-trip toàn bộ snapshot/regions, quyền, HTTP admin, checksum preview, workbook rỗng, public/search/compare |
| `npm run build` | PASS | Vite build đã tạo assets/manifest mới |
| `python scripts/verify_catalogue_dossier_exports.py artifacts/catalogue-dossier-exports` | PASS | Reader Python/ZIP/XML độc lập so toàn bộ 12.057 bản ghi giữa ba file |
| Migrate/ingest thật | PASS trên SQLite cô lập | DB riêng trong TEMP, không phải DB MySQL đang phục vụ Local |
| Dry-run ingest sau sửa đường dẫn nguồn | PASS | Kiểm tra SHA-256 của PDF thật so survey |
| `npx playwright test tests/browser/catalogue-dossier.spec.ts` | 1 passed (1,3 phút) | Trình duyệt thật: export/upload/preview/commit workbook rỗng ở cả CSV/XLSX/JSON |

Kho kiểm chứng có 28 nguồn, 1.301 trang, 3.228 danh tính model, 7.500 statement. Trong đó 3.295 dòng là specs/features/relations của bộ đối chứng, 4.205 dòng là lượt mention chưa xác minh. Tất cả ở `needs_review`, không có statement approved. 3.228 không phải số SKU/sản phẩm đã xác nhận.

Ba file thật do `catalogue:dossier-export` gọi CatalogueProductExchange trên DB cô lập xuất ra nằm ở `artifacts/catalogue-dossier-exports/`. Đây là dữ liệu review, không phải sản phẩm đã duyệt để phát hành.

| File | SHA-256 |
|---|---|
| catalogue-dossier-v1.csv | db3c0d559cc9057d6f0b7cdfa42f620b16208cbfe57402a7348d4fa6fa8662b6 |
| catalogue-dossier-v1.xlsx | b41fc3003eaff7cb2cc997e7591187df3879011798f8c24ff9fd8ea1eea8b527 |
| catalogue-dossier-v1.json | 179265016fcbee99423ab6116193a44752ef324e4be331ceeb8a7ddd07536522 |

## Chưa đủ bằng chứng để nghiệm thu toàn bộ

- MySQL Local chưa được migrate: các lệnh dump bị automatic approval review từ chối với lý do công cụ trả về `blocked by policy`, không có lý do chi tiết hơn. Chưa có dump/restore proof cho thay đổi này.
- Chưa chạy fresh clone validation, MySQL concurrency hoặc round-trip toàn bộ bộ đối chứng vào ba database sạch riêng. Test tự động round-trip hiện dùng fixture; so file thật bằng reader độc lập đã đạt.
- Chưa hoàn tất ma trận A01–A17, review responsive cho dữ liệu dossier có model dài, chức năng lọc export, alias và quy trình giải quyết mọi xung đột.
- Survey phân loại trang và tìm tọa độ ứng viên; không phải trích xuất toàn bộ ô bảng. 387 trang bị đánh dấu cần image review; cần kiểm chứng OCR/table theo từng PDF. Daikin chưa có PDF trong bộ nguồn này.
- Chưa kiểm chứng migration nâng cấp/rollback trên bản sao MySQL dữ liệu cũ. Rollback cố ý chặn khi dossier có dữ liệu.

Verdict: phần mềm PARTIAL, độ phủ catalogue PARTIAL, dữ liệu công khai NOT_READY. Chưa tăng version hay phát hành. Giữ các PDF và bộ đối chứng ngoài Git; DEPLOY.md ghi quy trình backup/migration và review.
