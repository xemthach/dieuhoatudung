# Fact Check Policy Center — 08-12-2026

Baseline: branch `fix/product-data-edit-workflow`, HEAD `0a00cb122885443968568c2719c643f6ae5e87e7`, VERSION `1.33.25-rc.2`.

## Phát hiện và sửa

- `FactCheckPolicies` trước đây chỉ lưu một rule theo nút từng hàng; những lựa chọn khác chưa lưu vẫn xuất hiện trên form, dễ bị hiểu nhầm là đã được lưu. Chưa có log request gốc để kết luận mọi sự cố người dùng đều do nguyên nhân này. Hiện có một nút lưu số thay đổi, giá trị đã lưu và hiệu lực riêng biệt.
- `SettingService` cache theo store. Với store cục bộ từng process, worker có thể giữ bản cũ. `AiGuardPolicy::factSnapshot()` làm mới bản đọc khi bắt đầu snapshot; test mô phỏng cache cục bộ xác nhận snapshot cũ vẫn giữ BLOCK và snapshot mới đọc WARN.
- `saveFacts` validate quyền, khóa và version, ghi những rule thay đổi trong một transaction và đọc lại trước audit. Lưu cùng giá trị không đổi version. SYSTEM rule vẫn bị từ chối tại backend.
- Màn hình có tổng quan, bảng, tìm kiếm, lọc, số thay đổi, bỏ thay đổi, hiển thị version rút gọn, nguồn hiệu lực, lịch sử và fixture có nội dung tùy chọn. Fallback chỉ hiện khi chọn AUTO_REWRITE.

## Bằng chứng và giới hạn

SQLite: `FactCheckPolicyTest` 14 tests / 69 assertions PASS. MySQL cô lập: 56 tests / 256 assertions PASS trước khi thêm test cache cục bộ; nguồn Local checksum không đổi. Playwright Chromium: lưu Global, reload, override Blog, fixture và viewport 375/768/1024/1440/1920 PASS trên SQLite cô lập. Vite build, Blade cache, `git diff --check` PASS.

Chưa có browser E2E trên MySQL, worker process mới với fake provider, hoặc chứng nhận mọi consumer và historical job. Chưa có ảnh trước/sau được lưu làm artifact nghiệm thu. Test center chưa chọn rule hoặc version lịch sử; giao diện chưa có modal chi tiết, bulk restore, filter override và xác nhận khi đổi scope đang có sửa đổi. Các mục này là PARTIAL/NOT_VERIFIED. Chưa có full regression mới, chưa deploy Production.
