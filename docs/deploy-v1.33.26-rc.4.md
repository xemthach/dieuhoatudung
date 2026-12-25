# Search hotfix runbook v1.33.26-rc.4

This candidate contains the `q` input boundary hotfix. It must be applied from the approved immutable SHA after review.

## Preflight

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.26-rc.4
  cd "$app_dir"
  test "$(id -u)" != 0
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  git status --short
  test -z "$(git status --porcelain)"
  git fetch --prune --tags origin
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = "1.33.26-rc.4"
  git merge-base --is-ancestor 790d1f0b05b4179734108a7fdb0c0d7535af69a4 "$release_sha"
  printf 'RELEASE_SHA=%s\n' "$release_sha"
)
```

## Backup and Maintenance

Keep the existing Maintenance state recorded. Do not enable AI Desired State. Drain and stop the two existing site workers as already documented by the current release workflow. Take a MySQL dump, storage archive and `.env` backup outside the webroot. Store hashes in the private release-ops directory.

## Apply

The hotfix has no migration. Use the existing guarded `deploy.sh` workflow with the candidate tag and proof. Run `--check` first, then `--apply` after backup and staging evidence pass.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  release_sha=$(git rev-parse --verify 'refs/tags/v1.33.26-rc.4^{commit}')
  bash deploy.sh \
    --app-dir /home/lps_chonmaylanhcom/public_html \
    --tag v1.33.26-rc.4 \
    --sha "$release_sha" \
    --db-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.4/database.sql.gz \
    --storage-backup /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.4/storage.tar.gz \
    --proof /home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.4/verified-release.json \
    --already-in-maintenance --check
)
```

Repeat the same command with `--apply` only after the check passes. The script should leave Maintenance enabled for smoke checks.

## Smoke checks

```bash
php artisan migrate:status --no-ansi
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan ai:queue-health --json
curl -fsS http://127.0.0.1/up
```

Verify these requests return without HTTP 500.

```text
GET /tim-kiem
GET /tim-kiem?q=
GET /tim-kiem?q[]=may%20lanh
GET /tim-kiem?q[][]=may%20lanh
GET /tim-kiem?q=m%C3%A1y%20l%E1%BA%A1nh
GET /api/search/suggest
GET /api/search/suggest?q[]=may%20lanh
GET /api/search/suggest?q=m%C3%A1y%20l%E1%BA%A1nh
```

Check that valid Vietnamese search keeps its existing result and SEO response. Do not change queue rows or AI Desired State. Restart the existing OS-managed workers only after the code/cache checks pass, verify a fresh heartbeat and matching SHA, then open Maintenance with `php artisan up`.

## Rollback

Keep Maintenance enabled on any failed smoke check. For a code-only rollback, restore the previous Production SHA under Maintenance, rebuild caches, restart the matching workers and rerun the smoke requests. No database rollback is required because this hotfix has no migration.
