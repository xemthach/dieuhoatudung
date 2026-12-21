# Runbook v1.33.26-rc.2

**Phạm vi:** hướng dẫn operator nâng cấp Live theo candidate RC2.
**Trạng thái:** chưa deploy Production; mọi lệnh áp dụng bên dưới phải do operator có quyền thực hiện sau khi hoàn tất các gate.
**Nguồn:** local change set được review nối tiếp trực tiếp `v1.33.26-rc.1`. Tuy nhiên repository đã có tag/branch `v1.33.26-rc.2` khác, đang trỏ tới `04c8dd32fe9bea72b294e11c2efdb98df421aeb6` trên lịch sử RC4/RC1. Không được dùng tag đó cho runbook này; không force-move hoặc xóa ref. Release owner phải giải quyết conflict qua Git process được phê duyệt trước khi deploy.

RC2 sửa điều kiện Product technical edit cho HVAC indoor/outdoor component đã được xác minh, làm chắc browser fixture/cleanup và cập nhật Vite CSS asset cùng manifest. RC2 **không có migration mới** so với RC1.

> Không chạy `migrate:fresh`, `migrate:refresh`, `db:wipe`, `db:seed`, rollback toàn bộ, `git reset --hard`, `git clean` hoặc thao tác ghi dữ liệu ngoài quy trình release. Không đưa mật khẩu, APP_KEY, token, R2 credential hoặc giá trị `.env` vào shell history, Git, log hay proof.

## 1. Điều kiện bắt buộc trước Live

Chỉ tiếp tục khi tất cả điều kiện sau đã có bằng chứng:

- Release commit và tag `v1.33.26-rc.2` đã được tạo/publish bởi quy trình Git được phê duyệt.
- SHA tag đã được đối chiếu với remote; `VERSION` trên tag là `1.33.26-rc.2`.
- Staging chạy đúng commit/tag, migration, PHPUnit, Vite build và browser smoke.
- Database Live và storage đã backup thành công.
- Cả database backup và storage backup đã restore thử trên môi trường disposable.
- Workers đã drain/stop đúng chương trình của site; scheduler và queue được ghi nhận.
- Worktree trên Live sạch; local changes được owner phân loại trước, không bị reset hoặc ghi đè.
- Có `verified-release.json` lưu ngoài webroot, mode riêng tư, với các hash và trạng thái thật.

Local audit RC2 có kết quả: PHPUnit 987 tests / 986 passed / 1 skipped / 5.885 assertions; Product browser 2/2; HVAC 2/2; FAQ 3/3; Dealer 3/3; Vite build PASS. Đây là bằng chứng Local, không thay thế staging/Live proof.

## 2. Xác minh tài khoản, source và tag

**Hard blocker trước mọi lệnh deploy:** xác nhận release owner đã giải quyết tag conflict và cung cấp SHA immutable được phê duyệt cho đúng code set này. Release implementation đã review là `2413fa1d1c5ce423287ddd985d3dae54ed318b05`; các commit sau đó chỉ bổ sung audit/runbook corrections. Tag đang tồn tại `v1.33.26-rc.2` lại trỏ tới `04c8dd32fe9bea72b294e11c2efdb98df421aeb6`. Không chạy các bước bên dưới khi hai giá trị này chưa được reconciled. Runbook này không cho phép tự xóa, di chuyển hoặc force-update tag.

Nếu SSH đang là root, xác minh owner rồi mở shell riêng của owner ứng dụng. Không chạy Composer/Artisan deploy bằng root.

```bash
site_user=$(stat -c %U /home/lps_chonmaylanhcom/public_html)
if test "$site_user" = root; then
  echo 'Owner ứng dụng là root; dừng deploy'
else
  runuser -l "$site_user"
fi
```

