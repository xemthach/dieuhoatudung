# AI Blocker Decision Matrix — 05-12-2026

| BLOCKER_ID | ACTION | CONDITION | TYPE | EFFECTIVE_SETTING | FIRST BLOCKER / next action | OVERRIDABLE |
|---|---|---|---|---|---|---|
| AUTH | All mutation | Backend permission missing | Security | role permission | Authorization; request required permission | No |
| SINGLE_OPERATOR | Generate/review/approve/apply/rollback | Rollout enabled and actor is not configured operator | Operational policy | `ai.single_operator` | Operator assignment/configuration; no bypass | No while enabled |
| SINGLE_OPERATOR_CONFIGURATION_INVALID | Same | Rollout enabled but operator/policy/auto flags invalid | Configuration/security | `ai.single_operator` | Fix deployment config; policy stays active | No |
| WORKER_OFFLINE | Generate | Desired/heartbeat/accepting state not ready | Operational | worker desired state/heartbeat | View AI status/start approved worker | No |
| PROVIDER_NOT_CONFIGURED | Generate | No active credentialed provider | Operational | provider rows | Configure/check provider | No |
| MINIMUM_PRODUCT_IDENTITY_INSUFFICIENT | Generate | Missing name/model and brand/type/category context | Data quality | Product fields | Fix identity | No |
| ACTIVE_DRAFT_OR_APPLY_CONFLICT | Generate/regenerate | Active draft/job/apply conflict | Workflow integrity | lifecycle rows | View existing draft or supersede via supported flow | No |
| CONTENT_TOO_SHORT/MISSING_* | Review/apply | Editorial quality warning | Content quality | `ai_guard_policy` | Edit or explicit configured warning mode | Yes for configured codes |
| TECHNICAL_FACT_BLOCK | Apply/publish claim | Unverified/contradictory technical claim remains | Data integrity | governance/evidence | Remove claim or verify source | No |
| STALE_* | Apply | Approved payload/product/technical hash changed | Concurrency integrity | draft hashes | Regenerate/review | No |
| INVALID/MULTIPLE_* | Lifecycle | State invariant/duplicate active operation | Data integrity | lifecycle rows | Inspect/recover supported operation | No |

The UI should expose the first applicable blocker and next action; it must not label security, quality, operational and evidence decisions as one generic blocker. Existing resolver already exposes `mandatory_blockers`, `warnings`, `next_actions`, `apply_readiness` and history; remaining UI coverage is PARTIAL.

The Product edit screen now exposes an operator-readable generation inspector. It reports the first blocker, other blockers, permission, policy version and the next action without exposing provider secrets. It uses the same readiness service as generation preflight.

Các blocker đã tái hiện qua test bao gồm cấu hình rollout sai, cấu hình WARN hiển thị sai nguồn, thiếu H2/H3 vẫn chặn khi IGNORE, cảnh báo cũ không theo setting hiện hành và Post SEO bị ghi đè sau sửa tay. Local có worker desired ENABLED nhưng heartbeat OFFLINE. Với Product hợp lệ và actor đúng operator, worker offline là blocker vận hành đầu tiên. Các guard quality Local đều WARN tại thời điểm baseline.
