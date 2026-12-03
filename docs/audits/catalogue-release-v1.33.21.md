# Bằng chứng phát hành v1.33.21 — 03-12-2026

## Phạm vi thực sự

Code module, bản sửa 503 và dataset review được phát hành cùng nhau. Dataset không phải toàn bộ sản phẩm catalogue đã xác minh để công bố. 3.243 danh tính gồm vai trò và ứng viên, không phải SKU. 7.500 statement gồm 3.295 facts đối chứng và 4.205 mentions. Tất cả needs_review. PDF gốc 1,1 GB chưa được bàn giao qua Git/kho bất biến; phải cung cấp riêng trước xét duyệt. Không bỏ guard để né thiếu nguồn.

## Kết quả đã chạy

| Gate | Kết quả và bằng chứng |
|---|---|
| Backup/restore Local | Dump 387.723.378 bytes, SHA d6abe3ed0f700334098db13ed11e13f3c45e966e0d2994026dd6d9e6d83e78a5; restore MySQL riêng đạt |
| Legacy parity | 378 Product, 212 CatalogSource, 36.453 CatalogModel, 656.507 CatalogModelField, 234 SiteSetting: mọi giá trị hash khớp trước/sau migrate+ingest |
| Local HTTP | Request Laravel kernel xác thực bằng SuperAdmin có sẵn: 200, tiêu đề đúng, không 503 |
| Full PHPUnit | 808 passed, 1 skipped, 4.833 assertions; `php artisan test --no-ansi` |
| Browser regression | 87 passed, 2 skipped; chạy trước các sửa cuối dossier |
| Browser dossier | 1 passed: export/upload/preview/commit CSV/XLSX/JSON trên HTTP thật, workbook rỗng |
| Build | `npm run build` PASS |
| Deploy script | `bash -n deploy.sh` PASS; 5 preflight scenarios PASS; source bị từ chối và không thoát shell cha |
| PDF Local | `catalogue:sources-check`: 28 checked, 0 errors (chỉ hash bytes, không chứng nhận toàn bộ bảng) |
| MySQL sạch | migrate/apply/verify 12.072 rows, fingerprint khớp |
| MySQL legacy restore | apply 12.072 rows; lần hai 0 insert, 12.072 unchanged, 0 conflict |
| Git remote | Code+data commit e81bb51fef4e616419ab038a8835a4bf66068589 đã push origin/main; `git ls-remote` xác nhận |
| Clone remote | Clone mới `https://github.com/xemthach/dieuhoatudung.git`, checkout e81bb51; Composer lock dependencies riêng, không .env/PDF/symlink dev |
| Clone MySQL | DB riêng codex_catalogue_remote_20261203; migrate/apply/verify PASS; lần hai không nhân bản |
| Clone test | 8 passed/50 assertions; APP_KEY test riêng (lần đầu thiếu key báo lỗi, cấu hình runtime rồi chạy lại PASS) |
| Clone export | CSV/XLSX/JSON từ DB vừa nạp; reader Python/XML độc lập so toàn bộ giá trị/type/null/order đạt |
| Live | Chưa kiểm chứng trên live; không có thao tác deploy Live |

Dataset: `data/catalogue/releases/catalogue-review-2026.12.02.1/`. Logical SHA-256: `6b74fa75cd409ded0288775398724d1557ff01282b2ea2ba0fab1d501965b532`. Checksum file xem manifest. CSV/JSON xuất từ clone khớp byte với Local; XLSX có timestamp metadata nên so nội dung, không đòi ZIP bytes giống.

Commit tài liệu cuối chỉ bổ sung báo cáo, không thay code/data đã chạy clone. Tag v1.33.21 trỏ commit cuối; tra bằng `git rev-parse v1.33.21^{commit}` và `git ls-tree -r v1.33.21 -- data/catalogue/releases`.

## A01–A23 và giới hạn còn lại

| Ca | Expected / actual | Status |
|---|---|---|
| A01–A12 | Giữ điều kiện, cặp dàn, quantity, source trong dữ liệu đối chứng; chưa đối chiếu runtime đầy đủ từng ca với hình PDF | PARTIAL |
| A13 | Ứng viên/OCR không công khai; unresolved_mention bị chặn duyệt. Chưa trích mọi bảng scan | PARTIAL |
| A14 | Product/Catalog cũ giữ nguyên giá trị sau migrate/ingest trên Local và restore | PASS cho parity đã đo; rollback code cần drill riêng |
| A15 | Fixture roundtrip cả snapshot và 3 định dạng file thật so reader độc lập; chưa nhập từng full file vào 3 DB sạch riêng | PARTIAL |
| A16 | Checksum/stale/conflict/idempotence có tests; transaction apply MySQL đạt; chưa stress hai tiến trình concurrent | PARTIAL |
| A17 | RBAC/HTTP admin/browser import đạt; lọc export/alias và responsive dữ liệu dài chưa nghiệm thu đủ | PARTIAL |
| A18 | Dataset thực từ MySQL Local có manifest theo hãng/hash/fingerprint nằm trong Git | PASS cho dataset review |
| A19 | Clone từ remote, không file dev, nạp/checksum đạt | PASS cho dataset review |
| A20 | MySQL trống clone nạp/verify/export đạt; Product công khai chưa được tạo/duyệt từ review | PARTIAL |
| A21 | Bản restore legacy nạp/verify/idempotence đạt, commercial Product parity khớp | PASS cho profile chỉ ghi dossier |
| A22 | Version đổi checksum bị từ chối; nhập lại không nhân bản. Chưa đủ failure injection/concurrency mọi ca | PARTIAL |
| A23 | Không deploy Live | Chưa kiểm chứng trên live |

Kết luận: Git/code/dataset review đã có bằng chứng; mục tiêu hoàn tất toàn bộ catalogue và mọi ca v2 vẫn PARTIAL. Không báo ALL PASS hoặc quảng bá dataset review thành sản phẩm đã chứng nhận. Runbook chi tiết: `docs/deploy-v1.33.21.md`; thống kê từng PDF: `catalogue-pdf-coverage.md`.