Chạy nguyên khối trong shell owner:

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.26-rc.2
  cd "$app_dir"
  test "$(id -u)" != 0
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  pwd
  stat -c '%U:%G %n' . .env storage bootstrap/cache
  test -z "$(git status --porcelain)"
  git fetch --prune --tags origin
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = 1.33.26-rc.2
  git ls-remote origin "refs/tags/$release_tag^{}" | awk '{print $1}' | grep -Fx "$release_sha"
  printf 'RELEASE_SHA=%s\n' "$release_sha"
  git rev-parse HEAD
  git describe --tags --always
)
```

Nếu `git status --porcelain` không rỗng, dừng. Lưu diff, bản sao và SHA-256 vào thư mục private ngoài webroot theo quyết định của owner; không dùng reset/clean để làm sạch.

## 3. Backup database, storage và môi trường

Tạo MySQL options file private, mode `600`, ngoài webroot. Không đặt mật khẩu trực tiếp trong command line.

```bash
(
  set -euo pipefail
  umask 077
  app_dir=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2
  mysql_options=/PATH_PRIVATE/MYSQL_OPTIONS
  live_database=LIVE_DATABASE_NAME
  test "$(id -u)" != 0
  test "$(id -un)" = "$(stat -c %U "$app_dir")"
  test -f "$mysql_options"
  test "$(stat -c %a "$mysql_options")" = 600
  mkdir -p "$ops_dir"
  chmod 700 "$ops_dir"
  cd "$app_dir"
  test -z "$(git status --porcelain)"
  git rev-parse HEAD > "$ops_dir/previous-sha.txt"
  php artisan down --retry=60
  mysqldump --defaults-extra-file="$mysql_options" \
    --single-transaction --quick --routines --triggers --set-gtid-purged=OFF \
    "$live_database" | gzip > "$ops_dir/database.sql.gz"
  tar -czf "$ops_dir/storage.tar.gz" storage
  cp -- .env "$ops_dir/env.backup"
  gzip -t "$ops_dir/database.sql.gz"
  tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
  sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" \
    > "$ops_dir/backup-sha256.txt"
)
```

Restore `database.sql.gz` vào database disposable và `storage.tar.gz` vào thư mục disposable trước khi apply. Không restore vào database Live. Chạy migration candidate trên bản restore, ghi kết quả và so sánh trước/sau các bảng nghiệp vụ tối thiểu:

```text
products
faqs
faqables
quote_requests
leads
dealers
catalog_sources
catalog_models
ai_product_jobs
ai_product_drafts
hvac_bundles
hvac_bundle_items
```

Vì RC2 không thêm migration, việc restore rehearsal vẫn bắt buộc để chứng minh backup và schema hiện tại tương thích với code/tag.

## 4. Tạo release proof riêng tư

Tạo file `$ops_dir/verified-release.json` bằng editor private. Không dùng giá trị mẫu. `source_sha` là SHA trong `previous-sha.txt`; `release_sha` là SHA tag; hash backup lấy trực tiếp từ file backup. Chỉ ghi `PASS` khi đã thực sự chạy; không biến `NOT_RUN` thành `PASS`.

Mẫu cấu trúc:

```json
{
  "verified_at": "YYYY-MM-DDTHH:MM:SS+07:00",
  "verified_by": "OPERATOR_ID",
  "source_sha": "40_HEX_OLD_SHA",
  "release_sha": "40_HEX_RC2_SHA",
  "database_sha256": "SHA256_DATABASE_SQL_GZ",
  "storage_sha256": "SHA256_STORAGE_TAR_GZ",
  "database_restore": "PASS",
  "storage_restore": "PASS",
  "migration_upgrade": "PASS",
  "local_validation": "PASS",
  "staging": "PASS",
  "workers_drained": true,
  "workers_stopped": true
}
```

Không dùng `WAIVED_BY_OPERATOR` cho RC2; `deploy.sh` chỉ hỗ trợ waiver lịch sử cho v1.33.20.

## 5. Preflight không áp dụng

Chạy `--check` trước. Lệnh này chỉ validate tag, ancestry, backup/proof, migration status và điều kiện cài đặt; không checkout, không chạy Composer, không migrate và không đổi dữ liệu.

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2
  release_tag=v1.33.26-rc.2
  cd "$app_dir"
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  bash deploy.sh \
    --app-dir "$app_dir" \
    --tag "$release_tag" \
    --sha "$release_sha" \
    --db-backup "$ops_dir/database.sql.gz" \
    --storage-backup "$ops_dir/storage.tar.gz" \
    --proof "$ops_dir/verified-release.json" \
    --already-in-maintenance --check
)
```

