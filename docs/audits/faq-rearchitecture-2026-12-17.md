# FAQ rearchitecture — baseline and implementation evidence

Date: 2026-12-17. Scope: current dirty working tree; baseline measured before implementation changes. Existing unrelated changes are preserved.

**2026-12-18 incident update:** Local MySQL schema recovery and verified FAQ backfill have now been executed. Statements below describing unapplied local migrations are historical pre-recovery evidence, not current operational status. See [full-project regression incident report](full-project-regression-2026-12-18.md). The new audit also found all 144 Product FAQ pivots point to absent product IDs in both Local and the restored pre-recovery snapshot; assignment counts above do not prove valid target relationships.

## FAQ_BASELINE — PARTIAL
Read-only PDO transaction: MySQL 8.4.3 Community, utf8mb4_unicode_ci. 148 rows, 148 legacy active, 0 deleted. Product 144 assignments to 135 products; Post 4 assignments to 1 post; Category/Brand 0. Maximum assigned active: Product 4, Post 4.

Runtime command: `APP_ENV=testing CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php storage/framework/testing/faq-baseline.php`. Database transaction READ ONLY; rendering can write compiled views/logs. Exit 2 is the pre-existing probe's expected failure when hub schema exceeds 12.

| Route | Status | HTML bytes | SQL total | FAQ SQL | Schema questions | Elapsed ms |
|---|---:|---:|---:|---:|---:|---:|
| hub | 200 | 230863 | 115 | 1 | 148 | 1996 |
| home | 200 | 88010 | 426 | 1 | 6 | 7643 |
| landing | 200 | 112176 | 306 | 1 | 8 | 1586 |
| price | 200 | 48832 | 135 | 1 | 4 | 1323 |
| sampled product | 404 | 6586 | 2 | 0 | 0 | 18 |
| blog | 200 | 50241 | 123 | 1 | 4 | 1362 |
| category | 500 | 1358106 | 4 | 1 | 0 | 4790 |

Single-process sequential sample; not controlled warm/cold benchmark or production latency. Category error: missing `hvac_product_taxonomies`, originating ProductFilterService:193. Product sample picked by FAQ count without public eligibility; no PDP success inferred. Brand/calculator and query plans NOT_VERIFIED at baseline.

## FAQ_DUPLICATES — PARTIAL
Exact raw question+answer SHA256: one group of 131 records, 130 excess. Normalized questions: 18 unique, 130 excess. Additional lexical candidate pairs: 0 at Jaccard >=0.8, minimum 5 unique tokens, after exact normalized-question dedup. This is a lexical heuristic, NOT semantic model verification. No deletion/merge executed.

## FAQ_RENDER_ROOT_CAUSE — FAIL (baseline)
`app/Http/Controllers/MiscController.php:46` fetches all active FAQs with get(); `resources/views/pages/faq.blade.php:1` renders and serializes the entire collection. Shared context section is unbounded. Collapsed answers remain in HTML. Product/blog writers can create active shared FAQs from draft AI content.

## Decisions
Existing FAQ requires human review before new public visibility. Semantic Q&A was requested behind a default-OFF flag, but is NOT implemented in this working tree. No live provider calls were made. Database is default search driver. No production deployment or data deletion authorized by implementation approval.

## Implementation and verification
Updated 2026-12-18. This is a partial implementation, not a release-ready declaration. File references below point to implementation entry points; test commands are recorded separately.

## FAQ_DATA_MODEL — PARTIAL
Additive migration `database/migrations/2026_12_17_020000_add_faq_governance.php:1` adds review status, provenance/evidence, topics, revisions, feedback and anonymous query aggregates. Existing rows default to needs_review. Migration down is intentionally non-destructive. `app/Models/Faq.php:1` prevents new model records from self-publishing and revokes review after content/evidence edits. Revisions currently cover publication, not every substantive edit; canonical merge/evidence-context metadata remains missing. No migration was applied to the local MySQL catalogue.

## PAGINATION — PASS (tested contract)
`app/Services/Faq/DatabaseFaqSearch.php:10` uses SQL pagination, default 12, stable ID tie-break and validated criteria. No corpus download for JavaScript pagination. `tests/Feature/FaqSearchPaginationTest.php:30` covers first/second/last/out-of-range and search beyond page one.

