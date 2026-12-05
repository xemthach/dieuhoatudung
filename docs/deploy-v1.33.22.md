# Nâng cấp Live lên v1.33.22

## Phạm vi

Bản v1.33.22 sửa một phần Global Settings: Hero Slide đọc giới hạn/MIME ảnh chung, Brand dùng giới hạn logo, và cache không lưu fallback của caller. Hai trường review cũ được giữ và chỉ đọc. Không có migration Settings mới. Audit toàn hệ thống, PHP web/proxy và staging Live vẫn PARTIAL; không tuyên bố đã hoàn tất.

Từ v1.33.20 hoặc cũ hơn, bản này còn chứa migration và dataset review catalogue của v1.33.21. Script kiểm tra và nạp dataset catalogue sau migration; nếu dữ liệu đã duyệt hoặc thay đổi khác snapshot, bước verify có thể dừng — giữ maintenance, kiểm tra khác biệt và xử lý theo runbook, không xóa hay hạ trạng thái duyệt. Nếu site đã chạy v1.33.21, script vẫn kiểm tra lại gói này.

Chạy deploy.sh bằng bash, không source hoặc exec. Mỗi khối là subshell đầy đủ; không gõ set -e vào shell SSH đăng nhập. Script dừng tại maintenance để operator kiểm tra.

## 1. Đúng owner, đúng repository, giữ thay đổi cũ

Nếu đang là root, xác định owner rồi mở shell owner:

