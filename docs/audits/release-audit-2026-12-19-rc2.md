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

All are additive. The runbook requires a disposable restore rehearsal and records before/after counts for `products`, `faqs`, `faqables`, `quote_requests`, `leads`, `dealers`, `catalog_sources`, `catalog_models`, `ai_product_jobs`, `ai_product_drafts`, `hvac_bundles` and `hvac_bundle_items`.

## Verification matrix

| Check | Result at candidate review | Evidence |
| --- | --- | --- |
| Ancestry from RC4 | Pending merge commit SHA | `git merge-base --is-ancestor 20bcf17... HEAD` |
| Ancestry from RC1 | Pending merge commit SHA | `git merge-base --is-ancestor 789570a... HEAD` |
| PHPUnit | Re-run required on merge commit | Full suite command in runbook |
| Quick Quote desktop/mobile | Restored RC4 tests plus existing RC1 workflow | `QuickQuoteCapacityTest.php`, `quick-quote.spec.ts` |
| FAQ browser | Re-run required on merge commit | `playwright.faq.config.ts` |
| Dealer browser | Re-run required on merge commit | `playwright.dealer.config.ts` |
| HVAC browser | Re-run required on merge commit | `playwright.hvac.config.ts` |
| Product #739 | Read-only identity check required | SKU, model, slug, category, price, specs, media, SEO and evidence |
| Product Edit #650 | Browser/HTTP review required | Vietnamese Bundle Builder and protected fields |
| Product JSON-LD | Required | Existing Product schema plus configured bundle state |
| Merchant feed | Required | Bundle pricing and availability contract |
| Business Edit | Required | Export/preview/import contract |
| Product Transfer V2 | Required | Manifest/checksum and product identity |

## Known blockers and limits

- The 144 historical FAQ Product pivots pointing to missing Product IDs remain preserved and unmapped. This candidate does not infer remappings.
- One PHPUnit test remains skipped by its existing policy fixture. The candidate is not release-ready until the test report and skip rationale are accepted in review.
- Provider-backed AI, mail, R2/CDN, worker production heartbeat and remote schema parity require staging or Live operator checks.
- No Production deployment was performed.

## Verdict

`BLOCKED_PENDING_MERGE_TESTS` until the merge commit exists, both ancestry commands return exit code 0 and the required test/migration/browser matrix is recorded. The release scope is otherwise prepared for review.