## SEARCH_DATABASE — PARTIAL
`app/Services/Faq/DatabaseFaqSearch.php:10` implements the interface with parameterized normalized LIKE token matching over approved FAQ. `app/Http/Controllers/MiscController.php:45` injects the interface. No FULLTEXT candidate strategy, MySQL EXPLAIN, query cache or exact model/SKU ranking has been implemented. Leading-wildcard LIKE remains a scaling risk.

## SEARCH_MEILISEARCH — NOT_VERIFIED
No adapter, live server verification, queue sync or outage fallback implemented. Effective driver is forced to database; no infrastructure/dependency change was made.

## SEARCH_TYPESENSE — NOT_VERIFIED
No adapter, live server verification, queue sync or outage fallback implemented.

## VIETNAMESE_SEARCH — PARTIAL
`app/Services/Faq/FaqHighlighter.php:1` and model normalization support tested accented/unaccented matching and escaped highlight markup. Search includes answers outside the first page. Combining marks, phrase ranking, SKU priority and typo capability are not comprehensively covered. Snippets are prefixes rather than match-centered excerpts.

## FILTERS — PARTIAL
Topic, explicit context and stable sort criteria exist in `app/Services/Faq/DatabaseFaqSearch.php:10`. Advanced type/stage/model filters and popular ranking are missing. The unsupported popular sort option has been removed from settings validation and admin UI.

## CONTEXT_MAPPING — PARTIAL
`app/Services/Faq/FaqContextResolver.php:21` bounds queries and fills product slots from direct, category, then explicit global FAQ. Blog/category/brand use explicit relations; post topic fallback is available. Tests cover bounded selection and ordering. Model-specific evidence compatibility across inherited contexts, cross-page deep links and contextual more links remain incomplete.

## ADMIN_UI — PARTIAL
`app/Filament/Pages/FaqControlCenter.php:16` provides overview/topics/analytics/zero-results/candidates/exact-duplicates/feedback/settings. Save operations require permissions and validate module scope; duplicate previews cap each group at 20 rows but retain up to 50 group queries. FAQ resource publication requires evidence and publish permission. No semantic duplicate review/merge or complete permission separation for analytics/review/merge exists. Admin pre-migration screens are not fully guarded.

## AI_WORKFLOW — PARTIAL
`app/Services/Faq/FaqPublicationService.php:1` creates/reuses inactive exact-match candidates and publishes through a human gate. Post workflow and recovery paths preserve existing attachments. No live AI calls were made. Evidence validation currently checks manual verified/source metadata, not source correctness or unsupported factual claims. Concurrent candidate inserts can race without a unique fingerprint contract. Full product AI writer coverage and semantic dedup remain incomplete.

## SEMANTIC_QA — FAIL (requested functionality absent)
The setting is forced OFF because retrieval, provider contract, citation validation and fake-provider tests are not implemented. Default-OFF alone does not satisfy the approved request.

## ZERO_RESULT_ANALYTICS — PARTIAL
`app/Services/Faq/FaqAnalytics.php:1` stores daily normalized aggregates and rejects common PII patterns. The controller records page-one searches. No retention/pruning, broad PII guarantee or related-search/topic/advisor zero-result experience is implemented. Request logs, browser URLs/history and third-party tracking privacy require further verification.

## FEEDBACK — PARTIAL
`app/Http/Controllers/FaqFeedbackController.php:1` validates publication, accepts helpful/reason, hashes session IDs with HMAC and deduplicates by day. Routes provide throttle and web CSRF. Tests cover anonymous analytics/feedback. Reason UI, retention and use in editorial ranking remain incomplete.

## SEO — PARTIAL
`resources/views/pages/faq.blade.php:41` emits page-aware canonical and filtered noindex metadata; FAQ schema uses the visible page. Central serializer uses script-safe JSON encoding. Browser tests verify FAQPage updates with AJAX without replacing unrelated schema. Full PDP combined FAQ/Q&A emitter audit and equality on every render path are not complete.

## ACCESSIBILITY — PARTIAL
`resources/views/components/faq-item.blade.php:1` uses native buttons, heading/region IDs and ARIA controls; answers remain visible without JavaScript. Browser coverage includes keyboard/hash and five viewports. Cross-page hash resolution, repeated FAQ IDs in multiple modules and real assistive-technology testing are not verified.

