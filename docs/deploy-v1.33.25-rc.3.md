# Đưa v1.33.25-rc.3 lên Live

RC3 cập nhật Product Business Edit, Fact Check Policy Center và giao diện. Tag có sẵn Vite assets. Live đang ở RC2 sẽ không có migration mới. Nếu Live ở v1.33.24 hoặc cũ hơn, kiểm tra những migration còn pending trên bản sao trước khi nâng cấp. [Runbook RC2 và các kiểm tra kế thừa](deploy-v1.33.25-rc.2.md)

## 1. Xác định bản đang chạy và lấy tag

SSH bằng tài khoản owner của website. Dùng đường dẫn dưới đây nếu đúng với bản cài hiện tại. Dán cả cặp ngoặc để khi gặp lỗi chỉ khối lệnh kết thúc.

```bash
(
  set -euo pipefail
  umask 077
  site_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.25-rc.3
  ops_dir=/home/lps_chonmaylanhcom/release-ops/$release_tag
  cd "$site_dir"
  test "$(id -u)" -ne 0
  test "$(id -un)" = "$(stat -c %U .)"
  git status --short
  test -z "$(git status --porcelain)"
  cat VERSION
  git fetch origin "refs/tags/$release_tag:refs/tags/$release_tag"
  source_sha=$(git rev-parse HEAD)
  release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
  remote_sha=$(git ls-remote origin "refs/tags/$release_tag^{}" | awk '{print $1}')
  test "$release_sha" = "$remote_sha"
  test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = "${release_tag#v}"
  git merge-base --is-ancestor "$source_sha" "$release_sha"
  php artisan migrate:status --no-ansi
  mkdir -p "$ops_dir"
  chmod 700 "$ops_dir"
  printf '%s\n' "$source_sha" > "$ops_dir/previous-sha.txt"
  printf '%s\n' "$release_sha" > "$ops_dir/release-sha.txt"
  git show "$release_sha:deploy.sh" > "$ops_dir/deploy.sh"
  bash -n "$ops_dir/deploy.sh"
  printf 'SOURCE_SHA=%s\nRELEASE_SHA=%s\n' "$source_sha" "$release_sha"
)
```

Nếu worktree có thay đổi, lưu diff và các tệp liên quan vào thư mục private rồi xử lý từng khác biệt trước khi chạy lại. Đối chiếu SHA đích với commit của tag trên GitHub. [Tag v1.33.25-rc.3](https://github.com/xemthach/dieuhoatudung/releases/tag/v1.33.25-rc.3)

## 2. Diễn tập, sao lưu và chuẩn bị proof

1. Diễn tập nâng cấp từ bản sao DB và storage của Live trên staging. Dùng chính tag RC3. Kiểm tra migration, Product và Fact Check với dữ liệu thử theo bước 4.
2. Trong khung bảo trì Live, chờ các job đang chạy kết thúc, dừng đúng worker của site và bật `php artisan down --retry=60`. Sao lưu DB, `storage`, `.env` và nguồn/media lưu bên ngoài ứng dụng theo cấu hình thực tế.
3. Đặt `database.sql.gz`, `storage.tar.gz` và `verified-release.json` trong thư mục `release-ops/v1.33.25-rc.3` đã tạo. Thử phục hồi bản sao DB và storage vào môi trường riêng, đối chiếu hash và điền proof từ kết quả thực tế. Lấy `source_sha` và `release_sha` từ các tệp ở bước 1. [Lệnh sao lưu và mẫu proof](deploy-v1.33.25-rc.2.md#3-drain-worker-backup-dbstorage-và-restore-thử)

## 3. Chạy deploy theo tag

Khi backup và proof đã sẵn sàng, chạy khối dưới với `--check`. Sau `PREFLIGHT=PASS`, chạy lại cùng khối với `--apply` ở dòng cuối.

```bash
(
  set -euo pipefail
  site_dir=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.25-rc.3
  ops_dir=/home/lps_chonmaylanhcom/release-ops/$release_tag
  release_sha=$(cat "$ops_dir/release-sha.txt")
  bash "$ops_dir/deploy.sh" --app-dir "$site_dir" --tag "$release_tag" --sha "$release_sha" \
    --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
    --proof "$ops_dir/verified-release.json" --already-in-maintenance --check
)
```

`--apply` checkout đúng SHA, cài dependency từ lockfile, chạy migration pending, dựng cache Laravel, chạy quy trình catalogue kế thừa từ RC2 và đối chiếu dữ liệu. Khi thấy `CODE_READY_FOR_OPERATOR_CHECK`, site vẫn ở chế độ bảo trì. Dùng đường dẫn `REPORT=` để xem kết quả. Nếu lỗi, giữ chế độ bảo trì và worker ở trạng thái dừng để đọc log và kiểm tra bước lỗi.

## 4. Kiểm tra và mở site

- Trên staging, export Business Edit, sửa tên một sản phẩm thử nghiệm và import bằng chế độ **Cập nhật**. Kiểm tra SKU, tên cũ/mới trong preview, giá trị giữ lại ở các ô trống và kết quả sau khi xác nhận. Kiểm tra thêm tệp Transfer đã bị sửa bị từ chối. Tạo lại các preview Business Edit còn chờ từ bản cũ theo SKU.
- Trên staging, lưu thay đổi Fact Check có lý do, tải lại trang và kiểm tra giá trị đã lưu, giá trị hiệu lực và khả năng từ chối sửa rule hệ thống. Xem các giao diện Product, Blog và Admin trên cả điện thoại và desktop.
- Trên Live, đối chiếu `cat VERSION`, `git rev-parse HEAD`, `php artisan migrate:status --no-ansi`, manifest và các báo cáo parity. Nếu nâng cấp từ trước RC1, dùng bước đồng bộ registry Dealer của RC2 theo quyền đã phê duyệt. Khởi động lại đúng worker của site và kiểm tra heartbeat trước khi chạy `php artisan up`. Sau đó kiểm tra GET `/up`, trang chủ, một trang Product, `/admin` và log mới. Dùng thao tác chỉ đọc khi kiểm tra Live.
- Khi cần rollback, dùng SHA cũ từ `previous-sha.txt`, kiểm tra tương thích schema rồi phục hồi code, dependency và cache theo SHA đó trong chế độ bảo trì. Giữ các cột additive. Xác minh site và worker trước khi mở lại. [Quy trình rollback RC2](deploy-v1.33.25-rc.2.md#6-mở-site-và-rollback-code-khi-cần)
