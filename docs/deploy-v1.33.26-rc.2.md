# Runbook v1.33.26-rc.2

Candidate này nâng cấp trực tiếp từ Live v1.33.25-rc.4. Production chưa được thay đổi trong quá trình chuẩn bị candidate.

## 1. Verify candidate and ancestry

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.26-rc.2
  cd "$app_dir"
  test "$(id -u)" != 0
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  git fetch --prune --tags origin
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = "1.33.26-rc.2"
  git merge-base --is-ancestor 20bcf17c97e4840e299c596e77ba8a85d3a9f5d4 "$release_sha"
  git merge-base --is-ancestor 789570a237c3c995831da20072c5720e3a8072af "$release_sha"
  git ls-remote origin "refs/tags/$release_tag^{}" | awk '{print $1}' | grep -Fx "$release_sha"
  printf 'RELEASE_SHA=%s\n' "$release_sha"
)
```

## 2. Backup and restore rehearsal

Use a MySQL options file with mode `600` outside the webroot. Enable maintenance only after active requests and the site worker are drained.

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2
  mysql_options=/private/path/mysql-options.cnf
  live_database=LIVE_DATABASE_NAME
  mkdir -p "$ops_dir"; chmod 700 "$ops_dir"
  cd "$app_dir"
  php artisan down --retry=60
  mysqldump --defaults-extra-file="$mysql_options" --single-transaction --quick --routines --triggers --set-gtid-purged=OFF "$live_database" | gzip > "$ops_dir/database.sql.gz"
  tar -czf "$ops_dir/storage.tar.gz" storage
  cp -- .env "$ops_dir/env.backup"
  sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" > "$ops_dir/backup-sha256.txt"
  gzip -t "$ops_dir/database.sql.gz"; tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
)
```

Restore both backups to a disposable database and storage directory. Run the six candidate migrations on the restore copy. Record rows before and after for these 12 tables.

`products`, `faqs`, `faqables`, `quote_requests`, `leads`, `dealers`, `catalog_sources`, `catalog_models`, `ai_product_jobs`, `ai_product_drafts`, `hvac_bundles`, `hvac_bundle_items`.

Do not remap the known historical FAQ Product pivots. Record the mismatch and keep the rows unchanged.

## 3. Staging checks

Use the candidate merge commit on staging and run:

```bash
php artisan migrate --force
php artisan migrate:status --no-ansi
php artisan test --colors=never
npm run build
```

Run the following browser configs against isolated staging data.

```bash
npx playwright test --config playwright.faq.config.ts
npx playwright test --config playwright.dealer.config.ts
HVAC_MYSQL_DATABASE=hvac_catalogue_browser_candidate npx playwright test --config playwright.hvac.config.ts
```

Run the restored RC4 Quick Quote checks through the normal entry points.

```bash
php artisan test --filter QuickQuoteCapacityTest
npx playwright test tests/browser/quick-quote.spec.ts
```

## 4. Required manual matrix

- Product #739 retains ID, SKU, name, slug, category, price, technical specs, media, SEO and evidence.
- Product Edit #650 shows the Vietnamese Bundle Builder and keeps protected fields intact after reload.
- Wall-mounted configuration has one indoor and one outdoor component.
- Cassette configuration covers indoor, outdoor, compatible panel and wired or wireless controller.
- Wireless controller requiring a receiver rejects the configuration without its receiver.
- Ducted and floor-standing configurations preserve component ownership.
- VRV/VRF quote handles multiple indoor units and system members.
- Bundle pricing covers component sum, fixed set price, promotional set price, VAT and quote-only mode.
- Included accessories are counted once and optional accessories stay separate.
- Product detail shows only verified bundle components and candidate status when evidence is incomplete.
- Quote snapshot includes configured bundle items and pricing mode.
- Product JSON-LD and Merchant feed match the configured pricing and availability.
- Business Edit preview and Product Transfer V2 round-trip preserve SKU identity, checksums and provenance.

## 5. Live preflight

Record installed SHA, VERSION, migration status, worker state, scheduler command and active queue counts.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  git rev-parse HEAD
  cat VERSION
  php artisan migrate:status --no-ansi
  php artisan ai:queue-health --json > /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2/ai-queue-before.json
  supervisorctl status
)
```

Create `verified-release.json` outside the webroot with matching source SHA, candidate SHA, backup hashes, `database_restore: PASS`, `storage_restore: PASS`, `migration_upgrade: PASS`, `local_validation: PASS`, `staging: PASS`, `workers_drained: true`, `workers_stopped: true`, `verified_at` and `verified_by`.

## 6. Guarded deploy

Run preflight first.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  release_sha=$(git rev-parse --verify 'refs/tags/v1.33.26-rc.2^{commit}')
  bash deploy.sh \
    --app-dir /home/lps_chonmaylanhcom/public_html \
    --tag v1.33.26-rc.2 \
    --sha "$release_sha" \
    --db-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2/database.sql.gz \
    --storage-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2/storage.tar.gz \
    --proof /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2/verified-release.json \
    --already-in-maintenance --check
)
```

Continue with `--apply` only when the command prints `PREFLIGHT=PASS`. The script runs Composer install, migrations, Laravel caches and business fingerprints. It keeps maintenance enabled after apply.

## 7. Smoke, worker and scheduler

While maintenance is enabled, verify:

```bash
cd /home/lps_chonmaylanhcom/public_html
git rev-parse HEAD
cat VERSION
php artisan migrate:status --no-ansi
php artisan ai:queue-health --json
php artisan ai:managed-health-check
php artisan schedule:list --no-ansi
curl -fsS http://127.0.0.1/up
```

Check HTTPS home, Product #739, Product Edit #650, `/faq?page=2`, `/bao-gia`, `/bang-gia`, `/blog`, `/dai-ly`, `/san-pham`, JSON-LD and Merchant feed. Start the existing OS-managed worker only after code and cache checks pass. Verify worker SHA and fresh heartbeat.

## 8. Open and rollback

Run `php artisan up` only after web, DB, cache, worker and scheduler checks pass. Monitor 5xx, queue health and migration logs.

If a check fails, keep maintenance enabled and preserve the deploy report. Do not run automatic rollback migrations. For a code-only rollback, restore the previous RC4 SHA under maintenance, reinstall its lockfile dependencies, rebuild caches, restart the matching worker and rerun the smoke checks. Restore the verified DB backup only when data restoration is required and approved.