## PERFORMANCE — NOT_VERIFIED
SQL pagination and bounded contextual queries remove the original all-corpus render path. No controlled before/after route metrics, reviewed 1k/10k corpus benchmarks, memory/p50/p95, MySQL query plans or public query cache/invalidation measurements exist. Baseline single-route timings must not be treated as comparative performance proof.

## SECURITY — PARTIAL
Publication gates, permission checks, escaped text/highlights, script-safe JSON, validation, CSRF and route throttles exist. `app/Services/Faq/FaqSchema.php:7` plus public query guards fail closed before migration; regression checks empty results without new-column SQL. Flag `enabled` controls hub AJAX enhancement only; OFF preserves server-side GET/pagination and review visibility, not a complete old-UI rollback. Privacy coverage, evidence truth validation, all mutation bypasses, rate-limit abuse and admin pre-migration behavior remain incomplete.

## TEST_RESULTS — PARTIAL
Executed 2026-12-18:
- `npm run build`: PASS, Vite 8.3.8, 4.20s. Nonfatal Node module.register deprecation and plugin timing warnings.
- Combined PHPUnit: FaqSearchPaginationTest, FaqFrontendContractTest, FaqContextTest, FaqFilamentControlCenterTest, FaqAnalyticsFeedbackTest, PostAiFaqCandidateWorkflowTest, PublicUrlContractTest, AiContentWorkflowConsolidationTest and BtuCalculatorGovernanceTest: PASS, 45 tests / 271 assertions / 10305ms.
- Final combined rerun after backfill/settings tests and removal of unsupported popular sort: PASS, 47 tests / 283 assertions / 11005ms.
- After adding backfill idempotency and arbitrary settings-scope rejection: `php vendor/bin/phpunit tests/Feature/FaqSearchPaginationTest.php tests/Feature/FaqFilamentControlCenterTest.php --no-coverage`: PASS, 11 tests / 78 assertions / 4467ms.
- `npx playwright test --config=playwright.faq.config.ts`: PASS, 3 passed / 0 failed / 0 skipped, 38.1s. Dedicated guarded SQLite database only; external hosts blocked. Covers 375/768/1024/1440/1920 viewports, keyboard/ARIA/hash, debounce/race, popstate/schema and no-JS GET.
- Artifacts: `storage/framework/testing/faq-playwright-report` and `storage/framework/testing/faq-playwright-results` (generated, not release evidence for MySQL).
- Full project suite, Pint, isolated MySQL integration, paid/live AI, external search services, backup/restore and production deployment: NOT_RUN.

## FILES_CHANGED — PARTIAL INVENTORY
FAQ-owned additions: additive governance migration; `app/Services/Faq/*`; `app/Models/FaqTopic.php`; `app/Console/Commands/BackfillFaqSearch.php`; `app/Http/Controllers/FaqFeedbackController.php`; FAQ Control Center PHP/Blade; FAQ feature tests; dedicated Playwright config/setup/seeder/spec; this audit.

FAQ integration edits: FAQ model and context model relations; AppServiceProvider; Misc/Product/Blog/Brand/Page/Landing/PriceList/BTU controllers; FAQ resource and shared relation manager; post AI workflow/recovery page; permissions and web routes; shared schema serializer; FAQ components/hub/context views; app.js/faq.js and generated Vite assets. Several integration files were already dirty for unrelated work. This list is not an attribution of every working-tree change to FAQ; unrelated product/HVAC/import/quote changes were preserved. A fully reconciled per-file diff inventory remains pending.

## RELEASE_READINESS — FAIL
Do not deploy as a completed master-task implementation. Mandatory missing gates include semantic Q&A implementation, scalable MySQL search/benchmark evidence, cache invalidation, evidence/context correctness, optional adapter contracts, full privacy/retention, complete rollback/backup verification and a reconciled diff review. Existing FAQ data was not deleted or auto-approved; no local catalogue migration, production deployment, commit or push was performed. Before migration, public FAQ queries intentionally return empty rather than expose unreviewed legacy data or reference missing governance columns.
