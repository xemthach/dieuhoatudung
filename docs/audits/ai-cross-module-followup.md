# Theo dõi AI liên module · 05-12-2026

Baseline v1.33.23. DealerResource và thư mục Services/Dealer chưa có action AI hoặc pipeline AI riêng. Ghi NOT_APPLICABLE cho Dealer AI hiện tại, cập nhật khi repository bổ sung entry point. Các luồng AI dùng chung được tìm thấy trong Brand, ProductCategory, Promotion qua AdminContentAutomation và AISeoContentGenerator.

## Lỗi xác minh và sửa

- AI-CM-01 · Blog normalize ném lỗi thiếu H2/H3/FAQ trước khi đọc quality policy. Đã đưa chất lượng vào AiGuardPolicy giống Product. IGNORE/WARN/BLOCK có tests qua engine với phản hồi giả.
- AI-CM-02 · HVACSeoContentEngine chuyển blocked_claims từ fact-check thành warning mà không chỉnh nội dung. Pipeline hiện dừng khi blocked_claims còn tồn tại và ghi status Blocked. Test technical conflict xác nhận không trả draft thành công.
- AI-CM-03 · GenerateBlogDraftJob nhận lại job Cancelled và gọi provider/đổi terminal history. Đã bổ sung terminal guard cho Cancelled/Blocked/Failed, retry phải thông qua command/service hiện có đổi trạng thái theo quy trình.
- AI-CM-04 · Blog worker chưa tái kiểm tra quyền trước provider. Job mới lưu required_target_permission theo create/edit. Worker kiểm tra actor active, quyền AI job và quyền target trước execution, ghi BLOCKED_PERMISSION_REVOKED nếu bị thu hồi. Job legacy có target dùng post.edit.
- AI-CM-05 · Shared content action cần giới hạn backend theo resource và field options. Action hiện yêu cầu create/edit của module và giao tập selectedFields với các option được công bố trước khi gọi service.

## Kết quả và phạm vi

Test Gateway 14 passed/47 assertions. Nhóm Post/queue/gateway 26 passed/98 assertions trước test BLOCK mới. Nhóm Admin content/Marketing/Post/Gateway 41 passed/137 assertions trước các bổ sung cuối. Browser AI liên module 3 passed gồm Post review/apply, Promotion generate/preview và Promotion runtime. Toàn bộ suite Marketing browser còn lỗi preview video campaign được ghi trong báo cáo UI.

Thư mục evidence/log nằm trong storage/framework/testing. Full suite, MySQL disposable và view/build được ghi kết quả cuối khi chốt. Active provider không được gọi, worker Local không được tự bật. Real-provider/real-worker/cost/concurrency certification tiếp tục NOT_VERIFIED. Các thay đổi giữ quyền publish và Product technical integrity.

Kết quả chốt vòng này gồm PHPUnit 829 passed/1 skipped/4915 assertions, MySQL disposable 31 passed/97 assertions, browser AI 3 passed. Browser pagination và smoke 50 route/viewport PASS. Build Vite và Blade view cache PASS. Các lệnh có log riêng để phân biệt lần chạy trước và sau thay đổi. DealerResource chưa có AI entry point riêng ở baseline v1.33.23 nên Dealer AI là NOT_APPLICABLE theo repository đã khảo sát.
