# Runbook v1.33.26-rc.5

Bản phát hành này thêm bulk review/publication cho FAQ. Không có migration mới. Không dùng migrate:fresh, migrate:refresh, db:wipe, git reset --hard, git clean, force push hoặc sửa dữ liệu FAQ để kiểm thử.

## 1. Preflight trên máy operator

Chạy bằng user sở hữu ứng dụng, không dùng root cho Composer/Artisan:

    set -euo pipefail
    app_dir=/home/lps_chonmaylanhcom/public_html
    release_tag=v1.33.26-rc.5
    cd "$app_dir"
    test "$(id -u)" != 0
    test "$(id -un)" = "$(stat -c %U "$app_dir")"
    test -z "$(git status --porcelain)"
    git fetch --prune --tags origin
    release_sha=$(git rev-parse --verify "refs/tags/$release_tag^{commit}")
    test "$(git show "$release_sha:VERSION" | tr -d '\r\n')" = 1.33.26-rc.5
    git ls-remote origin "refs/tags/$release_tag^{}" | awk '{print $1}' | grep -Fx "$release_sha"
    printf 'RELEASE_SHA=%s\n' "$release_sha"

Nếu worktree Live bẩn, dừng và lưu diff theo quy trình vận hành. Không reset hoặc xóa thay đổi.

## 2. Backup và restore rehearsal

Tạo MySQL options file private ngoài webroot, mode 600. Backup database và storage vào thư mục release-ops riêng. Kiểm tra gzip -t, tar -tzf và SHA-256. Restore vào database disposable trước khi cho phép release. Không đưa credential vào shell history.

## 3. Drain và maintenance

Ghi trạng thái worker/scheduler và pending jobs. Drain theo supervisor hiện hữu. Chỉ sau khi drain thành công mới bật maintenance:

    php artisan down --retry=60

Không xóa queue, heartbeat hoặc AI state. Không bật AI Desired State trong release này.

## 4. Apply code

    cd /home/lps_chonmaylanhcom/public_html
    git fetch --prune --tags origin
    git checkout --detach "$release_tag"
    composer install --no-dev --prefer-dist --optimize-autoloader
    php artisan migrate:status
    php artisan optimize:clear
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache

migrate:status phải được ghi vào release evidence. RC5 không có migration mới, vì vậy không chạy migration ngoài quy trình chuẩn của operator.

## 5. Smoke test và rollback

Kiểm tra /up, login Admin, FAQ list, quyền faq.edit chỉ thấy Duyệt, quyền faq.publish chỉ thấy Xuất bản, chọn lọc nhiều trang, bỏ chọn một FAQ và xác nhận thông báo. Kiểm tra một FAQ đã xuất bản trên FAQ hub/context frontend.

Nếu smoke test thất bại, giữ maintenance, dừng workers theo quy trình và checkout SHA trước release đã ghi trong evidence. Khôi phục code/cache trước, sau đó xác minh database không bị thay đổi ngoài migration status. Không rollback bằng reset dữ liệu.

## 6. Finish

Khởi động lại đúng các worker/scheduler đã drain, kiểm tra desired state, xem log và latency. Chỉ tắt maintenance sau khi smoke test và health check pass:

    php artisan up
    php artisan about --only=environment
    git rev-parse HEAD
    cat VERSION

Lưu RELEASE_SHA, SHA backup, trạng thái worker, smoke result và thời điểm tắt maintenance vào release evidence ngoài webroot.
