Tài liệu nền hiện có tại docs/ai/AI_PRODUCT_TARGET_ARCHITECTURE.md. Bản bổ sung này ghi thay đổi audit ngày 05-12-2026 và tái sử dụng lifecycle của tài liệu nền.

# AI Governance — bổ sung kiến trúc hiện hành

Keep the existing authorities and make the decision contract explicit:

`Action → Context → Authorization → Policy/Settings → Lifecycle/Data integrity → Operational readiness → Decision → Next actions → Audit`

Decision categories:

- `ALLOW`: authorized, eligible, worker/provider ready.
- `WARN`: editorial quality or optional data issue; review can continue.
- `REVIEW_REQUIRED`: draft exists and needs human review.
- `BLOCK`: authorization, technical integrity, stale/concurrency, invalid state or required runtime dependency.

Precedence is security/authorization → technical/data integrity → lifecycle/workflow → operational readiness → configurable quality policy. Optional missing evidence remains scoped to claims that use it; content/SEO generation must not be blocked by unrelated catalogue evidence.

`AiGuardPolicy` owns configurable editorial modes. Locked prefixes remain system hard blocks. `SingleOperatorControlledRolloutPolicy` owns the explicit rollout exception and never grants a permission. `ProductContentEligibilityPolicy` owns content identity/conflict eligibility. `AIContentGovernance` and `AiProductWarningClassifier` own claim/content classification. `AIProductDraftApplyService` remains the only mutation authority for approved Product content.

Single and bulk operations call the same lifecycle/eligibility/data-integrity services. A preflight decision is rechecked before mutation. Every block carries a code, safe message, next action, policy source and audit context; secrets and out-of-scope records remain hidden. Historical terminal jobs do not block new generation unless the state resolver identifies a live conflict or invariant.

Remaining implementation work is module coverage, worker/provider integration and diagnostics UI refinement; do not bypass hard guards to simplify the workflow.
