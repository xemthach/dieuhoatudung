# Fact Check AI — kiểm toán và triển khai Local 2026-12-06

## Sự cố và giới hạn chứng cứ

Luồng Blog trước đây ném `fact_check_failed` từ `HVACSeoContentEngine::generate` sau khi gộp các cảnh báo vào một cờ chặn. Danh sách rule trong thông báo là registry kiểm tra, không phải danh sách claim vi phạm. Local không có artifact của job Live được báo; truy vấn read-only trên Local không tìm được job tương ứng. Vì vậy rule cụ thể của job Live là **NOT_VERIFIED**. Không tự chạy lại job Live hoặc gọi provider thật.

Log Local người dùng bổ sung cho thấy `fact('vat', 'blog', ...)` ném `Unknown fact rule/module`; cả hai khóa đều có trong registry hiện tại. Một worker giữ config cũ thiếu registry là nguyên nhân có thể tái hiện, nhưng log không chứng minh trạng thái config của tiến trình lúc lỗi. `AiGuardPolicy` hiện nạp registry được đóng gói nếu config chưa có và vẫn áp dụng chính sách đã lưu; rule không tồn tại tiếp tục báo lỗi. Cần khởi động lại worker sau cập nhật và xác minh job mới theo quy trình vận hành.

Log 16:26 ngày 06-12 vẫn dùng thông báo cũ tại dòng 70. Kiểm tra tiến trình Local cho thấy supervisor PID 12560 khởi động 05:33 và child PID 21720 khởi động 05:41; registry có thời gian sửa 16:33, bản sửa `AiGuardPolicy` 22:07 cùng ngày. Worker tồn tại trước registry và bản sửa. `AIManagedChildWorker` là tiến trình sống lâu, gọi `queue:work --once` trong vòng lặp; nó không tự nạp lại PHP/config mỗi vòng. Cần thay tiến trình child sau khi job hiện tại hoàn tất. Chưa tự restart vì worker có thể xử lý job/provider thật; không tự retry job thất bại.

## Registry và hiệu lực

- `config/ai_fact_policies.php` khai báo 18 rule, category, global default, module default và hai rule technical bắt buộc.
- `AiGuardPolicy::factSnapshot`, `fact`, `saveFact`, `applyFacts` đọc cùng Site Settings qua `SettingService`, phân giải global/module và lưu audit thay đổi. Mỗi lần lưu có lý do và version so khớp; thay đổi đồng thời bị từ chối.
- `FactCheckPolicies` là trang Admin chỉ dành cho Super Admin. Giao diện hiển thị mode, nguồn hiệu lực, policy version, lịch sử thay đổi, quyết định gần đây và phép thử fixture. Quyền backend được kiểm tra lại trong service.
- Các mode `OFF`, `WARN`, `AUTO_REWRITE`, `REVIEW_REQUIRED`, `BLOCK` đi qua cùng evaluator. Rule technical bắt buộc giữ `BLOCK`. Fallback `AUTO_REWRITE` được kiểm tra lại; không hợp lệ thì xử lý theo fallback đã cấu hình.
- `AIContentGovernance::validatePayload` xử lý claim theo field; Blog, Product, Dealer, SEO và Studio gọi chung evaluator. Product apply còn kiểm tra snapshot policy và các bất biến kỹ thuật độc lập.
- Blog có hard blocker giữ bản nháp cách ly qua `FactCheckBlockedException`; warning không tự làm job FAILED. Dữ liệu Product kỹ thuật và quyền ghi không thể bị tắt từ trang Fact Check.

## File và kiểm thử

Danh sách rule và nguồn: `docs/audits/fact-policy-rule-inventory.csv`. Test: `tests/Feature/FactCheckPolicyTest.php`, `tests/scripts/mysql-fact-policy.php`, `tests/browser/fact-policies.spec.ts`. Browser fixture dùng database SQLite cô lập. Script MySQL kiểm tra nguồn dữ liệu không đổi; kết quả trước khi bổ sung Bulk là 52 assertions, 242 source rows, `source_unchanged: true`. Full PHPUnit sau cả hai nhóm thay đổi: 893 tests, 892 passed, 1 skipped, 5.289 assertions.

## Triển khai và giới hạn

Không có migration mới riêng cho Fact Check; cấu hình lưu vào `site_settings` hiện có. Không cần seed lại Product/Dealer/Post. Worker đang chạy lâu cần restart sau khi nâng cấp code để lấy evaluator mới; job đang chạy giữ policy snapshot của nó. Production chưa thay đổi. Chưa có bằng chứng provider thật, browser đa trình duyệt hoặc tái hiện chính xác job Live; các mục đó là **NOT_VERIFIED**. Không chạy lại FAILED jobs tự động.
