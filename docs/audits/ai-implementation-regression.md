# AI Governance Implementation and Release Readiness — 05-12-2026

## Implemented

Tóm tắt thay đổi được phát hành trong v1.33.23. Trạng thái chứng nhận toàn bộ AI vẫn PARTIAL. Bản sửa cho phép guard biên tập tuân theo setting, hiển thị điều kiện chặn và giữ các phép kiểm quyền, technical integrity và hash ở mutation. Bộ test MySQL đã phát hiện thêm thứ tự key JSON làm khóa duplicate sai, hiện đã chuẩn hóa thứ tự tập field.

- Enabled malformed single-operator rollout remains a live gate and reports `SINGLE_OPERATOR_CONFIGURATION_INVALID` instead of silently behaving as disabled. Generate, review, approve, apply, rollback and worker entry paths use the same rollout authority where the path already supported it.
- Editorial warning decisions expose whether the source is the default, explicit admin configuration or an invalid setting fallback. Locked integrity, authorization, stale and technical claim codes remain system controlled.
- Content structure and FAQ shortfall are editorial policy outcomes. `WARN` persists a draft for review, `IGNORE` keeps the diagnostic without a review warning, and `BLOCK` prevents approval. Critical safety and technical fact claims remain hard blocked.
- Field retry applies the same content length policy and stores a review warning for a short result. Empty content, failed fact checks and malformed payloads remain failures.
- Product generation inspector shows the first blocker and remediation action. The Product and Post apply paths recheck field-specific target hashes under a database lock. A manual SEO edit after a SEO-only request now prevents overwrite.
- Bulk preflight uses eager-loaded state and the common resolver. Product and Post paths keep backend permission checks and explicit apply/review transitions.

## Verification

- `vendor/bin/phpunit` full suite after the changes: 824 passed, 1 skipped, 4.895 assertions.
- AI specific regression: 41 passed, 180 assertions.
- Product content and guard regression: 56 passed, 200 assertions.
- Browser AI scenarios: 5 passed.
- Vite build: passed.
- Disposable MySQL integration passed 79 tests and 328 assertions. Initial key ordering mismatch was fixed in AIProductIdempotencyService.

## Release readiness

The change is ready for Local review and can be committed with the audit reports. It is not certified for Production deployment until the operator confirms a real AI worker heartbeat, provider behavior in the approved environment, Dealer/Marketing browser coverage and remaining runtime concurrency cases. The active provider was not called by this audit. No Production data or credentials were modified.