Chỉ tiếp tục khi output có `PREFLIGHT=PASS`, `RELEASE_SHA` đúng tag và không có lỗi. Nếu bước backup đã bật maintenance thì dùng `--already-in-maintenance`; nếu chưa bật, không thêm cờ này.

## 6. Áp dụng guarded release

`--apply` là thao tác ghi và chỉ được operator chạy sau khi đã xem output `--check`, xác minh proof, backup/restore, staging và worker state. Script giữ maintenance nếu có lỗi; không tự restore database hoặc tự rollback migration.

```bash
(
  set -euo pipefail
  app_dir=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.26-rc.2
  release_tag=v1.33.26-rc.2
  cd "$app_dir"
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  bash deploy.sh \
    --app-dir "$app_dir" \
    --tag "$release_tag" \
    --sha "$release_sha" \
    --db-backup "$ops_dir/database.sql.gz" \
    --storage-backup "$ops_dir/storage.tar.gz" \
    --proof "$ops_dir/verified-release.json" \
    --already-in-maintenance --apply
)
```

`deploy.sh` sẽ kiểm tra worktree sạch, tag immutable, remote tag, `VERSION`, backup hash, restore/validation proof, owner, migration status và business fingerprint. Không sửa lỗi bằng cách bỏ qua guard.

## 7. Read-only smoke sau apply