```bash
stat -c '%U %G %n' /home/lps_chonmaylanhcom/public_html
# Thay SITE_OWNER bằng owner vừa xác minh, không dùng root.
runuser -l SITE_OWNER
```

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  test "$(id -un)" != root
  test "$(id -un)" = "$(stat -c %U .)"
  git status --short
  git rev-parse HEAD
  cat VERSION
  git remote get-url origin
  git fetch --prune --tags origin
  git rev-parse 'v1.33.22^{commit}'
  git ls-remote origin 'refs/tags/v1.33.22*'
  test "$(git show v1.33.22:VERSION | tr -d '\r\n')" = 1.33.22
  git merge-base --is-ancestor HEAD 'v1.33.22^{commit}'
  git ls-tree -r --name-only v1.33.22 -- data/catalogue/releases/catalogue-review-2026.12.02.1
)
```

Nếu chưa có tag hoặc SHA remote/local khác, dừng. Nếu worktree bẩn (ví dụ manifest/CSS hoặc deploy.sh cũ), sao lưu từng file/diff vào thư mục private ngoài public_html, xem khác biệt rồi giải quyết từng file theo hướng dẫn dirty-worktree trong DEPLOY.md. Không reset --hard, git clean hoặc ép checkout để vượt kiểm tra.

## 2. Dừng ghi, backup và thử restore

Ghi `supervisorctl status` (hoặc process manager thực dùng), chờ job Import/Export/R2/AI kết thúc, ngừng nhận job mới và dừng đúng worker của site. Maintenance không tự dừng worker. Dùng file MySQL options có quyền 600 chứa credentials ở thư mục private, không dán mật khẩu vào command/history.

```bash
(
  set -euo pipefail
  umask 077
  cd /home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.22
  mysql_options=/PATH_PRIVATE/mysql-backup.cnf
  live_database=TEN_DB_LIVE
  test -z "$(git status --porcelain)"
  test -f "$mysql_options"
  mkdir -p "$ops_dir"
  chmod 700 "$ops_dir"
  git rev-parse HEAD > "$ops_dir/previous-sha.txt"
  git rev-parse 'v1.33.22^{commit}' > "$ops_dir/release-sha.txt"
  git show v1.33.22:deploy.sh > "$ops_dir/deploy.sh"
  bash -n "$ops_dir/deploy.sh"
  php artisan down --retry=60
  mysqldump --defaults-extra-file="$mysql_options" --single-transaction --quick --routines --triggers --events --set-gtid-purged=OFF "$live_database" | gzip > "$ops_dir/database.sql.gz"
  tar -czf "$ops_dir/storage.tar.gz" storage
  cp -- .env "$ops_dir/env.backup"
  gzip -t "$ops_dir/database.sql.gz"
  tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
  sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" > "$ops_dir/backup-sha256.txt"
)
```

Backup thêm các PDF Catalog ngoài storage vào kho private. Giữ APP_KEY, credential R2, bucket, CDN và DNS. Restore DB/storage vào môi trường riêng, kiểm tra counts và fingerprint dữ liệu, thử migration và apply dataset ở bản sao. Không dùng restore test để ghi đè database Live.

## 3. Proof của đúng release và backup

Tạo `$ops_dir/verified-release.json` trong editor private; điền SHA/hash thật. Chỉ ghi PASS sau khi phép kiểm tương ứng hoàn tất. Không chép waiver bản R2 cũ.

```json
{
  "verified_at": "YYYY-MM-DDTHH:MM:SS+07:00",
  "verified_by": "OPERATOR",
  "source_sha": "SHA_CODE_DANG_CHAY",
  "release_sha": "SHA_CUA_TAG_V1_33_22",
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

## 4. Preflight rồi apply

```bash
(
  set -euo pipefail
  app_root=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.22
  release_sha=$(git -C "$app_root" rev-parse 'v1.33.22^{commit}')
  bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.22 --sha "$release_sha" \
    --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
    --proof "$ops_dir/verified-release.json" --already-in-maintenance --check
)
```

Chỉ sau PREFLIGHT=PASS, chạy khối sau. Script có thể tốn thời gian vì fingerprint Catalog lớn; giữ phiên SSH bằng tmux nếu có. Khi lỗi, script giữ maintenance và ghi report. Không tự `artisan up` khi apply/verify chưa thành công.

```bash
(
  set -euo pipefail
  app_root=/home/lps_chonmaylanhcom/public_html
  ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.22
  release_sha=$(git -C "$app_root" rev-parse 'v1.33.22^{commit}')
  bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.22 --sha "$release_sha" \
    --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
    --proof "$ops_dir/verified-release.json" --already-in-maintenance --apply
)
```

## 5. Đối soát và mở site

Đọc thư mục REPORT do script in ra: business-before/after/after-dataset phải khớp; catalogue-check/preview/apply/verify phải thành công. Applied count của site cũ có thể nhỏ hơn tổng nếu dữ liệu đã có; verify kiểm scope bộ dữ liệu, không yêu cầu toàn DB site bằng Local.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  test "$(cat VERSION | tr -d '\r\n')" = 1.33.22
  php artisan migrate:status --no-ansi
  php artisan catalogue:dataset verify data/catalogue/releases/catalogue-review-2026.12.02.1
  php artisan route:list --path=admin/catalogue-dossier
  php artisan queue:restart
)
```

Khởi động lại đúng worker bằng process manager, kiểm tra tiến trình dùng SHA mới và queue health. Sau khi kiểm tra thành công mới `php artisan up`. Đăng nhập SuperAdmin, mở `/admin/catalogue-dossier`, xem counts và tải file; mở sản phẩm cũ, tìm kiếm và so sánh. Nếu không có PDF tại Live, review data vẫn đọc được; phê duyệt phải bị chặn rõ.

Trong Cài đặt website → Display → Giới hạn Upload, kiểm tra giá trị ảnh chung, logo Brand, MIME và phần chẩn đoán PHP của request. Tại Hero Slide → Background chọn Hình ảnh: helper phải phản ánh ảnh chung đã lưu. Thử upload trên staging với PNG 6,3 MB khi giới hạn 20.480 KB; file vượt ngưỡng và MIME bị cấm phải bị từ chối. Đối chiếu PHP-FPM `upload_max_filesize`, `post_max_size` và Nginx `client_max_body_size` qua cấu hình đang chạy hoặc operator; số của PHP CLI không chứng minh PHP-FPM. Không đổi ngưỡng Live chỉ để kiểm thử.

Muốn duyệt: cung cấp nguyên bộ PDF tại thư mục private ngoài webroot, giữ cây relative_path trong dataset. Cấu hình `CATALOGUE_SOURCE_ROOT=/private/catalogue-root` trong env, chạy `php artisan config:cache`, rồi `php artisan catalogue:sources-check`. Lệnh phải báo đủ 28 checked/0 errors. Gói Git hiện không chứa 1,1 GB PDF; thiếu bản PDF có thể bàn giao là giới hạn công bố, không được đổi hash hay bỏ verify.

## 6. Lỗi, chạy lại và phục hồi

- Sai checksum/thiếu dataset: giữ maintenance, lấy lại đúng checkout SHA; không sửa nội dung gói version cũ.
- Xung đột model/source/statement: đọc khóa lỗi trong output. Không bỏ qua. Đối chiếu nguồn/dữ liệu đích và quyết định ngoài transaction lỗi trước khi dry-run lại.
- Lỗi giữa lô: transaction rollback dossier và receipt. Chạy lại check → dry-run → apply → verify. Cùng version với manifest khác bị chặn.
- Migration thất bại: không rollback mù. Xem migration status và schema thực; dùng forward fix đã kiểm trên bản sao. Rollback dossier có dữ liệu bị chặn để giữ bằng chứng.
- Cần quay code cũ: workers dừng, maintenance giữ nguyên, checkout SHA trong previous-sha.txt sau khi kiểm tra worktree sạch; composer install và clear/rebuild cache. Giữ các bảng dossier mới, không drop. Restore toàn DB chỉ theo quyết định sự cố riêng, đã backup các ghi phát sinh sau release.

## Cài mới từ Git

Clone đúng SHA/tag, `composer install --no-dev --prefer-dist --optimize-autoloader`, cấu hình .env riêng, APP_KEY mới chỉ cho cài mới; trỏ database trống và quyền storage theo owner. Chạy migrate → dataset check → dry-run → apply → verify như `docs/catalogue-dataset-release.md`. Assets được commit theo manifest. Không cần thư mục PDF dev hay OCR để nạp gói review. Phải cấp SuperAdmin bằng quy trình quản trị dự án; không dùng tài khoản mẫu/seed demo trên production.
