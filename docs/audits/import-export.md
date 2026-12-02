# Audit Import / Export

## Bổ sung: Export checkbox và Catalog source identity trên v1.33.18

Baseline trước sửa là c295725f2fe3c366cc5adf86e1ed5e8fe1db4e68. Các thay đổi R2 được giữ riêng ngoài phạm vi tag v1.33.19.

**Bằng chứng nguyên nhân:** Filament giữ selected/deselected trong Alpine; header Export mở action trực tiếp trên Livewire nên state server có thể rỗng dù UI hiển thị đã chọn 372. Header mới gọi cơ chế mountAction của bảng để gửi đủ ba trạng thái trước khi phân giải ID trên server. Regression browser dùng checkbox thật và tải file, thay vì chỉ gán selectedTableRecords trong test PHP.

**Catalog Local:** 22/372 Product có lineage, thuộc source 203 (14 Product) và 204 (8 Product). Cả hai nguồn thiếu source_sha256 vì ingestion cũ không lưu hash. Hai file JSON gốc còn nguyên; tất cả danh tính và payload field đã được đối chiếu. Có 27 nhóm model với 4 bản ghi tương đương mỗi nhóm, được so sánh cả metadata/provenance và các field con, không chỉ normalized_model/SKU.

**Sửa dữ liệu có kiểm chứng:** backup mới 387.707.906 bytes, SHA-256 07cd753c857307efa60411b40213d2fa3b19a28278a8697d754ecbdcea4ac519; restore 95 bảng thành công và source ổn định. Kế hoạch repair đã đối chiếu snapshot, fingerprint và file hash trước khi bổ sung đúng 2 source hashes, ghi 2 audit event. Products, catalog_models, catalog_model_fields và site_settings giữ nguyên checksum; không xóa model, không cập nhật Product, không nâng trạng thái unverified.

**Chính sách model trùng:** chỉ chọn đại diện nội bộ sau khi payload và toàn bộ field/provenance tương đương. ID nhỏ nhất là cách chọn ổn định tại DB đích sau chứng minh tương đương, không dùng ID để đối chiếu xuyên môi trường. JSON giữ kiểu số/boolean/null, object/list và Unicode. Bất kỳ xung đột nào vẫn chặn; preview còn kiểm tra fingerprint evidence trước confirm.

**Bằng chứng file thật:** đã tạo export job 59 cho 372 Product Local. Đọc lại XLSX bằng parser/manifest của ứng dụng, so sánh 17 trường kỹ thuật/specs độc lập trên 372 dòng: 6.324 phép so sánh, 0 khác biệt. SHA-256 của file: 37106077efa5286630487137be250547064c2b6948b9917f30a354dfae8d91a5. Artifact và proof nằm trong storage private, không đưa vào Git.

**Giới hạn:** môi trường nhận vẫn phải có nguồn Catalog đáng tin với cùng hash và phạm vi Brand/Category; không tự tạo nguồn hoặc detach để import thành công. Đây là sửa đúng lỗi checkbox/hash được báo; không chứng nhận Product Data Edit đã hỗ trợ kỹ thuật hoặc toàn bộ forensic audit đã hoàn tất.

**Round-trip MySQL với file thật:** gói 372 Product được nhập sang một MySQL database mới, dùng Brand/Category và Catalog nguồn đáng tin từ bản sao thử, với ID khác. Kết quả completed, tạo đúng 372 Product, so sánh 6.324 giá trị kỹ thuật/specs sau lưu: 0 khác biệt; source IDs 203/204 được remap sang 1/2. Product nguồn giữ nguyên checksum và Catalog model đích được giữ đầy đủ. DB đích thử nghiệm đã được xóa sau khi lưu proof private.

**Kiểm thử:** PHPUnit toàn bộ 796 passed, 1 skipped, 4.757 assertions. MySQL cô lập 38 passed, 185 assertions; fingerprint Local source giữ nguyên. Clone mới từ baseline Git, áp bản vá working tree và cài dependencies từ lockfile (không chép .env): 51 passed, 269 assertions. Browser riêng về checkbox đã pass các ca 372/370/10/372/2/rỗng bằng thao tác thật và tải file. Build Vite, Composer validate, PHP lint và git diff check đạt.

**Gate v1.33.19 trên cây phát hành tách biệt:** Composer install từ lockfile và package discovery thành công; PHPUnit 772 passed, 2 skipped, 4.005 assertions. Vite build tạo manifest/CSS đã stage cùng source; npm audit cho dependency Production có 0 lỗ hổng. deploy.sh preflight đạt 5 tình huống. Chín khối shell trong hướng dẫn Live đều qua bash -n.

