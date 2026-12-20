# Runbook cập nhật Live lên v1.33.26-rc.1

Runbook này dành cho operator có quyền owner trên máy chủ Live. Agent đã push code và tag lên GitHub nhưng không tự deploy Production.

## 1. Xác minh tag và source

Chạy từng khối trong subshell. Không chạy `git reset --hard`, `git clean`, `git pull` merge tự động hoặc source `deploy.sh`.

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.26-rc.1
  cd "$app_dir"
  test "$(id -u)" != 0
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  git status --short
  test -z "$(git status --porcelain)"
  git fetch --prune --tags origin
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  remote_sha=$(git ls-remote origin "refs/tags/$release_tag^{}" | awk '{print $1}')
  test "$release_sha" = "$remote_sha"
  test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = "${release_tag#v}"
  printf 'RELEASE_TAG=%s\nRELEASE_SHA=%s\n' "$release_tag" "$release_sha"
)
```

Nếu worktree Live dirty, lưu diff và danh sách file ra thư mục private ngoài webroot rồi dừng. Không overwrite thay đổi operator chưa xác minh.

## 2. Backup và restore rehearsal

Tạo thư mục private ngoài application root. Dùng file MySQL options có mode `600`, không đặt password trong command history.

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1
  mysql_options=/private/path/mysql-options.cnf
  live_database=LIVE_DATABASE_NAME
  test "$(id -un)" != root
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  mkdir -p "$ops_dir"
  chmod 700 "$ops_dir"
  cd "$app_dir"
  php artisan down --retry=60
  mysqldump --defaults-extra-file="$mysql_options" --single-transaction --quick --routines --triggers --set-gtid-purged=OFF "$live_database" | gzip > "$ops_dir/database.sql.gz"
  tar -czf "$ops_dir/storage.tar.gz" storage
  cp -- .env "$ops_dir/env.backup"
  sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" > "$ops_dir/backup-sha256.txt"
  gzip -t "$ops_dir/database.sql.gz"
  tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
)
```

Restore both archives to a disposable database and storage directory. Run the complete migration set on the restored copy. Verify the following tables and counts before and after migration. `products`, `faqs`, `faqables`, `quote_requests`, `leads`, `dealers`, `catalog_sources`, `catalog_models`, `ai_product_jobs`, `ai_product_drafts`, `hvac_bundles`, `hvac_bundle_items`.

Create `verified-release.json` in the private release directory. It must contain the exact `source_sha`, `release_sha`, database and storage hashes, `database_restore: PASS`, `storage_restore: PASS`, `migration_upgrade: PASS`, `local_validation: PASS`, `staging: PASS`, `workers_drained: true`, `workers_stopped: true`, `verified_at` and `verified_by`.

## 3. Staging validation

Use the same tag and restored database on staging.

- Run `php artisan migrate --force` and `php artisan migrate:status --no-ansi`.
- Open FAQ hub, search with Vietnamese accented and unaccented text, page 2, feedback and keyboard accordion.
- Open Dealer onboarding, save an inactive draft, edit stable code and slug, and open AI draft preview without calling a real provider.
- Open Product #739 and verify existing Product identity is unchanged.
- Open Product Edit and use `Bộ máy & phụ kiện` with synthetic verified products. Confirm a candidate bundle remains candidate when evidence is missing.
- Test one complete Cassette bundle, one wall-mounted pair, one ducted configuration and one VRV system quote.
- Verify Quote, Product JSON-LD, Merchant feed, Business Edit preview and Product Transfer V2 round-trip.
- Run `php artisan test --colors=never` and the FAQ, Dealer and HVAC Playwright configs against isolated staging data.

## 4. Preflight on Live

Record the current SHA, version, migration status, queue worker command, scheduler command, desired worker state and active jobs. Stop the correct site worker after active jobs drain. Do not retry all notification jobs.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  git rev-parse HEAD
  cat VERSION
  php artisan migrate:status --no-ansi
  php artisan ai:queue-health --json > /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/ai-queue-before.json
  supervisorctl status
)
```

Run deploy preflight using the existing guarded script. The script requires a clean worktree, tag/SHA parity, backups, proof and worker drain.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  release_sha=$(git rev-parse --verify 'refs/tags/v1.33.26-rc.1^{commit}')
  bash deploy.sh \
    --app-dir /home/lps_chonmaylanhcom/public_html \
    --tag v1.33.26-rc.1 \
    --sha "$release_sha" \
    --db-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/database.sql.gz \
    --storage-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/storage.tar.gz \
    --proof /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/verified-release.json \
    --already-in-maintenance --check
)
```

Review `PREFLIGHT=PASS`. Stop if the script reports dirty worktree, remote tag mismatch, incomplete proof, schema drift or worker state mismatch.

## 5. Apply release

Run the same command with `--apply` only after preflight and staging proof pass.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  release_sha=$(git rev-parse --verify 'refs/tags/v1.33.26-rc.1^{commit}')
  bash deploy.sh \
    --app-dir /home/lps_chonmaylanhcom/public_html \
    --tag v1.33.26-rc.1 \
    --sha "$release_sha" \
    --db-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/database.sql.gz \
    --storage-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/storage.tar.gz \
    --proof /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.1/verified-release.json \
    --already-in-maintenance --apply
)
```

The script installs the locked Composer dependencies, runs additive migrations, rebuilds Laravel caches and leaves maintenance enabled for operator checks. It also records business fingerprints before and after migration.

## 6. Read-only smoke checks

While maintenance is still enabled, verify code and schema.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  git rev-parse HEAD
  cat VERSION
  php artisan migrate:status --no-ansi
  php artisan route:list --no-ansi > /tmp/v1.33.26-routes.txt
  php artisan ai:queue-health --json
  curl -fsS http://127.0.0.1/up
)
```

Check the home page, one product detail, `/faq?page=2`, `/bao-gia`, `/bang-gia`, `/blog`, `/dai-ly`, `/san-pham` and `/admin` through the normal HTTPS endpoint. Verify FAQ search, Product detail with no configured bundle, Quote validation and Merchant feed response.

## 7. Worker and scheduler gate

Start the existing OS-managed worker with the reviewed queue and timeout. The worker must report the new release SHA and a fresh heartbeat before the site opens. Do not start workers from an HTTP request.

```bash
php artisan ai:managed-health-check
php artisan ai:queue-health --json
php artisan schedule:list --no-ansi
```

Restore the previously recorded desired worker state intentionally. Start the scheduler through the existing supervisor or cron integration. Confirm no unreviewed jobs are retried globally.

## 8. Open site and verify

Only after web, database, cache, worker and scheduler checks pass, run:

```bash
php artisan up
curl -fsS https://dieuhoa-tudung.com/up
```

Monitor `storage/logs/laravel.log`, queue health, HTTP 5xx rate, FAQ zero-result counts, Quote persistence and worker heartbeat for the first observation window.

## 9. Rollback

Keep maintenance enabled if any smoke check fails. Preserve the deploy report. Do not run `migrate:rollback` automatically because the release migrations are additive and the database may contain new rows. Restore the verified database backup only after the operator confirms the failure requires data restoration. For a code-only issue, checkout the previous SHA under maintenance, reinstall its locked dependencies, rebuild caches, restart the matching worker and rerun read-only checks.
