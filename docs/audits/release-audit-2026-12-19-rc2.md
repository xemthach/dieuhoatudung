# Release audit v1.33.26-rc.2

## Merge identity

- Candidate branch `release/v1.33.26-rc.2` is built in a separate worktree from Live RC4 commit `20bcf17c97e4840e299c596e77ba8a85d3a9f5d4`.
- RC1 commit `789570a237c3c995831da20072c5720e3a8072af` was integrated with a real `--no-ff` merge commit.
- Merge base is `cbcc8bfdc03f07911c2d6ad881edc2fedebd8977`.
- The published RC4 tag object dereferences to `20bcf17c97e4840e299c596e77ba8a85d3a9f5d4`. The published RC1 tag dereferences to `789570a237c3c995831da20072c5720e3a8072af`.

## Three-way review

### RC4-only changes retained

- Quick Quote null-capacity fix from `cee1fae` remains in the merged controller and FormRequest.
- `product_capacity_btu` is derived from the server-side snapshot and stays `NULL` when the resolver has no value.
- Submission token validation and idempotent persistence remain intact.
- RC4 Quick Quote feature and browser tests were restored because RC1 removed them from its tree.
- RC4 Composer dependency lock, package lock, Filament assets and the RC4 Vite baseline remain selected where RC1 had no corresponding change.

### RC1-only changes retained

- FAQ governance, server-side pagination/search, feedback, zero-result analytics and FAQ Control Center.
- Dealer onboarding, stable identity, media workflow and governed AI draft controls.
- HVAC Catalogue graph, evidence, compatibility, systems, variants and Bundle Builder.
- Product, Quote, AI governance, schema and Merchant integration.

### Git-merge conflicts resolved

| File | Decision |
| --- | --- |
| `CHANGELOG.md` | Kept RC4 release history, RC1 feature section and added the RC2 candidate section. |
| `DEPLOY.md` | Added RC2 as the top candidate, retained RC4 and previous runbook links. |
| `README.md` and `VERSION` | Set to `1.33.26-rc.2`. |
| `QuoteController.php` | Used the RC1 server-authoritative snapshot capacity line while preserving RC4 Quick Quote behavior and tests. |
| `public/build/manifest.json` | Kept RC1 asset manifest because the merged tree contains the matching RC1 bundle assets. |

## Lockfile and assets

- `composer.lock` was inherited from RC4 because RC1 has no lockfile delta relative to the merge base.
- `package-lock.json` and `package.json` were inherited from RC4 for the same reason.
- Vite manifest and Filament asset files were checked against the selected lockfile tree. `npm run build` must be rerun on the merge commit before release review.
- The merge contains the RC4 Filament font and vendor assets required by the lockfile-selected Filament version.

## Migration set from Live RC4

The candidate adds six migrations relative to RC4.

1. `2026_12_16_010000_create_hvac_catalogue_graph.php`
2. `2026_12_16_010100_create_hvac_variant_groups.php`
3. `2026_12_16_010200_create_hvac_exchange_packages.php`
4. `2026_12_17_020000_add_faq_governance.php`
5. `2026_12_19_090000_add_pricing_mode_to_hvac_bundles.php`
6. `2026_12_19_100000_add_verification_status_to_hvac_bundles.php`

All are additive. The disposable MySQL rehearsal `rc2_rehearsal_tmp_20261219` ran the RC4 schema first, then all six candidate migrations. Before the six migrations, `hvac_bundles` and `hvac_bundle_items` were absent. Afterward they existed with zero rows. The remaining business table counts were zero before and after on the empty rehearsal database. The runbook records before/after counts for `products`, `faqs`, `faqables`, `quote_requests`, `leads`, `dealers`, `catalog_sources`, `catalog_models`, `ai_product_jobs`, `ai_product_drafts`, `hvac_bundles` and `hvac_bundle_items`.

## Verification matrix

| Check | Result at candidate review | Evidence |
| --- | --- | --- |
| Ancestry from RC4 | PASS (`cacf4dcf79fb58a5dc35a886033ce3955d808267`) | `git merge-base --is-ancestor 20bcf17... HEAD` |
| Ancestry from RC1 | PASS (`cacf4dcf79fb58a5dc35a886033ce3955d808267`) | `git merge-base --is-ancestor 789570a... HEAD` |
| PHPUnit | PASS on merge commit | 990 cases, 988 pass, 2 conditional skips, 5.308 assertions |
| Quick Quote desktop/mobile | Restored RC4 tests plus existing RC1 workflow | `QuickQuoteCapacityTest.php`, `quick-quote.spec.ts` |
| FAQ browser | PASS after rerun | Full run had 2/3 pass with one debounce race timeout. The failed accordion case passed alone, giving 3/3 across reruns. |
| Dealer browser | PASS after locale fixture fix | 3/3 pass with `APP_LOCALE=vi` and `APP_FALLBACK_LOCALE=vi`. |
| HVAC browser | PASS on merge commit | 2/2 pass on isolated MySQL. |
| Product #739 | Read-only identity check required | SKU, model, slug, category, price, specs, media, SEO and evidence |
| Product Edit #650 | Browser/HTTP review required | Vietnamese Bundle Builder and protected fields |
| Product JSON-LD | Required | Existing Product schema plus configured bundle state |
| Merchant feed | Required | Bundle pricing and availability contract |
| Business Edit | Required | Export/preview/import contract |
| Product Transfer V2 | Required | Manifest/checksum and product identity |


## Final verification details

- Composer lock resolves Laravel Framework v13.47.0, Filament v5.12.6 and Symfony Mailer v7.4.26.
- package-lock remains lockfileVersion 3 with Vite ^8.3.8 and Alpine ^3.15.12.
pm run build passed on the merge worktree.
- Product #739 was not mutated during candidate preparation. Its ID, SKU, model and category were read from the separate Local database. Product #650 authenticated admin E2E has no dedicated candidate fixture and remains staging/manual coverage.
- Quick Quote server-authoritative capacity behavior is covered by the adapted RC4 assertion. An explicit client capacity cannot override the catalogue snapshot.
- Migration rehearsal before counts were products=0, faqs=0, faqables=0, quote_requests=0, leads=0, dealers=0, catalog_sources=0, catalog_models=0, ai_product_jobs=0, ai_product_drafts=0, and the two HVAC bundle tables absent. After counts preserved all existing zero values and created hvac_bundles=0, hvac_bundle_items=0.
## Known blockers and limits

- The 144 historical FAQ Product pivots pointing to missing Product IDs remain preserved and unmapped. This candidate does not infer remappings.
- Two PHPUnit tests remain conditionally skipped by the existing suite. They require the operator import workbook and Windows-1258 conversion support. This is recorded for release review and does not fail the candidate gate.
- Provider-backed AI, mail, R2/CDN, worker production heartbeat and remote schema parity require staging or Live operator checks.
- No Production deployment was performed.

## Verdict

`READY_FOR_RELEASE_REVIEW`. Merge commit `cacf4dcf79fb58a5dc35a886033ce3955d808267` has both ancestry parents. Full PHPUnit is 990 cases with 988 pass and 2 conditional skips. Quick Quote, FAQ rerun, Dealer and HVAC browser gates pass. Product #650 authenticated admin E2E remains a fixture-limited check, so review should cover that route in staging.
