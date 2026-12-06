# Dealer vNEXT — deploy rehearsal

**Candidate hiện tại:** [deploy-v1.33.25-rc.1.md](deploy-v1.33.25-rc.1.md) thay thế các placeholder và ghi scope đã review. Slug edit công khai đã dùng Redirect 301; bản nháp template được phân biệt với provider thật. Các bước bên dưới được giữ như checklist khảo sát lịch sử.

Bản Dealer vNEXT đang là working tree sau v1.33.24; chưa có tag/release và không được deploy Live bằng v1.33.24. Không có migration Dealer mới: dùng schema Dealer hiện có và `AiContentJob` hiện có. Chỉ thêm code/config/template/handler; vẫn phải backup DB/storage trước khi phát hành vì AI jobs, import receipts và media là dữ liệu nghiệp vụ.

1. Chờ bản release có tag/version thật. Kiểm tra owner, clean worktree, SHA tag, `VERSION`, `php artisan migrate:status` và queue worker. Không reset/clean/seed database.
2. Backup MySQL + storage + `.env` ngoài webroot, checksum SHA-256, restore thử vào DB riêng. Giữ APP_KEY, R2 credentials và media nguyên trạng.
3. Chạy `bash deploy.sh --check` với proof backup/restore/local/staging. Sau khi PREFLIGHT=PASS mới `--apply`; giữ maintenance nếu apply lỗi. Worker phải drain/stop trước migrate và được restart đúng process manager sau kiểm tra.
4. Sau code update, chạy `php artisan optimize:clear`, `config:cache`, `route:cache`, `view:cache`, `php artisan migrate:status`, `php artisan permissions:sync --apply` nếu release note yêu cầu quyền mới. Không chạy `migrate:fresh`.
5. Kiểm tra `/admin/data-transfer-page`: chọn Module Đại lý, tải từng template XLSX/CSV/JSON, preview/validate rows, export selected/filtered/all và download history. Dùng `code` hoặc `slug`; không map Dealer bằng ID.
6. Kiểm tra geography code/slug thuộc đúng dataset/version; unknown brand/category/service slug phải lỗi theo dòng. Test absent columns không xóa description/SEO/relations; `__NULL__` mới clear scalar.
7. Kiểm tra Dealer Edit: đổi tên không đổi slug; slug collision bị từ chối/được suffix theo service. Không tuyên bố redirect 301 nếu site chưa có redirect-history record.
8. Kiểm tra AI: Generate chỉ tạo draft/queue, xem provider/model/research status, Review và Apply selected. Đổi tên/địa chỉ sau Generate phải làm Apply stale. Không provider vẫn tạo local governed draft; Web Research không cấu hình phải hiển thị `NOT_CONFIGURED_OPTIONAL`, không báo nghiên cứu thành công.
9. Chạy `php artisan test --no-ansi`, MySQL disposable suite, browser Dealer/Admin E2E, `npm run build`, `php artisan view:cache`, `git diff --check`. Chỉ tag khi toàn bộ kết quả mới PASS; phần NOT_VERIFIED ghi rõ trong release readiness.

Rollback chỉ rollback code về SHA trước đó và giữ schema/dữ liệu mới. Không drop bảng, không rollback AiContentJob/import receipts, không xóa media hoặc quan hệ Dealer. Nếu AI draft/import đã tạo dữ liệu, dùng history/audit hoặc rollback nghiệp vụ có kiểm soát trên bản sao trước khi áp dụng Live.
