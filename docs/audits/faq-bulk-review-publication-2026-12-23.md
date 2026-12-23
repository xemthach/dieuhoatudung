# Audit bulk FAQ review/publication — v1.33.26-rc.5

## Scope

Phạm vi chỉ gồm bảng FaqResource tại Admin → Nội dung → Câu hỏi thường gặp → Danh sách. Các thao tác hiện hữu Kích hoạt, Tắt kích hoạt, Gắn chủ đề và Xóa được giữ nguyên.

## Workflow evidence

- Filament 5.11.2 và Livewire 4.4.8 được xác định từ composer.lock.
- FaqPublicationService::approve() dùng quyền faq.edit, kiểm tra evidence đã xác minh, khóa bản ghi, ghi status=approved, reviewed_by và reviewed_at.
- FaqPublicationService::publishApproved() dùng quyền faq.publish, chỉ xuất bản FAQ đã duyệt, ghi published_at, kích hoạt FAQ và lưu faq_revisions.
- Faq::scopePublished() yêu cầu đồng thời is_active=true, status=published, reviewed_by và reviewed_at. FAQ chưa xuất bản không xuất hiện trên FAQ hub hoặc các context resolver.
- Thao tác đơn lẻ Duyệt & xuất bản vẫn gọi publish() để giữ tương thích. Thao tác hàng loạt không tự duyệt thay người dùng.

## Implementation

- app/Filament/Resources/Faqs/Tables/FaqsTable.php thêm approve_selected và publish_selected.
- Filament snapshot ID từ query đã lọc. Chọn toàn bộ nhiều trang và deselectedTableRecords được tôn trọng. Các ID được xử lý theo chunk 100.
- Mỗi FAQ được nạp lại và kiểm tra quyền, version, evidence và trạng thái hiện tại. FAQ đã duyệt hoặc đã xuất bản được bỏ qua, không thay người/thời điểm đã ghi.
- Thông báo cuối cùng tách số đã xử lý, lý do bỏ qua và lỗi. Lỗi một FAQ không dừng các FAQ còn lại.
- app/Services/Faq/FaqPublicationService.php tách review khỏi publication nhưng tái sử dụng khóa bản ghi, evidence validation, publication authorization và revision snapshot.
- Không thêm migration hoặc thay đổi schema.

## Test evidence

- php artisan test tests/Feature/FaqFilamentControlCenterTest.php — 13 tests, 214 assertions, pass.
- FAQ feature regression — 33 tests, 315 assertions, pass.
- npx playwright test --config=playwright.faq.config.ts — 4 tests, pass. Bao gồm thao tác quản trị bulk desktop/mobile và các regression FAQ frontend.
- Lô 4.016 FAQ được xử lý trên SQLite cô lập bằng chunk 100, không dùng Production database.
- PHP syntax check cho toàn bộ file thay đổi — pass.

## Release status

READY_FOR_RELEASE_REVIEW cho code và test Local. Production deployment chưa thực hiện. Operator phải xác minh SHA/tag, backup/restore rehearsal, staging và trạng thái worker trước khi áp dụng runbook.