Khi maintenance vẫn bật, kiểm tra:

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  test "$(cat VERSION)" = 1.33.26-rc.2
  git rev-parse HEAD
  git describe --tags --always
  php artisan migrate:status --no-ansi
  php artisan products:governance-health --json
  php artisan ai:queue-health --json
  php artisan schedule:list --no-ansi
  test -f public/build/manifest.json
  test -L public/storage
  curl -fsS http://127.0.0.1/up
)
```

Đọc `public/build/manifest.json` và xác nhận toàn bộ asset được tham chiếu tồn tại, gồm CSS fingerprint RC2 đã commit. Không xóa asset cũ bằng tay ngoài commit/tag đã review.

Kiểm tra thủ công bằng HTTPS và tài khoản phù hợp:

- trang chủ và `/up`;
- `/san-pham`;
- Product HVAC đã có configuration verified;
- Product chỉ có dàn lạnh/dàn nóng nhưng chưa có configuration verified không lộ hướng dẫn nội bộ;
- `/admin`, Product edit, quyền và audit history;
- `/faq?page=2`, `/bao-gia`, `/bang-gia`, `/blog`, `/dai-ly`;
- JSON-LD Product và Merchant feed;
- ảnh/media hiện có;
- không có HTTP 5xx, queue error hoặc cache error mới.

Không sử dụng GET route có mutation để smoke test. Không tạo hoặc sửa Product thật trong smoke test nếu không có workflow được phê duyệt.

## 8. Worker, scheduler và mở site

Chỉ restart đúng process đã được drain/stop và đúng tên trong Supervisor thực tế. Ghi lại SHA, status và heartbeat mới; không thay tên chương trình theo ví dụ.

```bash
supervisorctl status
# restart đúng program đã ghi nhận, theo quy trình vận hành hiện tại
supervisorctl status
```

Sau khi web, database, cache, worker, scheduler và smoke checks đều PASS, operator chạy:

```bash
cd /home/lps_chonmaylanhcom/public_html
php artisan up
```

Theo dõi 5xx, queue health, scheduler, logs và các trang Product trong khoảng giám sát vận hành đã quy định. Ghi report cuối cùng ngoài webroot.

## 9. Khi có lỗi hoặc cần rollback

- Giữ maintenance bật.
- Giữ workers dừng.
- Lưu deploy report và lỗi đầy đủ.
- Không chạy rollback migration tự động.
- Không restore database nếu chưa xác định lỗi cần phục hồi dữ liệu và có phê duyệt.
- Với lỗi code-only, dùng SHA trước đó theo quy trình release dưới maintenance, cài đúng lockfile, rebuild cache, restart đúng worker và chạy lại smoke.
- Chỉ restore DB/storage từ backup đã verify khi được operator phê duyệt; sau restore phải đối chiếu dữ liệu và ghi proof mới.

## 10. Bằng chứng local cho Dealer hotfix

Các thay đổi Dealer/AI hiện tại đã được kiểm tra trên local change set; đây không phải bằng chứng staging/Live và không được dùng để bỏ qua các hard blocker ở trên.

### Logo chữ và open_basedir

- Resolver chỉ thử `storage/app/private/fonts/DejaVuSans.ttf` rồi `vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf`; không dò `/usr/share/fonts`, `C:\\Windows\\Fonts`, không dùng `@is_file` và không tắt `open_basedir`.
- Subprocess PHP đã khởi động với `-d open_basedir=...` trước khi bootstrap Laravel, tạo logo cho tên tiếng Việt `Điện Lạnh Ánh Dương`, xác nhận font thuộc application/vendor allowlist, MIME `image/png` và byte length lớn hơn 0. Đây là bằng chứng CLI subprocess, chưa phải PHP-FPM thực tế.
- Khi thiếu font, lỗi ổn định là `TTF_FONT_UNAVAILABLE`; khi thiếu GD/FreeType hoặc encode/store thất bại, service trả mã lỗi nghiệp vụ tương ứng.
- Nếu transaction tạo Dealer thất bại, chỉ logo initials mới được tạo và track trong cùng service instance mới được cleanup. Logo manual hoặc deterministic logo đã tồn tại không bị xóa; retry không tạo Dealer duplicate hoặc bản ghi dở dang.

### Dealer AI policy block

- Claim bị policy `BLOCK` chuyển thành trạng thái terminal `blocked` với mã ổn định `policy_blocked`, `validation_errors` theo field bị ảnh hưởng và technical log operator-facing; không bị phân loại thành `unknown_exception`.
- Job không gọi lại provider cho payload không đổi sau policy block; Blog delegation không tạo thêm provider call. Apply-time revalidate theo policy hiện tại trước khi sửa Dealer public.
- `AUTO_REWRITE` được normalize và validate lại sau rewrite. Các field không vi phạm không xuất hiện trong lỗi policy của field vi phạm.

### Kết quả kiểm tra

- `php artisan test tests/Feature/Dealer*.php`: **98/98 passed, 555 assertions**.
- `npx playwright test tests/browser/dealer-module.spec.ts --config=playwright.config.ts`: **7/7 passed** trên SQLite mới trong `storage/framework/testing`; bao phủ `/dai-ly`, trang chi tiết, homepage Dealer section, desktop/mobile, map, filter, review moderation và geolocation fallback.
- `npm run build`: **PASS**; Vite tạo manifest và asset fingerprint mới.
- `git diff --check`: **PASS**; Git chỉ cảnh báo chuyển CRLF/LF cho một số file, không có whitespace error.

Bằng chứng này không bao gồm PHP-FPM runtime thực tế, R2/CDN object read/write/delete, provider-backed AI, staging, worker Production hoặc Live smoke.

## 11. Giới hạn chứng nhận

Runbook này không chứng nhận thay cho operator các phần chưa chạy tại Local/staging:

- remote schema parity;
- provider-backed AI và mail;
- R2 object write/read/delete hoặc CDN;
- worker heartbeat Production;
- dữ liệu và technical evidence Product ngoài phạm vi test/evidence đã kiểm chứng.

RC2 chỉ được đánh dấu hoàn tất sau khi có commit/tag immutable, backup/restore rehearsal, staging proof và guarded Live preflight tương ứng.
