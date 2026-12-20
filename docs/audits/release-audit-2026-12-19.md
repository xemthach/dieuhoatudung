# Release audit v1.33.26-rc.1

## Phạm vi

Audit working tree tổng hợp các thay đổi FAQ, Dealer, HVAC Catalogue, Product Bundle Builder, AI governance, Quote và frontend. Baseline là commit `cbcc8bfdc03f07911c2d6ad881edc2fedebd8977`, VERSION `1.33.25-rc.3`. Các thay đổi được giữ trong working tree từ những lượt sửa trước được đưa vào candidate release này sau khi chạy lại regression.

## Kết quả kỹ thuật

| Hạng mục | Trạng thái | Bằng chứng |
| --- | --- | --- |
| PHPUnit toàn bộ | PASS | 987 cases, 986 pass, 1 skip, 5.885 assertions. Test skip là `Phase2CControlledDraftApplyTest::test_exact_read_only_selected_1239_payload_is_blocked_if_evidence_is_not_eligible`. |
| Vite production build | PASS | `npm run build` hoàn tất, manifest và bundle mới được tạo. |
| FAQ browser | PASS WITH RERUN | Hai ca trong lần chạy đầy đủ pass và một ca debounce/race timeout khi chạy cùng suite. Ca lỗi chạy riêng đạt 1/1. FAQ browser fixture dùng DB SQLite cô lập. |
| Dealer browser | PASS | 3/3 scenarios, database SQLite cô lập. |
| HVAC browser | PASS | 2/2 scenarios trên MySQL cô lập. |
| HVAC feature matrix | PASS | 13 tests, 146 assertions trong lần kiểm tra builder. |
| Migration clean | PASS | Toàn bộ migration chạy trên DB thử riêng, gồm FAQ governance, HVAC graph, pricing mode và bundle verification status. |
| PHP syntax và whitespace | PASS | Các file PHP thay đổi được lint. `git diff --check` không phát hiện lỗi. |

## Các module đã cập nhật

### FAQ

- Pagination server-side, search toàn corpus, query normalization có dấu và không dấu, debounce 300 ms, cancellation/race guard và fallback GET.
- Accordion có `aria-expanded`, `aria-controls`, keyboard behavior, deep-link hash và no-JS fallback.
- FAQ Control Center, topic, review, provenance, evidence, revision, feedback và anonymous zero-result analytics.
- AI FAQ candidate đi qua normalize, duplicate check, governance và human review trước publish.
- FAQ schema chỉ emit nội dung visible của trang hiện tại.

### Dealer

- Stable dealer code/slug, onboarding, province/ward relations, media workflow và AI draft review.
- Import/export sử dụng contract và identity protection hiện có.

### HVAC Catalogue và Bundle Builder

- Graph component, system, compatibility, evidence, variant, inventory, warranty và exchange đã có từ các migration additive.
- Product Edit dùng `Bộ máy & phụ kiện` thay cho việc bắt admin hiểu bảy enum kỹ thuật.
- Lựa chọn tiếng Việt tự ánh xạ sang taxonomy kỹ thuật. Evidence nâng cao vẫn tách quyền review.
- Bundle thiếu evidence lưu `verification_status=CANDIDATE` và không publish như bundle hợp lệ.
- Pricing mode hỗ trợ giá bộ riêng, cộng thành phần, giá khuyến mại và liên hệ báo giá.

### Quote và Product

- Quick Quote xử lý sản phẩm thiếu capacity, duplicate submission, notification outbox và UI mobile/desktop.
- Product identity, Business Edit, Product Transfer v2, catalogue provenance, media và SEO field hiện hữu được giữ nguyên.

## Findings được giữ nguyên để operator kiểm tra

- Local/backup audit trước đó phát hiện 144 Product FAQ pivots trỏ đến Product ID không tồn tại. Release này không remap, không xóa FAQ và không tự sửa liên kết thiếu đích.
- Một category row có khác biệt `is_indexable` và `updated_at` so với snapshot cũ. Chưa có bằng chứng đủ để gán nguyên nhân hoặc overwrite.
- Full admin browser write coverage trên MySQL và provider thật chưa được chứng nhận. External AI, mail, R2/CDN và worker production cần kiểm tra theo runbook.
- Release candidate chỉ được coi là ready sau backup/restore rehearsal, staging migration, worker gate và read-only smoke trên Live.

## Files và nhóm thay đổi

- FAQ — `app/Services/Faq`, `FaqControlCenter`, `FaqTopic`, FAQ migration, views, `resources/js/faq.js`, tests và browser config.
- Dealer — Filament resources/pages, Dealer services, config, tests và browser config.
- HVAC — `HvacTaxonomy`, `HvacCatalogue`, `HvacOffers`, `HvacEvidence`, Bundle Builder action, migrations, Product detail, Quote, tests và browser config.
- Shared platform — AI governance, merchant/schema, Product filtering/comparison, Quote validation, public views, Vite assets và release documentation.

## Production status

Production chưa được thay đổi. Không có credential, worker, queue hoặc dữ liệu khách hàng thật nào được thay đổi trong lượt release này.
