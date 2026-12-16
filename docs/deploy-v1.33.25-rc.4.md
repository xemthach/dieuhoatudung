# v1.33.25-rc.4 — Quick Quote và kiểm chứng phát hành

Ứng viên kế tiếp của v1.33.25-rc.3. Quick Quote dùng giá trị công suất đã đọc từ snapshot, giữ NULL khi catalogue chưa có công suất hiển thị và kiểm tra phạm vi kiểu dữ liệu MySQL. Các bản cập nhật Laravel, Filament, Livewire, Symfony và dependency liên quan xử lý advisory của lockfile. Vite và tài nguyên Filament được dựng lại theo phiên bản đã khóa.

## Evidence riêng cho Product Governance

Bộ kiểm thử và môi trường staging cần bản coverage tại `storage/app/private/reports/marketing_capacity_pdf_source_coverage.json` cùng hai PDF Gree khai báo trong `resources/catalog/gree_physical_category_sections_reviewed.json`. Cấp các tệp này qua kênh lưu trữ riêng. Dùng đường dẫn tương đối và SHA-256 của từng PDF trong manifest để đối chiếu trước khi sao chép. Kiểm tra coverage thuộc đúng phiên bản dữ liệu đang diễn tập.

Chạy `php artisan products:governance-health --json` trên staging. Nếu nhận `EVIDENCE_MISSING` hoặc `EVIDENCE_MISMATCH`, bổ sung đúng tệp đã xác minh rồi kiểm tra lại trước khi duyệt. [Hướng dẫn catalogue](catalogue-dataset-release.md)

## Điều kiện staging

1. Xác minh SHA nhánh, trạng thái migration và lockfile. RC4 kế thừa migration AI Content/Media từ RC1, cấu hình AI và registry Dealer. Từ RC3 hiện tại chỉ có thay đổi code, dependency, asset và test.
2. Trên DB và storage riêng, diễn tập quy trình backup/restore theo hướng dẫn RC3. Kiểm tra catalogue bằng manifest đã theo dõi trong Git và kiểm tra checksum PDF riêng trước khi duyệt evidence. [Hướng dẫn catalogue](catalogue-dataset-release.md)
3. Nếu xuất phát trước RC1, chạy permissions:sync ở chế độ dry-run rồi đồng bộ registry theo runbook RC2. Rà soát cấp quyền Dealer và quyền editor. [Quyền Dealer](deploy-v1.33.25-rc.2.md)
4. Kiểm tra Quick Quote với sản phẩm thiếu BTU trên desktop/mobile, Product Business Edit với 5 sản phẩm, tệp Product Transfer sai checksum, Fact Check WARN → REVIEW_REQUIRED → WARN, AI jobs và giao diện Admin.
5. Khi tag đã được công bố và có proof hợp lệ, chạy deploy.sh --check bằng script từ đúng tag. Quy trình apply, kiểm tra trước khi mở site và rollback code theo runbook RC3 với tag v1.33.25-rc.4. [Runbook RC3](deploy-v1.33.25-rc.3.md)