**Browser trên cây phát hành:** lượt đầy đủ 89 kịch bản cho 84 passed, 2 skipped, 3 failed ở AI bulk, Marketing và Product Governance. Clone mới thiếu coverage/PDF Catalog được quản lý ngoài Git và public/storage link. Network trace của Marketing chứng minh hai HTTP 403 đến fixture SVG dưới /storage khi symlink thiếu. Sau khi chép đúng coverage và hai PDF có SHA khớp sang clone, tạo storage link, chạy lại đầy đủ ba file spec lỗi: 9 passed, exit 0. Hai lượt bao phủ 87 ca PASS và 2 skip cố định; lượt đầu vẫn được lưu làm bằng chứng lỗi môi trường. Không đưa evidence private hoặc PDF vào Git.

**Browser cuối:** lượt toàn bộ 89 tests cho kết quả 67 passed, 6 failed, 2 skipped, 14 chưa chạy do serial group dừng sau failure. Trace có ERR_NO_BUFFER_SPACE và các timeout đăng nhập/chờ cập nhật; máy lúc đó còn khoảng 630 MB RAM khả dụng trên 8 GB. Chạy lại đầy đủ 6 file spec liên quan trong phiên browser mới, tắt trace recording để giảm tải (giữ nguyên assertion console/network/dữ liệu), kết quả 26 passed, 1 skip đã khai báo, exit 0. Tập hợp hai lượt bao phủ 87 kịch bản PASS khác nhau và 2 skip cố định; không mô tả lượt toàn bộ ban đầu là PASS. Hai bộ artifact nằm riêng ở storage/framework/testing/playwright-results và playwright-retry-results. Không sửa logic AI, không tăng timeout hoặc bỏ assertion để vượt test.

**Trạng thái tại thời điểm audit:** sửa lỗi Export/Catalog và dữ liệu Local đã kiểm chứng; không có thao tác ghi trên Production. Bản vá R2 có gate tích hợp riêng, không nằm trong tag Import/Export v1.33.19.

Audit ngày 2026-11-24 trên `main`. Repository sạch trước khi sửa và không có divergence.

| Mốc | Giá trị |
| --- | --- |
| `VERSION` | `1.33.16` lúc bắt đầu |
| `LOCAL_TAG` | `v1.33.16` |
| `LOCAL_SHA` | `a47e5c90cc92e048b7779923d67c6d13c7d2cc` |
| `REMOTE_MAIN_SHA` | `a47e5c90cc92e048b7779923d67c6d13c7d2cc` |
| `LATEST_REMOTE_TAG` | `v1.33.16`, trỏ đến cùng commit |

## Điểm vào và luồng xử lý

| Điểm vào | Chuỗi xử lý | Quyền và kết quả |
| --- | --- | --- |
| `/admin/data-transfer-page`, `HasDataTransferActions` trên danh sách Product, Lead, Quote Request và BTU Calculation | Livewire upload → `SpreadsheetFileGuard` → `DataImportService` → mapping → validator theo module → `/admin/import-preview-page` → xác nhận → `/admin/import-result-page` | Quyền `{module}.import`, quyền riêng khi Transfer/Restore và quyền của người tạo job. File private, lưu actor, mode, checksum, lỗi và receipts. |
| Export ở trang trung tâm, header danh sách và bulk Product | `BulkSelectionResolver` cho selected/current page/filtered của bảng → `DataExportService` → XLSX/CSV/JSON/XML theo mục đích → tải file hoặc xem lịch sử | Quyền `{module}.export`. `/admin/export/{dataExportJob}/download` kiểm tra chủ sở hữu, quyền theo hợp đồng, thời hạn và checksum đối với export mới. |
| Product Data Edit | `BusinessProductImport` → `ProductDataImportContract` → ghi các trường nghiệp vụ trong một transaction | CSV/XLSX, khóa SKU hoặc slug, brand/category theo slug hoặc tên duy nhất, preview trước khi ghi. Blank xóa các trường nullable đã khai báo, cột vắng giữ giá trị hiện có. |
| Product Transfer | `_PRODUCT_TRANSFER` → kiểm tra cột và nội dung → `ProductTransferImportHandler` → transaction và receipts | SKU rồi slug, FK đích theo slug. Với Catalog, Transfer v2 bắt buộc khớp SHA-256 nguồn, Brand/Category và danh tính model trong nguồn đó. Dừng nếu thiếu, trùng hoặc sai. Update phụ thuộc Import Governance. |
| Product System Backup/Restore | `_SYSTEM_EXPORT` → kiểm tra schema, số dòng, nội dung và danh tính FK v2 → `ProductRestoreImportHandler` ghi theo ID | Snapshot bảng `products` có bản ghi xóa mềm. Quyền `system_restore.run`. Không xóa những Product ngoài file. Brand, category và catalog references phải có sẵn. Full backup của site gồm DB và storage theo `DEPLOY.md`. |
| Catalog và Product Data Governance | `catalog:scan`, `catalog:extract-pdf-models`, `catalog:extract-specs`, `catalog:match-products`, `catalog:apply-source-approval`, `catalog:ingest-marketing-capacity-product-list` và trang Product Data Governance | Evidence PDF, source hash và section policy đi qua luồng catalog. `PRODUCT_LIST` quản lý BTU thương mại, `TECHNICAL_APPENDIX` quản lý BTU kỹ thuật. |
| Luồng khác | `dealer:import-locations` đọc master data đã ghim, `products:import-category-technical-schema` đọc schema, `/so-sanh-san-pham/export/{pdf,excel,csv}` xuất so sánh công khai, Merchant Feed xuất XML | Mỗi luồng có hợp đồng riêng. Brands và Categories là tham chiếu trong trung tâm, chưa có module nhập danh mục/brand tổng quát. |

