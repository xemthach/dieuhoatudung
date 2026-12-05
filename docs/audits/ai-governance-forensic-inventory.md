# AI Governance Forensic Inventory — 05-12-2026

Baseline: `main` 4b2c3c344b155486b3d06300cf8334f5287d68a8, VERSION 1.33.22. Local MySQL; no Production reads/writes. Existing architecture already contains shared lifecycle, governance, provider, worker and bulk services; this audit does not introduce a second gateway.

## Entry points discovered

Chỉ mục tái tạo bằng `python scripts/audit_ai_entrypoints.py` hiện tìm thấy 521 điểm gọi/điều kiện ứng viên trong 72 file. File `ai-entrypoints-candidates.csv` chứa đường dẫn, dòng và trạng thái cần trace. Các số này là coverage của scanner, chưa xác nhận mọi điều kiện là blocker hoạt động.

Các bằng chứng sửa chính nằm ở `app/Services/AI/SingleOperatorControlledRolloutPolicy.php:40`, `app/Services/AI/AiGuardPolicy.php:32`, `app/Services/AI/AIProductIdempotencyService.php:29`, `app/Services/AI/PostAiWorkflowService.php:120` và `app/Services/Product/AIProductContentSystem.php:1512`.

| Area | Entry points | Authority / data changed | Status |
|---|---|---|---|
| Product single | Product list/header, EditProduct actions, `AiProductLifecycleService`, `AiProductContentSingleJob` | `product.ai_generate`, draft/job rows; Product mutation only via apply service | PARTIAL audited |
| Product bulk | ProductsTable actions, `ProductAiBulkWorkflowService`, `AIBulkApplyExecutor` | bulk permissions, manifests/items, selected content fields | PARTIAL audited |
| Draft review/apply | `ProductAiActionResolver`, `AIProductDraftApplyService`, Filament review actions | draft approval and allow-listed editorial fields | PARTIAL audited |
| Provider/runtime | AI providers, `AIManager`, `AIProviderPool`, `AiProviderReadinessService` | provider selection/request logs; no credentials in decisions | PARTIAL audited |
| Worker/queue | `AIManagedWorker`, `AIQueueHealth`, readiness/watchdog commands | desired state, heartbeat, queue jobs | PARTIAL; actual worker not started |
| Content/SEO/Post | `AIContentGovernance`, HVAC SEO engine, GenerateBlogDraftJob, PostAiWorkflowService | drafts/content fields and governance payload | PARTIAL |
| Technical/catalog | AI governance validators, Catalog evidence/Product data governance | technical claims and evidence; hard blocks retained | PARTIAL |
| Dealer/marketing | discovered services/pages/AI jobs where present | module-specific content and drafts | NOT_AUDITED end-to-end |

## Decision authorities

- Authorization: `BulkRuntimeAuthorizationService`, Filament `authorize`, SuperAdmin checks, and backend services.
- Product content eligibility: `ProductContentEligibilityPolicy` (identity and active conflict only).
- Claim/data governance: `AIContentGovernance`, `AiProductWarningClassifier`, technical validators and `AiGuardPolicy`.
- Lifecycle: `AiProductContentStateResolver`, `AiProductStateCompatibility`, `AIJobStateMachine` and `BulkAiRolloutPolicy`.
- Apply integrity: `ProductAiApplyReadiness`, `AIProductDraftApplyService`, payload/content/technical hashes.
- Operational readiness: `AIWorkerReadinessService`, `AiProviderReadinessService`.
- Rollout: `SingleOperatorControlledRolloutPolicy`; it is a hard operational policy while enabled and does not grant permissions.

## Current findings

| ID | Severity | Evidence | Classification | Action |
|---|---|---|---|---|
| AI-01 | P1 fixed | `SingleOperatorControlledRolloutPolicy::active()` returned false for enabled malformed config, allowing callers that gate on `active()` to skip the rollout assertion | Configuration fail-open | Enabled malformed rollout stays active; `assertOperator` returns `SINGLE_OPERATOR_CONFIGURATION_INVALID`; regression added |
| AI-02 | P2 fixed | `AiGuardPolicy` labelled an explicit `WARN` equal to default as `DEFAULT`, hiding whether admin config was effective | Explainability/config drift | Reports `ADMIN_CONFIG`; invalid configured value reports `INVALID_CONFIG_FALLBACK`; locked prefixes remain `SYSTEM/BLOCK` |
| AI-03 | Design retained | `ProductContentEligibilityPolicy` requires minimum identity and active-conflict checks, not manufacturer evidence for content/SEO scope | Intentional decoupling | Keep; technical claims remain governed by claim classifier |
| AI-04 | Design retained | `ProductAiApplyReadiness` protects technical fields, stale hashes and hard claim blockers | Data integrity hard guard | Keep; review/preview remains available where resolver exposes it |
| AI-05 | NOT_VERIFIED | Worker readiness and provider readiness are mandatory in generation preflight | Operational blocker | Need actual worker/provider test environment; no real provider used |
| AI-06 | NOT_VERIFIED | Several Dealer/Marketing/Post entry points exist outside Product browser matrix | Coverage gap | Trace and add module-specific tests before claiming certification |

## Regression evidence

- AI-specific SQLite regression after the changes: 41 tests, 180 assertions passed. This covers generation readiness, bulk preflight, resolver state, editorial guard policy, rollout configuration, fake worker output and Post SEO-only stale-target protection.
- Product content and guard regression: 56 tests, 200 assertions passed. Full suite after the changes: 824 passed, 1 skipped, 4.895 assertions. Vite build passed.
- Browser AI matrix after the changes: 5 scenarios passed. These covered warning approval, historical duplicate handling, hard fact block, rollout denial for a non-operator and Super Admin apply.
- Disposable MySQL integration passed 79 tests and 328 assertions. The initial failure exposed output field ordering in MySQL JSON. Idempotency now hashes the sorted field set, and a dedicated regression covers key reordering.

The full AI certification gate remains PARTIAL because the actual worker heartbeat is OFFLINE on Local, the active provider was not called, and Dealer/Marketing end-to-end coverage is incomplete.

