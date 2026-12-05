# AI Release Readiness — 05-12-2026

Phạm vi release v1.33.23 là các sửa đổi đã tái hiện và kiểm thử của Product/Post, cùng inspector và báo cáo governance. Các yêu cầu certification toàn hệ thống còn PARTIAL.

## Thay đổi vận hành

- Không có migration, quyền mới hay thay credential. Worker phải restart theo quy trình sau deploy để nạp code mới. Không tự bật worker hoặc chạy hàng loạt.
- Policy quality được đọc qua AiGuardPolicy. Draft lưu snapshot thực thi và version, cùng version submission để trace.
- Rollout vẫn lấy từ config/env. Chưa bổ sung quyền Admin sửa rollout trực tiếp vì cần đặc tả quyền thay chính sách bảo mật. Quyền Generate/Approve/Apply vẫn enforce ở backend.
- Job Post mới lưu requested_fields_hash. Job cũ tiếp tục được kiểm tra theo current_content_hash legacy. Không backfill hay đổi lịch sử.
- Khóa idempotency sắp thứ tự tập field để MySQL JSON object reorder không tạo khóa khác. Các operation active cũ vẫn phải qua content-conflict/lifecycle guard khi nạp code mới.

## Triển khai

Runbook chi tiết `docs/deploy-v1.33.23.md` có backup/restore, preflight/apply, worker restart, smoke test Settings/AI và recovery. Script deploy kế thừa verify dataset catalogue. Nếu site đã có snapshot catalogue khác, operator phải giải quyết khác biệt trước khi hoàn tất update.

Giữ báo cáo readiness của từng môi trường. Worker thật, provider thật, tất cả Dealer/marketing entrypoint, cost/concurrency E2E và toàn bộ blocker matrix chưa đạt certification. Không có thay đổi Production trong audit này. Rollback code phải giữ DB AI history và dùng cache/worker code nhất quán.