`ExecuteDataImport` dùng queue `default` khi số dòng vượt ngưỡng 500. Web và worker kiểm tra cùng checksum và quyền trước khi ghi. Các giao dịch Product lưu receipts cùng dữ liệu và tuần tự hóa job bằng cache lock dùng chung. Export chạy đồng bộ. `php artisan route:list` không có API Product Import/Export. Hai route tải file generic của Filament do framework đăng ký.

## Ticket và nghiệm thu

| Mức | Ticket | Cách kiểm chứng |
| --- | --- | --- |
| P0 | IE-01. Product edit chạy validator Catalog và bị chặn vì thiếu schema. Tách allowlist và handler, không ghi trường kỹ thuật hoặc provenance từ file sửa nghiệp vụ. | `ProductDataEditContractTest`, `BusinessImportWorkflowTest`, Playwright `comprehensive.spec.ts`. |
| P0 | IE-02. File backup thiếu manifest hoặc dữ liệu không còn khớp manifest. Chọn System Backup XLSX, đối chiếu `_SYSTEM_EXPORT`, kiểm tra version và checksum trước preview và execute. | `ProductSystemRestoreRoundTripTest`, Playwright `product-system-restore.spec.ts`. |
| P0 | IE-03. Lỗi ghi một dòng có thể để lại dữ liệu Product đã ghi từ các dòng trước. Gộp Product và receipts vào cùng transaction, từ chối file có lỗi preview, chỉ báo hoàn tất khi đủ số dòng và không lỗi. | `ProductDataEditContractTest`, `DataImportResultStateTest`, `ProductTransferEightyOneRowTest`. |
| P0 | IE-04. Công thức và HTML. Chặn công thức XLSX trước khi đọc giá trị, ghi XLSX dưới dạng text, bảo vệ CSV khi mở bằng spreadsheet và lọc HTML khi render mô tả Product. | `ImportFileSafetyTest`, `ProductDataEditContractTest`. |
| P1 | IE-05. ID Brand/Category không mang cùng ý nghĩa giữa hai môi trường. Transfer lấy FK bằng slug, Restore v2 đối chiếu danh tính FK trước khi dùng ID, file edit có ID đơn lẻ bị từ chối. | `ProductTransferTest`, `ProductTransferEightyOneRowTest`, `ProductSystemRestoreRoundTripTest`. |
| P1 | IE-06. Selected và Filtered cần giữ đúng tập sản phẩm, kể cả khi xuất file để nhập lại. | `ProductDataEditContractTest`, `ProductTransferTest`. |
| P1 | IE-07. Snapshot cần phân biệt cột `btu` cũ, `marketing_capacity_btu` và `technical_capacity_btu`, đồng thời giữ JSON lớn, khoảng trắng, `NULL` và bản ghi xóa mềm. | `ProductSystemRestoreRoundTripTest`, `ProductTransferEightyOneRowTest`, `ProductTechnicalEditContractTest`. |
| P2 | IE-08. Đọc CSV theo record có dấu nháy và xuống dòng, kiểm tra extension/nội dung, giới hạn file nén và workbook, giữ tên gốc khi upload Livewire. | `ImportFileSafetyTest`, Playwright `comprehensive.spec.ts`, worker smoke. |
| P2 | IE-09. Lịch sử và tải file phải giữ ranh giới quyền. File export có SHA-256 trong lịch sử, đường dẫn riêng theo job và thời hạn. | `BusinessImportWorkflowTest`, `DataExportDownloadTest`. |

System Backup v2 xuất giá trị gốc từng cột và ghi SHA-256 cho nội dung cùng danh tính các bản ghi FK được tham chiếu. Restore v1 bị từ chối vì thiếu bằng chứng danh tính FK, dấu thời gian, trạng thái xóa mềm và các cột governance mới. SHA-256 kiểm tra tính toàn vẹn. File vẫn cần đến từ nguồn vận hành tin cậy.

## Kiểm chứng phát hành

Đã kiểm tra phục hồi bản sao lưu, đối chiếu dữ liệu trước và sau migration và thử rollback khi worker lỗi. PHPUnit và Playwright đã chạy trên DB thử nghiệm riêng. Bản clone sạch đã cài dependencies từ lockfile, chạy migration, Vite build và test Import/Export. Biên bản vận hành chi tiết được lưu riêng tại máy kiểm thử.
