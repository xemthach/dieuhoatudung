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

## Content Studio extension — 06-12-2026

Studio extends the existing Product/Blog jobs. `ContentTask → ArticleComposer → AIManager/AIProviderPool → existing draft → ContentDraftEditor → existing review/apply service`. ContentMediaResolver uses MediaFile identity/usage/hash evidence and the existing storage/CDN services. It does not infer official Product identity from generated pictures. Planning and writing keep separate Gateway sessions and a shared draft budget. Rewriting a section locks that draft and preserves its other sections/media.

AiGuardPolicy remains the editorial authority for Studio and normal Blog generation. AIContentGovernance remains the fact authority. Unverified/ambiguous claims may be removed and the remaining text verified; no unsafe claim is allowed through. Approval intersects requested output groups even when a submitted field list is wider. Product/Post evidence and media are rechecked before mutation. No second gateway, policy engine or lifecycle was added.

Implementation boundaries, remaining capability gaps and evidence are in [ai-content-studio.md](ai-content-studio.md). Provider availability, vision/research/image editing and Production billing must not be inferred from capability labels or fake test results.
