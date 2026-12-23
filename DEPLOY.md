# Triển khai Điều Hòa Tủ Đứng

## Release candidate v1.33.26-rc.5

Use docs/deploy-v1.33.26-rc.5.md after backup, restore rehearsal, staging proof and preflight. This candidate adds bulk FAQ review/publication and has no new migration. Production is not updated by this change.

## Release candidate v1.33.26-rc.3

Dùng [runbook v1.33.26-rc.3](docs/deploy-v1.33.26-rc.3.md) để review candidate Dealer/AI/UI được xây từ RC2. Production chưa được cập nhật.
## Release candidate v1.33.26-rc.2

Dùng [runbook v1.33.26-rc.2](docs/deploy-v1.33.26-rc.2.md) để nâng cấp trực tiếp từ Live v1.33.25-rc.4. Candidate là merge commit có cả hai ancestry đã xác minh. Production chưa được cập nhật.

## Release candidate v1.33.25-rc.4

Xem [runbook RC4](docs/deploy-v1.33.25-rc.4.md).
## Release candidate v1.33.25-rc.3

Dùng [runbook v1.33.25-rc.3](docs/deploy-v1.33.25-rc.3.md) để nâng cấp theo tag, đối chiếu bản sao và kiểm tra Product Business Edit cùng Fact Check. Xác nhận SHA đang chạy trực tiếp trên máy chủ trước khi chuẩn bị proof.

## Release candidate v1.33.25-rc.2

Runbook hiện hành: [docs/deploy-v1.33.25-rc.2.md](docs/deploy-v1.33.25-rc.2.md). Bản này bao gồm source RC1, sửa Import Governance và bảo vệ owner/umask khi deploy. Tag RC1 giữ nguyên; source cần review ở nhánh `release/v1.33.25-rc.2`. Báo cáo kiểm thử/đồng bộ: [docs/releases/v1.33.25-rc.2.md](docs/releases/v1.33.25-rc.2.md). Nhiệm vụ này không triển khai hoặc sửa dữ liệu Live. Phiên bản Live phải đọc trực tiếp bởi operator trước khi lập proof, không suy luận từ main.

## Release candidate v1.33.25-rc.1

Hướng dẫn có tag cụ thể tại [docs/deploy-v1.33.25-rc.1.md](docs/deploy-v1.33.25-rc.1.md). Code ở nhánh `release/v1.33.25-rc.1`; Production chưa được agent cập nhật. Đây là bản thử nghiệm có Content Studio, Dealer Import/Export/AI draft và catalogue validation; còn phạm vi chưa chứng nhận, xem [readiness](docs/release/v1.33.25-rc.1.md). Giữ v1.33.24 trên Live cho tới khi operator có backup/restore/staging proof và chấp nhận bản RC. Mọi khối SSH dùng subshell; không dán `set -e` vào login shell hoặc source deploy.sh.

## Dealer vNEXT — chưa phát hành

Dealer vNEXT dùng Import/Export Center và AI Gateway hiện có; không chạy với tag v1.33.24. Migration schema Dealer đã tồn tại, nhưng backup/restore vẫn bắt buộc vì import receipts và AI jobs là dữ liệu nghiệp vụ. Xem [audit Dealer](docs/audits/dealer-vnext.md) và [runbook Dealer](docs/deploy-dealer-vnext.md). Chưa triển khai Production.

## Chuẩn bị bản Content Studio — chưa phát hành

Code Studio đang ở working tree sau v1.33.24; không dùng tag v1.33.24 để tìm tính năng này. Runbook chi tiết: [docs/deploy-content-studio.md](docs/deploy-content-studio.md). Có migration mới thêm nullable columns cho provider capabilities/routing, media evidence và kết quả session. Phải backup DB/storage, restore thử và đối chiếu trên bản sao trước Live. deploy.sh đã được bổ sung đối soát các cột gốc qua migration additive, không bỏ checksum. Trạng thái thực tế và giới hạn ở [audit Studio](docs/audits/ai-content-studio.md); không ghi staging/provider thật/R2/CDN là PASS khi chưa kiểm chứng. Agent chưa deploy Production.

## Nâng cấp v1.33.24 — Blog AI và catalogue UI

Chạy theo [docs/deploy-v1.33.24.md](docs/deploy-v1.33.24.md). Bản này sửa pagination catalogue, kiểm soát Blog AI và quyền ở shared AI form. Không có migration mới so v1.33.23. Bản build mới phải được tải theo Vite manifest để nhận style đúng. Preview video campaign còn finding riêng, xem docs/audits/ui-css-responsive-audit.md. Agent chưa triển khai Live.

## Nâng cấp v1.33.23 — AI Governance

Hướng dẫn chi tiết tại [docs/deploy-v1.33.23.md](docs/deploy-v1.33.23.md). Bản sửa AI này không có migration hoặc quyền mới. Audit toàn bộ vẫn PARTIAL, xem docs/audits/ai-implementation-regression.md. Operator phải xác minh staging/worker/provider phù hợp trước khi áp dụng Live.

## Nâng cấp Live lên v1.33.22 — Global Settings

Thực hiện [hướng dẫn v1.33.22](docs/deploy-v1.33.22.md). Đây là bản sửa một phần: audit toàn hệ thống còn PARTIAL, PHP web/proxy Live và staging chưa được agent xác minh. Không điền PASS cho kiểm tra chưa chạy; operator phải hoàn thành backup/restore và kiểm tra bản sao trước khi deploy. Không seed/reset SiteSetting. Xem docs/audits/global-settings-consistency.md.

## Cập nhật v1.33.21 — code và dataset catalogue review

**Dùng hướng dẫn mới [docs/deploy-v1.33.21.md](docs/deploy-v1.33.21.md).** Nó thay thế các khối chọn tag v1.33.20 bên dưới cho lần nâng cấp này. Dataset đã nằm cùng code; `deploy.sh` tự nạp DB sau migration và kiểm tra dữ liệu nghiệp vụ, không chỉ checkout file. Waiver v1.33.20 không áp dụng cho bản này. Chưa có thao tác triển khai Live bởi agent.

## Catalogue dossier: migration và vận hành

Gói dữ liệu review theo prompt v2 và các lệnh check/dry-run/apply/verify được ghi tại [runbook dataset](docs/catalogue-dataset-release.md). Gói nằm trong `data/catalogue/releases/catalogue-review-2026.12.02.1/`; phải phát hành cùng code và migration. Nó chứa hồ sơ chờ duyệt, chưa phải danh mục sản phẩm đã công bố.

Catalogue dossier là kho bằng chứng riêng, không phải Product import. Migration `2026_12_02_000001_create_catalog_dossier_tables` chỉ tạo bảng mới. Trước khi chạy trên Live, sao lưu database và storage theo quy trình bên dưới, thử restore bản sao, rồi mới chạy `php artisan migrate --force`. Migration không nạp catalogue mẫu, không tạo/sửa Product. Không dùng `migrate:fresh`, `migrate:refresh` hoặc seed dữ liệu catalogue trên Live.

Sau migration, trang `/admin/catalogue-dossier` cho phép tải CSV/XLSX/JSON, xem preview checksum/schema/tham chiếu/xung đột rồi nhập nguyên lô. Mỗi lần import chỉ thêm bản ghi chưa có; xung đột sẽ dừng cả lô. Import không chuyển liên kết Product nội bộ hoặc quyết định duyệt giữa môi trường. Dữ liệu nhập mới luôn ở `needs_review`.

Chỉ SuperAdmin hoặc tài khoản được cấp riêng các quyền `catalogue_dossier.view`, `.import`, `.export`, `.review` mới vào được trang/tác vụ tương ứng. Muốn công bố một fact: đặt đúng PDF ở đường dẫn nguồn private, xác minh SHA-256 bằng manifest, chọn Product đích thủ công, lưu lý do review, duyệt liên kết và duyệt từng statement. Thiếu PDF hoặc hash không khớp thì giữ `needs_review`; không đổi trạng thái để vượt qua kiểm tra.

CSV, XLSX và JSON dùng `schema_version=1`, manifest `content_sha256` trên các bản ghi canonical và checksum tệp được lưu trong receipt import. Có thể kiểm tra tệp không ghi DB bằng `php artisan catalogue:dossier-validate /path/to/file` ở Local/Testing. `catalogue:dossier-ingest` và `catalogue:dossier-export` cũng chỉ chạy ở Local/Testing; không chạy các lệnh này trên Live.

Migration rollback cố ý từ chối xóa bảng dossier nếu bất kỳ bảng nào có dữ liệu. Nếu cần gỡ tính năng sau khi đã nhập, giữ dữ liệu và dùng migration forward/di chuyển đã được kiểm chứng; không drop bảng bằng tay.

## Nâng cấp Live lên v1.33.20 — R2 / Media / CDN

v1.33.20 bao gồm v1.33.19 và bản sửa R2. Có migration 2026_11_30_000001_add_r2_sync_operation_diagnostics. Người dùng đã chấp nhận phát hành khi chưa thử PUT/GET/DELETE/CDN trên bucket R2 riêng. Điều này được ghi bằng WAIVED_BY_OPERATOR trong proof; không điền PASS cho phép kiểm tra chưa chạy. Agent chỉ push GitHub và viết hướng dẫn, không đổi dữ liệu hoặc cấu hình Live.

### 1. Vào đúng tài khoản và kiểm tra trạng thái

Nếu prompt SSH là root, xác minh owner bằng stat, sau đó mở shell của owner:

    site_user=$(stat -c %U /home/lps_chonmaylanhcom/public_html)
    if test "$site_user" = root; then echo 'Owner chưa đúng, dừng deploy'; else runuser -l "$site_user"; fi

Chạy cả cặp ngoặc trong từng khối sau. Dấu nhắc > nghĩa là shell đang chờ dấu ) đóng khối. Đừng dán set -e vào shell đăng nhập. Script chạy bằng bash, không dùng source hoặc exec. Với tài khoản owner:

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      cd "$app_root"
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      pwd
      git status --short
      git rev-parse HEAD
      git describe --tags --always
      cat VERSION
      php artisan migrate:status --no-ansi
      git fetch --prune --tags origin
      release_sha=$(git rev-parse --verify 'refs/tags/v1.33.20^{commit}')
      test "$(git show 'v1.33.20:VERSION' | tr -d '\r\n')" = 1.33.20
      git merge-base --is-ancestor HEAD "$release_sha"
      printf 'RELEASE_SHA=%s\n' "$release_sha"
    )

Nếu git status không rỗng, lưu diff, bản sao và SHA-256 của từng file vào thư mục private ngoài public_html. Trường hợp giống ảnh cũ với public/build và deploy.sh, làm theo mục “Nâng cấp Live lên v1.33.19” bên dưới để đối chiếu và chuyển từng file đã backup; thay ops_dir bằng thư mục của đợt v1.33.20. Không dùng git reset --hard, git clean hoặc checkout đè thay đổi chưa xác định. deploy.sh sẽ dừng khi worktree còn bẩn.

### 2. Giữ worker, DB và media

Ghi lại supervisorctl status, tên chương trình, queue, trạng thái AI worker và job đang chạy. Chờ Import/Export và R2 sync kết thúc, ngừng nhận việc mới rồi dừng đúng worker của site qua process manager hiện có. Đừng tắt một worker giữa transaction. Bật maintenance bằng owner; php artisan down không tự dừng worker.

Sao lưu DB, .env, storage public/private và file Catalog nguồn đang cấu hình. Dùng file MySQL options riêng có quyền 600, nằm ngoài document root và đọc được bởi owner. Trong ví dụ, thay MYSQL_OPTIONS và LIVE_DATABASE bằng giá trị thật; không đưa mật khẩu vào lịch sử shell. Nếu object R2 là dữ liệu nghiệp vụ duy nhất, xác nhận snapshot/version hoặc bản sao vận hành của bucket qua quy trình Cloudflare hiện có.

    (
      set -euo pipefail
      umask 077
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.20
      mysql_options=/PATH_PRIVATE/MYSQL_OPTIONS
      live_database=LIVE_DATABASE
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      test -f "$mysql_options"
      mkdir -p "$ops_dir"
      chmod 700 "$ops_dir"
      cd "$app_root"
      test -z "$(git status --porcelain)"
      git rev-parse HEAD > "$ops_dir/previous-sha.txt"
      git show 'v1.33.20:deploy.sh' > "$ops_dir/deploy.sh"
      bash -n "$ops_dir/deploy.sh"
      php artisan down --retry=60
      mysqldump --defaults-extra-file="$mysql_options" --single-transaction --quick --routines --triggers --set-gtid-purged=OFF "$live_database" | gzip > "$ops_dir/database.sql.gz"
      tar -czf "$ops_dir/storage.tar.gz" storage
      cp -- .env "$ops_dir/env.backup"
      if test -d 'data dieu hoa'; then tar -czf "$ops_dir/catalog-source-files.tar.gz" 'data dieu hoa'; fi
      gzip -t "$ops_dir/database.sql.gz"
      tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
      sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" > "$ops_dir/backup-sha256.txt"
    )

Giữ nguyên APP_KEY, .env, R2 credential, bucket, CDN URL và DNS. Restore DB và storage sang môi trường riêng để chứng minh backup dùng được; ghi kết quả thực. Ghi số bản ghi products, catalog_sources, media_files, r2_sync_jobs và r2_sync_items trước khi apply để đối chiếu sau migration. Backup/restore proof phải PASS thật, dù validation R2 đã được miễn.

### 3. Lập proof trung thực

Tạo file ops_dir/verified-release.json bằng editor private. Lấy source_sha từ previous-sha.txt; release_sha từ tag đã fetch; database_sha256 và storage_sha256 từ sha256sum đúng hai file backup. Thay timestamp và operator. Chỉ ghi workers_drained/workers_stopped true khi đã xác nhận. Ví dụ dưới đây dùng waiver được người dùng chấp nhận cho v1.33.20:

    {
      "verified_at": "YYYY-MM-DDTHH:MM:SS+07:00",
      "verified_by": "TEN_OPERATOR",
      "source_sha": "SHA_40_KY_TU_CUA_CODE_CU",
      "release_sha": "SHA_40_KY_TU_CUA_V1_33_20",
      "database_sha256": "SHA256_CUA_DATABASE_SQL_GZ",
      "storage_sha256": "SHA256_CUA_STORAGE_TAR_GZ",
      "database_restore": "PASS",
      "storage_restore": "PASS",
      "migration_upgrade": "WAIVED_BY_OPERATOR",
      "local_validation": "WAIVED_BY_OPERATOR",
      "staging": "WAIVED_BY_OPERATOR",
      "workers_drained": true,
      "workers_stopped": true,
      "waiver_authorized_at": "YYYY-MM-DDTHH:MM:SS+07:00",
      "waiver_authorized_by": "TEN_OPERATOR",
      "waiver_reason": "Operator chấp nhận triển khai v1.33.20 khi chưa thử R2 object write/read/delete và CDN trên bucket riêng.",
      "risk_accepted": true
    }

Nếu đã chạy kiểm thử migration trên DB clone hoặc validation Local/Staging thì dùng PASS cho từng trường đã có bằng chứng. Waiver chỉ được deploy.sh chấp nhận với tag v1.33.20 và metadata ở trên. Không dùng proof của v1.33.19 vì SHA release và hash backup khác.

### 4. Preflight, áp dụng và kiểm tra

Chạy --check trước. Chỉ chạy --apply khi PREFLIGHT=PASS. Hai khối dùng --already-in-maintenance vì bước 2 đã bật maintenance. Script giữ maintenance sau apply để operator kiểm tra; khi lỗi, không tự restore DB hoặc mở site.

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.20
      release_sha=$(git -C "$app_root" rev-parse --verify 'refs/tags/v1.33.20^{commit}')
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.20 --sha "$release_sha" \
        --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
        --proof "$ops_dir/verified-release.json" --already-in-maintenance --check
    )

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.20
      release_sha=$(git -C "$app_root" rev-parse --verify 'refs/tags/v1.33.20^{commit}')
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.20 --sha "$release_sha" \
        --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
        --proof "$ops_dir/verified-release.json" --already-in-maintenance --apply
    )

Đọc REPORT được in ra. business-before.json phải khớp business-after.json. Migration R2 mới phải ở trạng thái Ran; số dòng R2 job/item và media_files phải bằng trước migration. Kiểm tra CSS/JS từ public/build/manifest.json và quyền của storage/bootstrap/cache. Nếu đang mở shell root cho Supervisor, chỉ restart đúng worker đã dừng và xác minh queue default/ai_governed, SHA và heartbeat; không thay tên chương trình theo ví dụ cũ.

    (
      set -euo pipefail
      cd /home/lps_chonmaylanhcom/public_html
      test "$(id -un)" != root
      test "$(cat VERSION)" = 1.33.20
      git rev-parse HEAD
      php artisan migrate:status --no-ansi
      php artisan products:governance-health --json
      php artisan ai:queue-health --json
      test -f public/build/manifest.json
      test -L public/storage
    )

Trên Admin, Cài đặt website và Media & CDN dùng cùng nút kiểm tra S3 HeadBucket. PASS tại đây chỉ xác nhận bucket access; không khẳng định upload, xóa hoặc CDN đã hoạt động. Không bật tác vụ “Tải media thiếu lên R2” hoặc “Di chuyển URL” để thử tùy tiện trên Live. Nếu cấu hình “Xóa local file sau khi upload” đang bật, code mới chỉ xóa khi R2 và CDN đọc lại cùng SHA; cân nhắc tắt tùy chọn này trong Admin trước đợt đồng bộ đầu tiên. Sau khi operator xác nhận web, worker và log không có lỗi mới, owner chạy php artisan up rồi kiểm tra /up, /admin, Product và ảnh hiện có.

Khi có lỗi, giữ maintenance và worker dừng, lưu REPORT và dùng previous-sha.txt để xem khả năng quay lại code; migration R2 bổ sung cột/status, không tự rollback schema hoặc restore toàn DB. Giữ mọi media và audit log hiện có.

## Nâng cấp Live lên v1.33.19 — Export và Product Transfer

Tag v1.33.19 sửa checkbox Export và danh tính nguồn Catalog. Các thay đổi R2/Media đang phát triển không thuộc tag này. Agent không chạy lệnh trên Live; người vận hành thực hiện quy trình bên dưới.

Mọi khối có set -e nằm trong cặp ngoặc tròn. Dán cả hai dấu ngoặc để lệnh lỗi chỉ dừng shell con và giữ phiên SSH. Chạy Composer/Artisan bằng owner đã xác minh qua stat và cấu hình PHP-FPM; không chạy bằng root.

Nếu prompt hiện là root, kiểm tra owner ứng dụng rồi mở một shell riêng dưới tài khoản đó trước bước 1:

    site_user=$(stat -c %U /home/lps_chonmaylanhcom/public_html)
    if test "$site_user" = root; then echo 'Cần sửa owner ứng dụng trước khi deploy'; else runuser -l "$site_user"; fi

Khi hoàn tất, gõ exit để quay lại shell root. Chạy supervisorctl status/restart ở shell có quyền Supervisor sau khi ghi lại tên chương trình thật.

### 1. Kiểm tra tag và worktree

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      cd "$app_root"
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      pwd
      stat -c '%U:%G %n' . .env storage bootstrap/cache
      git status --short
      git rev-parse HEAD
      git describe --tags --always
      cat VERSION
      git fetch --prune --tags origin
      release_sha=$(git rev-parse --verify 'refs/tags/v1.33.19^{commit}')
      test "v$(git show 'v1.33.19:VERSION' | tr -d '\r\n')" = v1.33.19
      git merge-base --is-ancestor HEAD "$release_sha"
      printf 'RELEASE_SHA=%s\n' "$release_sha"
    )

Ảnh Live trước đây cho thấy public/build và deploy.sh có thay đổi. Nếu git status còn M, D hoặc ??, lưu diff, bản sao từng file và SHA-256 vào thư mục private ngoài public_html, xác định nguồn thay đổi rồi mới làm sạch worktree theo quyết định của owner. Không dùng git reset --hard hoặc git clean. deploy.sh sẽ từ chối worktree bẩn.

Nếu trạng thái đúng như ảnh cũ, gồm D ở asset CSS cũ, M ở public/build/manifest.json và ?? ở deploy.sh cùng asset CSS mới, dùng khối sau để lưu bản sao byte-for-byte ra private. Kiểm tra git status --short lần nữa và chỉ chạy khi cả bốn đường dẫn tương ứng; nếu khác, dừng để phân loại riêng.

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.19
      cd "$app_root"
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      git status --short > "$ops_dir/live-status-before.txt"
      git diff -- public/build/manifest.json public/build/assets > "$ops_dir/live-build.diff"
      test -f public/build/manifest.json
      cp -- public/build/manifest.json "$ops_dir/live-manifest.json"
      if test -f deploy.sh && ! git ls-files --error-unmatch deploy.sh >/dev/null 2>&1; then
        cp -- deploy.sh "$ops_dir/live-local-deploy.sh"
      fi
      sha256sum "$ops_dir"/live-* > "$ops_dir/live-local-sha256.txt"
      cat "$ops_dir/live-status-before.txt"
    )

Tên asset trong ảnh có thể khác ký tự hoa/thường; lấy chính xác tên từ git status --short của server rồi chép cả asset ?? vào ops_dir, tính SHA-256. Sau khi owner xác nhận bản sao và diff đã lưu, chuyển từng file ?? ra private bằng mv, rồi dùng git restore -- với đúng manifest và asset tracked đã liệt kê trong trạng thái D/M. Chạy lại git status --short; chỉ tiếp tục khi rỗng. Các lệnh này tác động đúng những file đã xác định, không chạm DB, storage hoặc Catalog.

Ví dụ nếu git status xác nhận đúng bốn file như ảnh, chạy khối sau sau khi đã sao lưu. Thay hai tên CSS bằng chuỗi chính xác được in trên server. Các lệnh kiểm tra trạng thái sẽ từ chối file có vai trò khác; thao tác mv giữ bản gốc của file ?? trong ops_dir.

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.19
      tracked_css=public/build/assets/app-0f46o04p.css
      new_css=public/build/assets/app-i4NFgcwr.css
      cd "$app_root"
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      test -s "$ops_dir/live-status-before.txt"
      git status --short | cmp -- "$ops_dir/live-status-before.txt" -
      test "$(git status --short | wc -l)" -eq 4
      test "$(git diff --name-only --diff-filter=D -- "$tracked_css")" = "$tracked_css"
      test "$(git diff --name-only -- public/build/manifest.json)" = public/build/manifest.json
      test "$(git ls-files --others --exclude-standard -- "$new_css")" = "$new_css"
      test "$(git ls-files --others --exclude-standard -- deploy.sh)" = deploy.sh
      test -f "$new_css"
      test ! -e "$ops_dir/live-local-app.css"
      test ! -e "$ops_dir/live-local-app.moved.css"
      test ! -e "$ops_dir/live-local-deploy.moved.sh"
      test -f "$ops_dir/live-local-deploy.sh"
      cmp -- deploy.sh "$ops_dir/live-local-deploy.sh"
      cp -- "$new_css" "$ops_dir/live-local-app.css"
      sha256sum "$ops_dir/live-local-app.css" "$ops_dir/live-local-deploy.sh" "$ops_dir/live-manifest.json" > "$ops_dir/live-files-sha256.txt"
      mv -- "$new_css" "$ops_dir/live-local-app.moved.css"
      mv -- deploy.sh "$ops_dir/live-local-deploy.moved.sh"
      git restore -- public/build/manifest.json "$tracked_css"
      git status --short
      test -z "$(git status --porcelain)"
    )

### 2. Dừng worker và backup

Kiểm tra supervisorctl status, ghi tên thật và trạng thái của từng worker. Ngừng yêu cầu Import/Export mới, chờ job đang chạy kết thúc rồi dừng đúng worker của site. Dùng file MySQL options private quyền 600; thay MYSQL_OPTIONS và LIVE_DATABASE bằng giá trị thực tế. Kho backup nằm ngoài public_html.

    (
      set -euo pipefail
      umask 077
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.19
      mysql_options=/private/MYSQL_OPTIONS
      live_database=LIVE_DATABASE
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      mkdir -p "$ops_dir"
      chmod 700 "$ops_dir"
      cd "$app_root"
      test -z "$(git status --porcelain)"
      git rev-parse HEAD > "$ops_dir/previous-sha.txt"
      git show 'v1.33.19:deploy.sh' > "$ops_dir/deploy.sh"
      bash -n "$ops_dir/deploy.sh"
      php artisan down --retry=60
      mysqldump --defaults-extra-file="$mysql_options" --single-transaction --quick --routines --triggers --set-gtid-purged=OFF "$live_database" | gzip > "$ops_dir/database.sql.gz"
      tar -czf "$ops_dir/storage.tar.gz" storage
      cp -- .env "$ops_dir/env.backup"
      if test -d 'data dieu hoa'; then tar -czf "$ops_dir/catalog-source-files.tar.gz" 'data dieu hoa'; fi
      gzip -t "$ops_dir/database.sql.gz"
      tar -tzf "$ops_dir/storage.tar.gz" >/dev/null
      sha256sum "$ops_dir/database.sql.gz" "$ops_dir/storage.tar.gz" "$ops_dir/env.backup" > "$ops_dir/backup-sha256.txt"
    )

Restore DB và storage vào môi trường riêng; so sánh Product, Catalog, SiteSetting và file nguồn trước khi đi tiếp. Điền kết quả thực tế vào verified-release.json theo mẫu ở mục “Chuẩn bị bản phát hành và bản sao lưu” bên dưới. source_sha là previous-sha.txt; release_sha là SHA tag; local_validation/staging chỉ ghi PASS sau khi kiểm chứng đúng release này. Repository chưa có GitHub Actions, nên không ghi CI PASS thay cho kết quả chạy thật.

### 3. Chạy preflight rồi áp dụng

Khối đầu chỉ kiểm tra. Khi PREFLIGHT=PASS, chạy khối thứ hai. Cả hai dùng --already-in-maintenance vì bước 2 đã bật maintenance.

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.19
      release_sha=$(git -C "$app_root" rev-parse --verify 'refs/tags/v1.33.19^{commit}')
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.19 --sha "$release_sha" \
        --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
        --proof "$ops_dir/verified-release.json" --already-in-maintenance --check
    )

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      ops_dir=/home/lps_chonmaylanhcom/release-ops/v1.33.19
      release_sha=$(git -C "$app_root" rev-parse --verify 'refs/tags/v1.33.19^{commit}')
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U "$app_root")"
      bash "$ops_dir/deploy.sh" --app-dir "$app_root" --tag v1.33.19 --sha "$release_sha" \
        --db-backup "$ops_dir/database.sql.gz" --storage-backup "$ops_dir/storage.tar.gz" \
        --proof "$ops_dir/verified-release.json" --already-in-maintenance --apply
    )

Script giữ maintenance sau khi checkout đúng SHA, cài Composer, kiểm tra platform, chạy migration và đối chiếu fingerprint. Bản sửa Import/Export này không thêm migration. Đọc REPORT được in ra; business-before.json và business-after.json phải khớp. Nếu script FAIL, giữ worker dừng và xử lý theo phần rollback bên dưới.

### 4. Kiểm tra Catalog đích và mở site

Trước khi nhập gói Product Transfer từ Local, kiểm tra read-only rằng Live có nguồn Catalog đáng tin với hai SHA-256: 2da64ed406baf189cef7ef6f33a3e4595b8b9ab805846bcaf24666c141de5e25 và d92a5d41fef7df3f22dce75181e7d97e36b7da630d6cd4bebdaf860394bed2d1. Brand/Category slug và normalized model/SKU cũng phải khớp. Transfer sẽ chặn 22 Product linked nếu nguồn đích thiếu hoặc xung đột. ID nguồn 203/204 trong báo cáo chỉ thuộc Local. Không chạy catalog:verify-source-identity --apply trên Live; lệnh apply chỉ hỗ trợ Local loopback MySQL.

Lệnh sau chỉ đọc CatalogSource trên Live và in số nguồn cùng Brand/Category slug. Mỗi hash phải phân giải đúng một nguồn với phạm vi phù hợp; khi kết quả là 0 hoặc lớn hơn 1, dừng nhập gói linked. Không dùng ID in ra làm khóa Transfer.

    (
      set -euo pipefail
      cd /home/lps_chonmaylanhcom/public_html
      php <<'PHP'
    <?php
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $hashes = [
      '2da64ed406baf189cef7ef6f33a3e4595b8b9ab805846bcaf24666c141de5e25',
      'd92a5d41fef7df3f22dce75181e7d97e36b7da630d6cd4bebdaf860394bed2d1',
    ];
    foreach ($hashes as $hash) {
      $sources = App\Models\CatalogSource::query()
        ->where('source_sha256', $hash)
        ->with(['brand:id,slug', 'category:id,slug'])
        ->withCount('models')->get();
      echo json_encode([
        'sha256_prefix' => substr($hash, 0, 12),
        'matches' => $sources->count(),
        'sources' => $sources->map(fn ($source) => [
          'id' => $source->id,
          'brand_slug' => $source->brand?->slug,
          'category_slug' => $source->category?->slug,
          'models' => $source->models_count,
        ])->all(),
      ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }
    PHP
    )

    (
      set -euo pipefail
      cd /home/lps_chonmaylanhcom/public_html
      test "$(id -un)" != root
      test "$(id -un)" = "$(stat -c %U .)"
      git rev-parse HEAD
      test "$(cat VERSION)" = 1.33.19
      php artisan migrate:status --no-ansi
      php artisan products:governance-health --json
      php artisan ai:queue-health --json
      test -f public/build/manifest.json
    )

Ở shell có quyền Supervisor, chạy supervisorctl status rồi khởi động lại đúng worker đã dừng qua process manager hiện có; đối chiếu SHA/heartbeat và queue default/ai_governed. Khi các kiểm tra đạt, owner chạy php artisan up. Kiểm tra /up, /admin/products, một Product detail và log mới. Trên staging, chọn Product, Export Product Transfer rồi preview/import sang DB riêng; đối chiếu technical_capacity_btu, marketing_capacity_btu và specs_json sau lưu. Không nhập thử Product thật trên Live để kiểm tra deploy.

Các mục ghi v1.33.18 bên dưới là hướng dẫn của bản phát hành cũ. Với v1.33.19, dùng bốn bước phía trên và mẫu proof/rollback tương ứng bên dưới.

## Giữ phiên SSH khi chạy lệnh

Chạy `bash deploy.sh ...` để script dùng một shell con. Tránh `source deploy.sh`, `. deploy.sh` hoặc `exec bash deploy.sh`. Các cách này có thể thực thi `exit` trong shell đăng nhập hoặc thay thế shell SSH.

Các khối nhiều lệnh có `set -e` dưới đây được đặt trong cặp `(` và `)`. Sao chép cả khối, gồm hai dấu ngoặc. Khi lệnh kiểm tra thất bại, shell con dừng và hiển thị lỗi, phiên SSH vẫn còn. Biến và thư mục hiện hành của shell con chỉ có hiệu lực trong khối đó. Từng khối sau khai báo lại các biến cần dùng.

Nếu trước đây đã dán `set -euo pipefail` trực tiếp vào shell SSH, mở phiên SSH mới hoặc chạy `set +e; set +u; set +o pipefail` trong shell đó. Script triển khai vẫn tự bật kiểm tra lỗi trong tiến trình riêng.

Khi bị ngắt, giữ lại dòng lỗi cuối và trạng thái `DEPLOYMENT_STATUS`. Nếu đang maintenance, kiểm tra report trước khi tiếp tục. Mất phiên SSH không xác nhận rằng deployment đã hoàn tất.

## Nâng cấp Import/Export: quy trình live có kiểm chứng

Tag nâng cấp hiện tại là `v1.33.18`, bao gồm các sửa Import/Export của `v1.33.17`. Đối chiếu commit của tag với SHA trong thông báo phát hành. Trên website đang có dữ liệu, dùng quy trình nâng cấp dưới đây. `deploy.sh` mặc định chạy `--check`. Dùng `--apply` sau khi hoàn thành bước kiểm tra và phục hồi thử bản sao lưu.

### Lấy đúng bản nâng cấp

Chạy bằng tài khoản owner trên server. Thay hai đường dẫn bên dưới bằng thư mục ứng dụng và kho vận hành private thực tế, kho private nằm ngoài cây ứng dụng. Lưu SHA code cũ và script trước khi bật maintenance.

```bash
(
set -euo pipefail
umask 077
app_root=/absolute/application
ops_dir=/private/release-1.33.18
release_tag=v1.33.18
cd "$app_root"
test -z "$(git status --porcelain)"
git fetch --prune --tags origin
release_sha=$(git rev-parse --verify "refs/tags/${release_tag}^{commit}")
git merge-base --is-ancestor HEAD "$release_sha"
printf 'Release SHA: %s\n' "$release_sha"
# Đối chiếu SHA này với thông báo phát hành trước khi tiếp tục.
mkdir -p "$ops_dir"
chmod 700 "$ops_dir"
git rev-parse HEAD > "$ops_dir/previous-sha.txt"
git show "${release_tag}:deploy.sh" > "$ops_dir/deploy.sh"
bash -n "$ops_dir/deploy.sh"
)
```

Hoàn thành các bước dừng worker, backup và phục hồi thử bên dưới. Khi maintenance đã được bật cho chính đợt nâng cấp này, dùng `--already-in-maintenance` ở cả hai lần chạy. Nếu maintenance thuộc một lần triển khai đang lỗi, kiểm tra report và xử lý lần đó trước.

### Chuẩn bị bản phát hành và bản sao lưu

1. Trên local/staging: kiểm tra test PHP, browser, queue thật trên DB riêng; chạy thử nâng cấp migration từ bản DB sao lưu; ghi SHA, kết quả và thời điểm. Import/Restore thử nghiệm chỉ chạy trên DB riêng. Không chạy PHPUnit, browser fixture, `app:install`, `db:seed`, `migrate:fresh`, `migrate:refresh`, `migrate:rollback` hoặc restore thử trên production.
2. Trên live, dùng tài khoản owner đã xác minh. Ghi `git status --short`, `git branch --show-current`, `git rev-parse HEAD`, `git describe --tags --always`, `cat VERSION`, `php artisan migrate:status`. Nếu worktree bẩn hoặc lịch sử phân kỳ, dừng để bảo toàn thay đổi. Fetch tag đã duyệt bằng `git fetch --prune --tags origin`; đối chiếu SHA đầy đủ của tag local và remote. Không `git reset --hard`, `git clean`, `git pull` có merge tự động.
3. Ghi tên thật của các chương trình worker, queue, desired state và heartbeat bằng công cụ quản lý hiện có. Ngừng nhận yêu cầu Import/Export mới; chờ job đang chạy kết thúc; dừng đúng chương trình worker đã xác minh. `php artisan down --retry=60` chặn request web thông thường nhưng không dừng worker. Không tắt giữa một transaction đang chạy và không đổi desired state AI chỉ để triển khai.
4. Khi cửa sổ ghi dữ liệu đã dừng: backup toàn bộ DB bằng tài khoản có quyền backup; backup `.env`, storage private/public và nguồn catalog/evidence ngoài storage nếu đang cấu hình. Giữ `APP_KEY`. Lưu ngoài document root/repository với quyền `0700` cho thư mục, `0600` cho file. Dùng file cấu hình client MySQL private; không đặt mật khẩu trong command line, report hoặc Git. Với MySQL dùng `mysqldump --defaults-extra-file=/private/mysql.cnf --single-transaction --quick --routines --triggers <database> | gzip > /private/database.sql.gz`; xác nhận mọi bảng nghiệp vụ dùng engine hỗ trợ snapshot. Với media lưu ở R2, cần snapshot/version của bucket tương ứng, không chỉ backup disk local.
5. Kiểm tra `gzip -t`/`tar -tzf` và SHA-256. Restore DB cùng storage sang môi trường riêng, so sánh counts/hash, kiểm tra nội dung nguồn và chạy thử migration tới release SHA. Bản backup có kích thước khác 0 chưa đủ để coi là đã kiểm chứng. Không chạy `scripts/verify_local_backup.php` trên live: công cụ này chỉ dành cho local và tạo DB tạm. Giữ biên bản xác nhận bên cạnh các backup.

Tạo JSON bằng chứng `/private/verified-release.json` sau các kiểm tra trên, điền giá trị thực tế. Không điền `PASS` khi chưa chạy. Hai hash phải trùng đúng file đưa cho script; `source_sha` là SHA code đang cài trên live, `release_sha` là SHA tag mới. Bằng chứng này ghi nhận xác nhận vận hành, không tự thay thế việc thử restore.

```json
{
  "verified_at": "<ISO-8601>",
  "verified_by": "<operator>",
  "source_sha": "<full installed SHA>",
  "release_sha": "<full reviewed release SHA>",
  "database_sha256": "<SHA-256 of database.sql.gz>",
  "storage_sha256": "<SHA-256 of storage.tar.gz>",
  "database_restore": "PASS",
  "storage_restore": "PASS",
  "migration_upgrade": "PASS",
  "local_validation": "PASS",
  "staging": "PASS",
  "workers_drained": true,
  "workers_stopped": true
}
```

### Áp dụng code và kiểm tra trước khi mở live

Thay các đường dẫn và tag/SHA bằng giá trị đã duyệt. Không dùng đường dẫn hosting hay tên Supervisor trong tài liệu cũ nếu chưa xác minh tại máy đích. Chạy bản `deploy.sh` đã review từ vị trí ngoài thư mục code để giữ script trong lúc checkout.

```bash
(
set -euo pipefail
app_root=/absolute/application
ops_dir=/private/release-1.33.18
release_sha=$(git -C "$app_root" rev-parse --verify 'refs/tags/v1.33.18^{commit}')
bash "$ops_dir/deploy.sh" \
  --app-dir "$app_root" \
  --tag v1.33.18 --sha "$release_sha" \
  --db-backup /private/database.sql.gz \
  --storage-backup /private/storage.tar.gz \
  --proof /private/verified-release.json --already-in-maintenance --check
# Sau khi preflight PASS, chạy lại cùng tham số với --apply thay cho --check.
)
```

`--apply` bật maintenance, ghi fingerprint read-only của các bảng nghiệp vụ, checkout đúng SHA, cài Composer theo lock, kiểm tra platform, chạy `php artisan migrate --force`, dựng lại cache và đối chiếu fingerprint. Script lưu báo cáo riêng bên cạnh proof, giữ maintenance bật ở trạng thái `CODE_READY_FOR_OPERATOR_CHECK`. Nếu dữ liệu khác hoặc lệnh lỗi, giữ worker dừng và điều tra; script không tự rollback DB và không tự chạy `artisan up` trong trap. Không đặt script này dưới public/ để gọi bằng HTTP.

Operator kiểm tra `migrations-after.txt`, `business-before.json`/`business-after.json`, Product Governance health và queue health trong thư mục report. Dữ liệu nghiệp vụ phải trùng trước/sau. Kiểm tra `public/build/manifest.json`, cấu hình PHP-FPM/opcache theo process manager hiện có và quyền đọc/ghi runtime. Kiểm tra Admin bằng bypass maintenance riêng của operator nếu cần; không ghi dữ liệu thử vào live. Đường tải file export phải yêu cầu login, đúng quyền/owner và còn hạn. `storage:link` chỉ phục vụ public media khi liên kết thiếu; không public hóa `storage/app/private`.

Khởi động lại đúng worker đã dừng, dùng cùng SHA, PHP, DB, cache lock và storage với web. Queue `default` cần xử lý `ExecuteDataImport` (timeout 900 giây); `retry_after` phải lớn hơn timeout. AI dùng `ai_governed`, giữ desired state ban đầu và không chạy hai supervisor tranh cùng worker. Kiểm tra heartbeat/SHA, không tự dispatch import sản phẩm để thử live. Chỉ chạy `php artisan up` khi kiểm tra đạt; sau đó kiểm tra `/up`, trang sản phẩm, Admin, log mới và scheduler. Production chỉ được ghi nhận `VERIFIED` sau khi lưu bằng chứng này.

### Rollback code và phục hồi dữ liệu

Nếu bước upgrade lỗi, giữ maintenance và worker dừng. Đọc `previous-sha.txt`; kiểm tra tương thích schema với code cũ rồi checkout đúng SHA cũ, cài Composer theo lock và dựng lại cache. Các migration bổ sung `data_import_receipts`/`data_export_jobs.format_context_json` được giữ nguyên; không drop bảng/cột để rollback code. Kiểm tra lại fingerprint, runtime và worker trước khi mở site. Script không tự khởi động worker và không giả định desired state.

Nếu dữ liệu đã đổi, phục hồi trước trên DB riêng từ backup đã kiểm chứng để tìm nguyên nhân. Production restore là quyết định riêng sau khi đối chiếu các ghi nhận phát sinh từ thời điểm backup; ghi kế hoạch giữ các thay đổi mới và cửa sổ bảo trì. Không restore full DB vào live chỉ để sửa một job lỗi. Không xóa job 40 hay sửa status/history để làm UI xanh.

### Workbook Restore v1 và điều tra job import

Restore v2 cố ý từ chối workbook v1 thiếu bằng chứng danh tính FK và snapshot đầy đủ. Không chỉnh `_SYSTEM_EXPORT`, ID hoặc tự tính lại checksum để biến file v1 thành v2. Nếu DB nguồn còn nguyên, backup DB nguồn, nâng code trên bản sao riêng có cùng dữ liệu/ID rồi tạo **System Backup v2 mới**. Nếu chỉ còn workbook v1, cần DB/backup nguồn đáng tin để xác minh và tái tạo export; khi thiếu nguồn, giữ file làm evidence và dừng restore. Chuyển môi trường dùng Product Transfer theo stable key, còn chỉnh dữ liệu dùng file nghiệp vụ; hai luồng này không được dùng làm đường vòng cho Restore v1.

Ví dụ thu bằng chứng một job chỉ đọc trên live bằng Tinker (output để ngoài public/repository, quyền private). Không gọi `uploadAndPreview`, `confirmImport`, retry hay update job. Chỉ xuất metadata/counts/lỗi, không xuất toàn bộ row khách hàng:

```php
// php artisan tinker. Gán $jobId bằng ID cần kiểm tra trong lịch sử import.
$job = App\Models\DataImportJob::query()->find($jobId);
$job?->only(['id','module','file_name','file_path','file_type','mode','matching_key','status','total_rows','success_rows','failed_rows','created_rows','updated_rows','skipped_rows','created_by','started_at','finished_at']);
$job?->error_report_json;
$job?->format_context_json;
$job ? Illuminate\Support\Facades\DB::table('data_import_receipts')->where('data_import_job_id', $jobId)->count() : null;
$path = $job ? Illuminate\Support\Facades\Storage::disk('local')->path($job->file_path) : null;
$path && is_file($path) ? ['bytes'=>filesize($path), 'sha256'=>hash_file('sha256', $path)] : ['file_exists'=>false];
// XLSX: chỉ liệt kê sheet/metadata, không evaluate formula hoặc import.
$reader = $path && $job->file_type === 'xlsx' ? new PhpOffice\PhpSpreadsheet\Reader\Xlsx() : null;
$reader?->listWorksheetNames($path);
```

Kèm SHA/version code thực tế, migration status, queue state và đoạn log tương ứng thời điểm job. Sao lưu byte-for-byte file gốc vào kho evidence private, ghi hash của cả hai bản và đối chiếu `_SYSTEM_EXPORT`/`_PRODUCT_TRANSFER`, số dòng, loại contract, lỗi provenance và trạng thái UI. Checksum không xác thực nguồn xuất nên vẫn cần người xác nhận nguồn. Nếu không còn file gốc, ghi rõ `FILE_MISSING`; không tái dựng bằng cách đoán Product/category ID. Đối chiếu kết quả với bằng chứng gốc đã lưu riêng.

## Nâng cấp Import / Export

1. Xác nhận SHA của bản nâng cấp. Sao lưu DB và storage private, gồm gói import/export và dữ liệu catalog. Kiểm tra phục hồi bản sao lưu trên DB riêng. Cho các job `default` đang chạy kết thúc trước khi đổi code.
2. Chạy `php artisan migrate --force`. Migration mới chỉ thêm `format_context_json` vào `data_export_jobs`. Giữ bảng `data_import_receipts` từ v1.33.16. Không chạy cài mới, seed, truncate hoặc recreate trên DB hiện có.
3. Xóa rồi tạo lại cache theo cấu hình runtime thực tế bằng `php artisan optimize:clear`, `php artisan config:cache`, `php artisan route:cache` và `php artisan view:cache`. Xác nhận Livewire JS tải được ở Admin. Các file Import/Export dùng disk private.
4. Restart worker `default` qua trình quản lý dịch vụ hiện có. Web và worker cần dùng chung DB, storage private và cache store hỗ trợ lock. Giữ timeout job import 900 giây và queue retry lớn hơn timeout. Kiểm tra trang kết quả cập nhật từ `queued` đến trạng thái cuối.
5. Trên staging, kiểm tra file edit selected/filtered, Transfer với FK khác ID và Restore v2 trên DB riêng. Với các preview tạo trước nâng cấp, tải lại file để tạo preview theo hợp đồng mới. Downgrade code giữ nguyên cột audit đã thêm. File v2 cần bản ứng dụng hỗ trợ v2 để restore.

## Nâng cấp 1.33.16 — dữ liệu và runtime

Bản cập nhật này được phát hành mã lên GitHub. Production chưa được triển khai hoặc xác minh PDG trong lượt này. Không coi menu hiện được trên local là bằng chứng live đã hoạt động.

### Trước khi triển khai

- Xác nhận release SHA/tag, đường dẫn ứng dụng và PHP CLI/FPM thực tế; không dùng đường dẫn hoặc tên Supervisor suy đoán.
- Backup DB, media uploads và các evidence/catalogue nguồn được cấu hình; thử restore trên DB riêng trước khi migrate. Không commit SQL backup, `.env`, APP_KEY hay private reports.
- Ghi counts và checksum dữ liệu nghiệp vụ/settings/media. Không chạy `migrate:fresh`, rollback hàng loạt, `db:seed` hoặc `app:install` trên site có dữ liệu.
- Ghi desired/actual state, heartbeat và version của AI worker; giữ nguyên trạng thái ban đầu. Nếu đang enabled, ngừng nhận việc mới bằng cơ chế hiện có và chờ việc đang chạy kết thúc.

### Các bước trên release/staging đã được operator kiểm tra

```bash
cd "$APP_ROOT"
composer install --no-dev --prefer-dist --no-interaction
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan products:governance-health --json
php artisan ai:queue-health --json
```

Migration mới chỉ bổ sung `data_import_receipts`, có FK tới job import. Code import mới cần bảng này trước khi mở lại chức năng nhập. Bảng dữ liệu sản phẩm, brands, dealers, reviews và settings không bị xóa hoặc seed lại.

Import trên 500 dòng được đưa vào queue `default`; cần worker nghiệp vụ cho queue này. AI tiếp tục dùng `ai_governed`. Không để hai worker cùng tranh queue AI. Kiểm tra `retry_after` lớn hơn timeout 900 giây của job import/AI. Restart đúng chương trình do process manager quản lý sau khi thay mã; không thay desired state tự động. `queue:restart` không thay thế restart supervisor cha/con của managed AI worker.

### PDG production: bộ kiểm tra chỉ đọc

Operator thu thập version/SHA, migration status, quyền của tài khoản cần sử dụng và kết quả:

```bash
php artisan migrate:status
php artisan route:list --path=product-data-governance
php artisan products:governance-health --json
php artisan ai:queue-health --json
```

`EVIDENCE_MISSING` hoặc `EVIDENCE_MISMATCH` yêu cầu đối chiếu catalogue nguồn, coverage report và checksum đã duyệt. Coverage nằm ở đường dẫn cấu hình `catalog_evidence.coverage_path`; không được chép một report của DB khác sang rồi tự coi là hợp lệ. Không tự cấp quyền, tạo approval, bỏ guard hoặc bật worker để làm health xanh. Kết quả trên live vẫn `NOT_VERIFIED` đến khi có bằng chứng từ operator.

### Kiểm tra và rollback

- Staging: login Admin; review pending → approve; file nghiệp vụ upload → preview → confirm; Transfer/Restore; settings kéo thả/toggle; AI preview → duyệt/apply có kiểm tra; Compare; sản phẩm và đại lý trên mobile.
- Đối chiếu business counts/checksum và các media cũ sau migrate. Không chạy test dùng RefreshDatabase trên DB production.
- Xác nhận worker mới cùng version, DB, queue và working directory với web; heartbeat mới; self-test không gọi provider; sau đó mới khôi phục desired state ban đầu.
- Nếu phải quay lại bản code trước, giữ bảng receipt bổ sung; không tự drop bảng hoặc rollback migration trên production. Khôi phục DB từ backup chỉ sau khi đối chiếu dữ liệu phát sinh kể từ backup.
- Settings section order cũ được đọc tương thích; chỉ chuẩn hóa khi Admin lưu. Link/menu sửa riêng tại local từ lượt audit trước không tự được đưa sang DB production: operator phải rà đúng bản ghi rồi sao lưu trước khi sửa.


## Cài lần đầu

Dùng tài khoản sở hữu website. Xác nhận đường dẫn hosting và PHP CLI 8.3 trở lên trong nhánh 8.x, cùng phiên bản và extension với PHP-FPM. Nginx phục vụ thư mục `/home/lps_chonmaylanhcom/public_html/public`. Chỉ clone khi `public_html` trống hoặc chưa tồn tại.

```bash
(
set -e
cd /home/lps_chonmaylanhcom
git clone https://github.com/xemthach/dieuhoatudung.git public_html
cd public_html
git fetch --tags origin
git checkout --detach v1.33.18
git rev-parse HEAD
cat VERSION
test "$(cat VERSION)" = 1.33.18
test -f public/build/manifest.json
)
```

Đối chiếu HEAD với commit của tag trên GitHub. Với repo riêng tư, cấp SSH deploy key chỉ đọc cho hosting và dùng URL `git@github.com:xemthach/dieuhoatudung.git`. Git đã chứa bộ build Vite, Live không cần chạy npm.

Khối clone ở trên chạy trong shell con. Trước các bước cài đặt tiếp theo, vào thư mục ứng dụng trong terminal hiện tại và kiểm tra đường dẫn in ra.

```bash
cd /home/lps_chonmaylanhcom/public_html && pwd
```

```bash
test -f .env || (umask 077 && cp .env.example .env)
```

Điền vào `.env` bằng trình soạn thảo trên server. Thay các giá trị trong ngoặc nhọn bằng thông tin của hosting.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://chonmaylanh.com
DB_CONNECTION=mysql
DB_HOST=<host MySQL/MariaDB>
DB_PORT=3306
DB_DATABASE=<database>
DB_USERNAME=<user>
DB_PASSWORD=<mật khẩu>
CACHE_STORE=file
SESSION_DRIVER=file
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
```

Trên database mới, đặt `ADMIN_EMAIL`, `ADMIN_NAME` và `ADMIN_PASSWORD` riêng trước khi tạo quản trị viên. Cấu hình `MAIL_*` khi gửi SMTP, `AI_PROVIDER` và `GEMINI_API_KEY` khi dùng Gemini, `CLOUDFLARE_R2_*` khi dùng R2. Giữ bí mật trong môi trường của hosting.

Chạy Composer và các lệnh Artisan tạo cache bằng tài khoản site `lps_chonmaylanhcom`. Nếu trước đó đã cài bằng `root`, kiểm tra quyền theo mục xử lý HTTP 500 bên dưới. Cài dependency từ lock bằng Composer 2 và kiểm tra extension trên máy đích.

```bash
chmod -R ug+rwX storage bootstrap/cache
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
```

Chỉ khi cài mới và APP_KEY đang trống, chạy `php artisan key:generate --force`. Giữ nguyên khóa khi nâng cấp. Trên **database mới**, chạy lệnh khởi tạo của project bên dưới. Lệnh thực hiện migration, tạo quyền, quản trị viên, cấu hình, mẫu mail và liên kết public storage. Dữ liệu demo chỉ được thêm khi truyền tùy chọn riêng.

```bash
php artisan app:install --force
test -L public/storage && readlink -f public/storage
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan about --no-ansi
php artisan migrate:status
```

Đối chiếu liên kết với `storage/app/public`. Nếu thiếu, chạy `php artisan storage:link`. Mở `https://chonmaylanh.com/san-pham`, kiểm tra CSS/JS tải thành công và đăng nhập `/admin`.

## Dữ liệu riêng cho đối chiếu catalogue

Chức năng duyệt taxonomy và công suất cần hồ sơ PDF của đúng bộ sản phẩm. Trên máy vận hành có Python, PyMuPDF và PHP CLI kết nối đúng database, đặt năm PDF đã duyệt trong cây `data dieu hoa/DAIKIN AIR` và `data dieu hoa/GREE AIR`. Đặt hai tệp xét duyệt `daikin_room_air_pages_23_24_reviewed.json` và `product_identity_conflicts_reviewed.json` trong `storage/app/private/catalog-evidence/`. Operator phải đối chiếu model và ID với database đích vì sổ xung đột tham chiếu ID sản phẩm.

Chạy `python scripts/build_catalog_source_coverage.py` từ project root. Công cụ đọc danh mục qua Artisan và tạo `storage/app/private/reports/marketing_capacity_pdf_source_coverage.json`. Giữ báo cáo cùng hồ sơ nguồn trong khu vực riêng; dịch vụ Gree đối chiếu SHA-256 của PDF trước khi chấp nhận nguồn. Khi thiếu hồ sơ, tạm dừng bước duyệt dữ liệu. Trang sản phẩm và form đăng nhập có thể kiểm tra độc lập.

## Scheduler và Supervisor

Xác minh binary bằng `command -v php`. Nếu là `/usr/bin/php`, thêm cron sau cho tài khoản website. Scheduler trong `routes/console.php` theo dõi queue, thu hồi job bị kẹt và chạy các tác vụ định kỳ.

```cron
* * * * * cd /home/lps_chonmaylanhcom/public_html && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

Trong hai chương trình Supervisor của site, đặt working directory là project root, user là owner của site, bật autostart và autorestart. Dùng lần lượt hai lệnh sau làm giá trị `command` (điều chỉnh đường dẫn PHP nếu cần).

```ini
; Worker chung
command=/usr/bin/php artisan queue:work database --queue=ai,default --sleep=3 --tries=3 --timeout=300 --memory=256 --max-time=3600
; Worker AI có kiểm soát, đặt trong chương trình Supervisor riêng
command=/usr/bin/php artisan ai:managed-worker --queue=ai_governed --sleep=3 --tries=3 --timeout=900
```

Giữ thời gian giữ chỗ của database queue dài hơn timeout worker (mặc định `DB_QUEUE_RETRY_AFTER=960`). Dùng `supervisorctl status` kiểm tra process và kiểm tra heartbeat trong Admin. Worker AI đọc trạng thái cho phép nhận job do quản trị viên đặt.

## Cập nhật site đang chạy

Phần này dành cho máy Live đang có dữ liệu. Dùng tài khoản owner của ứng dụng, không dùng `root` để chạy Composer hoặc Artisan. Mọi lệnh trong khối bên dưới chạy trong một shell con. Dấu nhắc `>` trong terminal chỉ có nghĩa shell đang chờ dấu `)` đóng khối. Không dán từng dòng có dấu `>` vào prompt.

Ảnh lỗi cho thấy hai vấn đề. Worktree Live đang bẩn với `public/build`, `deploy.sh` và asset chưa tracked. Sau đó `set -e` được bật trực tiếp trong shell SSH, lệnh `test -z "$(git status --porcelain)"` thất bại và đóng shell đăng nhập. Không chạy `source deploy.sh`, không dán `set -e` vào shell chính và không dùng `git reset --hard` hoặc `git clean` để làm sạch nhanh.

### Bước 1. Chọn tag và kiểm tra phiên bản

Bản hiện tại là `v1.33.18`. Thay giá trị này nếu có tag mới hơn đã được duyệt. Dùng `git show` để lấy SHA trước khi bật maintenance.

```bash
(
  set -euo pipefail
  app_root=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.18
  cd "$app_root"
  printf 'APP_ROOT=%s\n' "$PWD"
  git fetch --prune --tags origin
  release_sha=$(git rev-parse --verify "refs/tags/${release_tag}^{commit}")
  printf 'RELEASE_TAG=%s\nRELEASE_SHA=%s\n' "$release_tag" "$release_sha"
  test "$(git show "${release_tag}:VERSION" | tr -d '\r\n')" = "${release_tag#v}"
  git show --stat --oneline --decorate "$release_sha"
)
```

### Bước 2. Điều tra worktree đang bẩn

Lệnh dưới đây chỉ đọc. Nếu có dòng `M`, `D` hoặc `??`, lưu báo cáo trước khi làm gì tiếp theo. Các file build cũ không tự động chứng minh có thể xóa vì có thể là asset operator đang phục vụ.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  git status --short
  git diff -- public/build/manifest.json
  git ls-files --others --exclude-standard
  git rev-parse HEAD
  git describe --tags --always
  cat VERSION
)
```

Nếu worktree có thay đổi, dừng rollout và lưu các file đó vào thư mục private ngoài repository sau khi owner xác nhận. Ghi SHA và hash từng file. Không reset, clean, checkout đè hoặc xóa các file chưa xác định nguồn. `deploy.sh` sẽ từ chối worktree bẩn để tránh mất dữ liệu.

### Bước 3. Backup DB, storage và kiểm tra worker

Trước maintenance, ghi danh sách worker và chờ các job Import/Export đang chạy hoàn tất. Dùng tên process thật đã kiểm tra bằng `supervisorctl status`.

```bash
(
  set -euo pipefail
  app_root=/home/lps_chonmaylanhcom/public_html
  backup_root=/private/backups/$(date -u +%Y%m%dT%H%M%SZ)
  mkdir -p "$backup_root"
  chmod 700 "$backup_root"
  cd "$app_root"
  date -u
  php artisan queue:monitor default --max=100
  supervisorctl status
  sha256sum VERSION
  tar --exclude='./storage/app/private/import-export-audit' \
      --exclude='./storage/framework' \
      -czf "$backup_root/storage.tar.gz" storage
  sha256sum "$backup_root/storage.tar.gz" > "$backup_root/storage.tar.gz.sha256"
  mysqldump --defaults-extra-file=/private/mysql.cnf --single-transaction --quick \
      --routines --triggers --set-gtid-purged=OFF \
      <LIVE_DATABASE> | gzip > "$backup_root/database.sql.gz"
  sha256sum "$backup_root/database.sql.gz" > "$backup_root/database.sql.gz.sha256"
  gzip -t "$backup_root/database.sql.gz"
  tar -tzf "$backup_root/storage.tar.gz" >/dev/null
  printf 'BACKUP_ROOT=%s\n' "$backup_root"
)
```

Thay `<LIVE_DATABASE>` bằng tên DB thật. Không đặt mật khẩu trong command line. File `/private/mysql.cnf` cần quyền `600` và nằm ngoài document root. Restore hai file sang DB/storage riêng, đối chiếu counts và checksum rồi mới tiếp tục.

### Bước 4. Dừng nhận request và chạy deploy script

Sau khi backup đã kiểm tra, dừng đúng worker đã xác minh rồi bật maintenance. Nếu bạn đã chạy `php artisan down` trước đó, thêm `--already-in-maintenance`. Nếu chưa, để `deploy.sh` bật maintenance trong `--apply`.

```bash
(
  set -euo pipefail
  app_root=/home/lps_chonmaylanhcom/public_html
  release_tag=v1.33.18
  release_sha=$(git -C "$app_root" rev-parse --verify "refs/tags/${release_tag}^{commit}")
  backup_root=/private/backups/<UTC_TIMESTAMP>
  proof=/private/release/verified-release.json
  bash "$app_root/deploy.sh" \
    --app-dir "$app_root" \
    --tag "$release_tag" \
    --sha "$release_sha" \
    --db-backup "$backup_root/database.sql.gz" \
    --storage-backup "$backup_root/storage.tar.gz" \
    --proof "$proof" \
    --check
)
```

Khi `PREFLIGHT=PASS`, chạy lại đúng khối trên với `--apply`. Nếu đã bật maintenance trước đó, thêm `--already-in-maintenance` ở cả hai lần chạy. Script kiểm tra tag/SHA, hash backup, proof restore, migration status và worktree. Nó chạy migration, tạo cache, đối chiếu fingerprint dữ liệu và giữ maintenance khi lỗi.

```bash
(
  set -euo pipefail
  bash "$app_root/deploy.sh" \
    --app-dir "$app_root" \
    --tag "$release_tag" \
    --sha "$release_sha" \
    --db-backup "$backup_root/database.sql.gz" \
    --storage-backup "$backup_root/storage.tar.gz" \
    --proof "$proof" \
    --already-in-maintenance --apply
)
```

### Bước 5. Kiểm tra sau cập nhật

Giữ maintenance cho đến khi các lệnh này đạt. Khởi động lại đúng worker với SHA mới rồi kiểm tra heartbeat. Chỉ owner mới chạy `php artisan up`.

```bash
(
  set -euo pipefail
  cd /home/lps_chonmaylanhcom/public_html
  git rev-parse HEAD
  cat VERSION
  php artisan migrate:status --no-ansi
  php artisan products:governance-health --json
  php artisan ai:queue-health --json
  php artisan about --no-ansi
  test -f public/build/manifest.json
  test -s vendor/livewire/livewire/dist/livewire.min.js
  supervisorctl status
  curl -fsS https://<LIVE_DOMAIN>/up >/dev/null
  php artisan up
)
```

Sau `php artisan up`, kiểm tra `/up`, `/admin`, một trang Product, tải Livewire JS và log mới. Không chạy import thử bằng dữ liệu thật. Nếu phát hiện lỗi, giữ maintenance, dừng worker và dùng `previous-sha.txt` trong report để rollback code theo hướng dẫn. Không rollback migration hoặc restore toàn bộ DB chỉ để sửa trạng thái một job.

## Sửa lỗi Export checkbox và Catalog identity

Bản vá này chưa được gắn tag mới. Trước khi cập nhật Live, dùng tag/SHA được phát hành chính thức và quy trình backup/restore cùng deploy --check/--apply ở trên. Phần sửa Import/Export không thêm migration mới; migration R2 trong working tree là công việc riêng.

Sau khi cập nhật code, tải lại trang Product. Chọn checkbox thật, mở Data → Export và đối chiếu số sản phẩm trong phần Tóm tắt phạm vi. Selected xuất đúng tập đã chọn, Current page chỉ xuất trang hiện tại, Filtered yêu cầu xác nhận. Không dùng Normal Export làm file Transfer; chọn Product Transfer để giữ kỹ thuật và manifest.

Nếu export báo thiếu source_sha256, kiểm tra nguồn Catalog được nêu trong thông báo. Không điền hash ngẫu nhiên, không xóa catalog_source_id/catalog_model_id và không sửa manifest. Hash phải được tính từ file nguồn gốc còn nguyên và dữ liệu model/field phải khớp với file đó. Model trùng chỉ được quy về đại diện khi toàn bộ nội dung và provenance tương đương; bản ghi cũ không bị xóa.

Công cụ catalog:verify-source-identity mặc định tạo kế hoạch kiểm tra dưới storage/app/private. Chế độ apply chỉ chạy trên Local loopback MySQL, bắt buộc có Super Admin actor và proof backup/restore còn khớp dữ liệu. Không chạy apply trên Live. ID nguồn 203/204 trong báo cáo là ID Local, không phải ID dùng chung giữa môi trường.

Ví dụ tại Local, thay ID nguồn và đường dẫn bằng dữ liệu thực tế, tạo thư mục private trước:

    php scripts/audit_local_import_database.php --backup-only
    php artisan catalog:verify-source-identity --source=203 --source=204 --plan="storage/app/private/import-export-audit/EXISTING_BACKUP_DIRECTORY/catalog-plan.json"

Lệnh thứ hai chỉ đọc DB và ghi plan private; nếu file gốc thiếu, nội dung khác, model có xung đột hoặc coverage không đủ thì từ chối. Xem plan và giữ digest do lệnh in ra. Sau khi kiểm tra, chạy apply bằng đúng digest, proof từ lượt backup vừa xác minh và actor ID thực tế:

    php artisan catalog:verify-source-identity --apply --plan="storage/app/private/import-export-audit/EXISTING_BACKUP_DIRECTORY/catalog-plan.json" --digest=REVIEWED_PLAN_SHA256 --backup-proof="storage/app/private/import-export-audit/EXISTING_BACKUP_DIRECTORY/verification-proof.json" --actor=SUPER_ADMIN_ID

Apply chỉ bổ sung hash nguồn trống và ghi Import Governance audit. Nó kiểm tra lại file, snapshot và fingerprint trước khi ghi. Nó không tạo lại Catalog, không thay giá trị Product và không nâng trạng thái xác thực thông số. Giữ dump và plan ngoài Git.

Sau sửa, xuất một file Product Transfer mới và kiểm tra preview trên staging. Môi trường nhận phải có nguồn Catalog đáng tin với cùng SHA-256, phạm vi Brand/Category và danh tính model/SKU; không lấy ID Local gán sang Live. Giữ fail-closed nếu nguồn đích thiếu hoặc khác nội dung. Không chạy catalog:extract-specs --persist hàng loạt trên Live chỉ để tạo các nguồn còn thiếu.

## Bản vá R2 / Media / CDN

Trạng thái hiện tại: các thay đổi R2 bên dưới chưa được phát hành thành tag mới. Tag v1.33.18 không chứa bản vá này. Chỉ áp dụng sau khi có tag mới và mọi điều kiện phát hành đã đạt; hiện chưa sẵn sàng cập nhật Live.

### Trước khi mở cửa sổ nâng cấp

1. Đối chiếu tag và SHA đầy đủ trên GitHub. Xác nhận worktree Live sạch; nếu có thay đổi local, lưu hash và bản sao ngoài repository trước khi checkout. Không dùng reset hoặc clean để bỏ thay đổi.
2. Chờ các tác vụ Media & CDN đang chạy kết thúc. Dừng đúng worker queue default đã xác minh; ghi lại tên chương trình, SHA, queue, heartbeat và desired state trước khi dừng.
3. Backup database, storage local gồm public/private, .env và APP_KEY. Với media nằm trên R2, kiểm tra chính sách version/backup của bucket qua quy trình vận hành được duyệt. Lưu bản sao ngoài document root và kiểm tra checksum, rồi restore vào môi trường riêng để xác nhận trước khi migrate.
4. Không thay .env, APP_KEY, R2 credential, endpoint, bucket, CDN domain hoặc quyền bucket trong cùng đợt cập nhật code. Cặp credential trong Site Settings được mã hóa bằng APP_KEY hiện có.

### Nâng cấp phiên bản đã phát hành

Thay các placeholder bằng tag/SHA đã duyệt và dùng quy trình nâng cấp site đang chạy ở phần trên. Chạy deploy.sh --check trước; chỉ dùng --apply sau khi người vận hành xác nhận bản sao lưu đã restore thử thành công và migration tương thích.

    (
      set -euo pipefail
      app_root=/home/lps_chonmaylanhcom/public_html
      release_tag=<R2_RELEASE_TAG>
      release_sha=$(git -C "$app_root" rev-parse --verify "refs/tags/$release_tag^{commit}")
      bash "$app_root/deploy.sh" \
        --app-dir "$app_root" \
        --tag "$release_tag" \
        --sha "$release_sha" \
        --db-backup /private/backups/database.sql.gz \
        --storage-backup /private/backups/storage.tar.gz \
        --proof /private/release/verified-release.json \
        --check
    )

Migration 2026_11_30_000001_add_r2_sync_operation_diagnostics bổ sung thông tin chẩn đoán cho từng file và cho phép trạng thái completed_with_errors trong r2_sync_jobs. Sau deploy, xác nhận migration có trạng thái Ran bằng php artisan migrate:status. Không xóa hoặc tạo lại các bảng r2_sync_jobs, r2_sync_items, media_files, site_settings, products, brands hay product_categories. Nếu migration hoặc fingerprint sau deploy không đạt, giữ maintenance, giữ worker ở trạng thái dừng, lưu report và điều tra trên bản sao lưu.

Sau khi apply thành công, chỉ khởi động lại worker queue default đã ghi nhận trước đó thông qua process manager hiện có. Xác nhận worker chạy đúng SHA mới và dùng chung database, cache, filesystem với web. Timeout của job đồng bộ là 900 giây; retry_after phải lớn hơn giá trị này (mặc định trong repository là 960 giây). Khởi động worker lại để nạp cấu hình Site Settings mới vào bộ nhớ của tiến trình.

### Kiểm tra sau cập nhật

- Xác nhận version, SHA deploy, migration status, health route, Admin và các trang Product/media hiện có. Đối chiếu counts và fingerprint trước/sau trong report deploy.
- Tại Media & CDN, kiểm tra riêng trạng thái đã cấu hình, đang bật, quyền truy cập bucket S3 và cấu hình CDN. Nút kiểm tra kết nối chỉ chạy HeadBucket; kết quả này không chứng minh quyền đọc/ghi/xóa object hoặc CDN công khai hoạt động.
- Không dùng upload/delete lên Production làm phép kiểm tra phát hành. Chỉ kiểm tra ghi/đọc/xóa trên bucket thử nghiệm và prefix riêng đã được cấp phép. Kiểm tra CDN riêng bằng object thử nghiệm công khai đã được duyệt.
- Giữ tùy chọn “xóa file local sau khi upload” ở trạng thái tắt đến khi người vận hành xác nhận remote verification và yêu cầu lưu trữ. Sync từ chối ghi đè object có nội dung khác.
- Chạy dry-run thay URL mới sau khi đổi URL nguồn hoặc CDN. Chỉ Apply khi dry-run mới nhất thành công dùng cùng danh sách URL cũ và CDN base. Kiểm tra số URL thay và bỏ qua trước khi xác nhận.
- Nếu tất cả file upload lỗi, job phải ở trạng thái Thất bại. Đã xử lý 100% không đồng nghĩa thành công.

Không restore toàn bộ database Live hoặc xóa object R2 hiện có để phục hồi sync lỗi. Lưu report, mã lỗi đã làm sạch, object key và operation của từng file; chỉ retry sau khi đã xử lý nguyên nhân.

## HTTP 500 sau khi chạy Artisan bằng root

Trên `chonmaylanh.com`, cả `/up` và `/` từng trả HTTP 500 dù Artisan chạy được bằng `root`. Nginx đã trỏ đúng vào `/home/lps_chonmaylanhcom/public_html/public`. File `.env` có quyền `600 root:root`, còn `storage/logs` và `bootstrap/cache` là `775 root:root`. PHP-FPM báo `storage/logs/laravel.log ... Permission denied` trong error log của Nginx. Vì vậy, ngay cả khi chưa có Laravel log, vẫn có thể tìm được lỗi ở phía Nginx.

**Kiểm tra trên server** bằng tài khoản quản trị. Gọi thẳng origin để giữ đúng hostname HTTPS, sau đó đối chiếu thời điểm request với error log.

```bash
(
cd /home/lps_chonmaylanhcom/public_html || exit 1
date -u
curl --resolve chonmaylanh.com:443:127.0.0.1 -sS --max-time 10 \
  -o /dev/null -w 'Origin /up: HTTP %{http_code}\n' https://chonmaylanh.com/up
ps -eo user:32,group:32,args | grep '[p]hp-fpm: pool lps_chonmaylanhcom'
stat -c '%A %U:%G %n' .env storage/logs bootstrap/cache
tail -n 20 /var/log/nginx/chonmaylanh.com_error.log
)
```

**Dashboard vẫn 500 khi `storage/logs` ghi được.** Nếu Laravel log có `file_put_contents(.../storage/framework/cache/data/...): Permission denied`, lỗi nằm ở quyền ghi cache file. Dashboard gọi `User::can()` để lọc widget; Spatie Permission tải permission registry qua Laravel `FileStore`, nên lỗi này có thể xuất hiện tại `MainDashboardWidget::canView()` dù bảng quyền và đăng nhập vẫn hoạt động. Đây là lỗi quyền của thư mục cache, không phải migration Dealer.

Kiểm tra đúng thư mục gây lỗi bằng user của PHP-FPM. Xác nhận pool user/group từ cấu hình PHP-FPM trước; không đoán tên user.

```bash
(
cd /home/lps_chonmaylanhcom/public_html || exit 1
namei -l storage/framework/cache/data/85/5f
stat -c '%A %U:%G %n' storage/framework/cache storage/framework/cache/data storage/framework/cache/data/85
runuser -u lps_chonmaylanhcom -- test -w storage/framework/cache/data \
  && echo 'Permission cache OK' || echo 'PHP-FPM khong ghi duoc cache'
)
```

Thay `lps_chonmaylanhcom` bằng user đã xác minh nếu pool dùng tên khác. Nếu không ghi được, áp dụng khối **Sửa quyền** bên dưới sau khi xác nhận group của pool; khối đó đặt quyền group-write cho `storage` và `bootstrap/cache`, gồm cả cache Spatie. Sau sửa, chạy `php artisan optimize:clear` bằng tài khoản site, rồi kiểm tra lại quyền ghi và mở `/admin`.

**Sửa quyền** khi đã xác nhận user và group của pool đều là `lps_chonmaylanhcom` và log báo lỗi quyền như trên. Chạy khối sau bằng `root`. Quyền `640` cho phép pool đọc `.env`. Bit setgid trên các thư mục runtime giúp file mới kế thừa group của site.

```bash
(
  set -e
  cd /home/lps_chonmaylanhcom/public_html
  pool=lps_chonmaylanhcom
  chgrp "$pool" .env
  chmod 640 .env
  chgrp -R "$pool" storage bootstrap/cache
  chmod -R g+rwX storage bootstrap/cache
  find storage bootstrap/cache -type d -exec chmod g+s {} +
  runuser -u "$pool" -- sh -ec '
    test -r .env
    test -r vendor/autoload.php
    test -w storage/logs
    test -w storage/framework/views
    test -w storage/framework/cache/data
    test -w bootstrap/cache
    echo "Quyền PHP-FPM OK"
  '
)
```

**Xác minh sau sửa.** Hai request trực tiếp tới origin và ba request qua domain công khai dưới đây đều cần trả HTTP 200. Nếu còn 500, đối chiếu lỗi mới nhất trong `storage/logs/laravel*.log` và error log Nginx với thời điểm gọi lại.

```bash
for path in /up /; do
  curl --resolve chonmaylanh.com:443:127.0.0.1 -sS --max-time 10 \
    -o /dev/null -w "Origin $path HTTP %{http_code}\n" "https://chonmaylanh.com$path"
done
for path in /up / /san-pham; do
  curl -sS --max-time 10 -o /dev/null -w "Public $path HTTP %{http_code}\n" \
    "https://chonmaylanh.com$path"
done
```

## Form đăng nhập hiện nhưng bấm đăng nhập chưa vào được

Mở DevTools → Network, tải lại `/admin/login` và tìm `livewire.min.js`. Trên `chonmaylanh.com` từng ghi nhận HTML và CSS Filament trả 200, còn script này trả 404 với trang lỗi Nginx. Filament dùng script để gửi form bằng POST tới endpoint Livewire. Kiểm tra script trước khi xử lý tài khoản.

Tại project root trên Live, liệt kê các route và kiểm tra bundle Composer:

```bash
php artisan route:list --path=livewire
test -s vendor/livewire/livewire/dist/livewire.min.js && echo 'Bundle OK'
```

Sao chép **đường dẫn và query string thực tế** của script từ Network. Tiền tố `livewire-…` thay đổi theo APP_KEY. Chạy GET qua origin và qua domain để so sánh:

```bash
read -r -p 'Đường dẫn script từ Network (bắt đầu bằng /): ' path
curl --resolve chonmaylanh.com:443:127.0.0.1 -sS -o /dev/null \
  -w 'Origin HTTP %{http_code} %{content_type}\n' "https://chonmaylanh.com$path"
curl -sS -o /dev/null -w 'Public HTTP %{http_code} %{content_type}\n' \
  "https://chonmaylanh.com$path"
```

Nếu route của CLI khớp với HTML, bundle tồn tại và **origin** vẫn trả trang 404 của Nginx, kiểm tra cấu hình vhost cùng các include bằng `nginx -T`. Khi xác nhận rule file tĩnh bắt mọi URL kết thúc bằng `.js`, ưu tiên chuyển prefix động của Livewire tới front controller trong vhost này:

```nginx
location ^~ /livewire- {
    rewrite ^ /index.php last;
}
```

Sau khi operator kiểm tra `nginx -t` và reload cấu hình, chạy lại hai GET. Cả hai phải trả 200 với MIME JavaScript. Nếu origin đã đúng nhưng public còn trả 404, kiểm tra cache của URL đó tại CDN. Nếu prefix trong HTML khác route CLI, đối chiếu release, cấu hình đã cache và APP_KEY đang dùng bởi CLI và PHP-FPM. Giữ nguyên APP_KEY hiện hữu.

Khi script đã tải được, dùng tài khoản được cấp để kiểm tra POST `/livewire-…/update`, redirect tới `/admin` và tải lại dashboard. Nếu POST trả 419, kiểm tra cookie phiên trên đúng hostname/HTTPS và quyền ghi session (`SESSION_DRIVER=file`) hoặc bảng `sessions` (`database`). Khi form báo sai thông tin đăng nhập, có thể kiểm tra tài khoản hiện hữu ở chế độ chỉ đọc:

```bash
php artisan tinker
```

```php
$u = App\Models\User::where('email', '<email quản trị>')->first();
[$u !== null, $u?->is_active, filled($u?->getAuthPassword()), $u?->getRoleNames()];
```

Kết quả thứ ba chỉ xác nhận đã lưu trường mật khẩu. Panel dùng guard phiên `web`, model User kiểm tra `is_active`, còn role/permission quyết định quyền theo chức năng. Chỉ dùng `app:install --force` cho lần khởi tạo database mới. AdminUserSeeder có thể cập nhật hash và đồng bộ role của email đã tồn tại.

## Module Đại lý

Module thêm schema; không tự tạo đại lý thật. Sau khi operator backup DB và chạy migration của phiên bản mới, kiểm tra rồi import master/dịch vụ bằng command riêng:

```bash
php artisan dealer:import-locations
php artisan dealer:seed-services
# Hai lệnh trên chỉ dry-run. Sau khi xem số lượng/checksum hợp lệ:
php artisan dealer:import-locations --apply
php artisan dealer:seed-services --apply
php artisan permissions:sync --dry-run
php artisan permissions:sync --apply
```

`permissions:sync` bổ sung registry quyền; không dùng `--reset-default-roles` trên hệ thống hiện hữu. Super Admin được Gate cho phép trực tiếp. Gán quyền Dealer/dịch vụ/địa giới/moderation cho các role khác theo nhu cầu. Nhập đại lý tại `/admin/dealers`; mỗi đại lý cần tỉnh và xã hiện hành. Địa chỉ ba cấp cũ là thông tin tùy chọn, do Admin đối chiếu. Đại lý mới mặc định chưa công khai; bật **Công khai** sau khi kiểm tra.

Để hiển thị trên trang chủ, vào **Cài đặt → Display → Đại lý trên trang chủ**, bật block và chọn chế độ `auto`, `featured`, `region` hoặc `manual`. `auto` dùng đại lý nổi bật khi khách chưa chọn vùng; GPS chỉ được hỏi sau khi khách bấm **Tìm đại lý gần tôi**. Module không tự tạo đại lý: tạo/kiểm tra dữ liệu ở `/admin/dealers`, bật công khai và đánh dấu nổi bật nếu cần làm nội dung fallback. Chọn `region` cần đặt tỉnh mặc định hoặc khách chọn tỉnh trên trang chủ.

Master được đóng gói tại `resources/geography/`: hệ hiện hành `v5.2.0` (34 tỉnh, 3.321 xã), hệ cũ `v2.4.1` (63 tỉnh, 696 huyện, 10.035 xã), nguồn `thanglequoc/vietnamese-provinces-database`, giấy phép MIT kèm theo. `manifest.json` lưu commit nguồn và SHA256; command kiểm tra checksum, version, mã, quan hệ cha–con trước transaction; chạy lại giữ ID và nội dung SEO đã nhập. Đây là hai snapshot độc lập, không tự ánh xạ địa chỉ cũ sang mới. Mã cấp tỉnh hiện hành đã được đối chiếu danh mục NSO; không coi đây là chứng nhận đối chiếu từng xã.

Leaflet/CSS được Vite build cùng source; kiểm tra manifest và asset theo phần build ở trên. Bản đồ mặc định dùng tile OpenStreetMap với attribution; không prefetch hoặc tải offline. Có thể đặt `DEALER_TILE_URL` và `DEALER_TILE_ATTRIBUTION` cho nhà cung cấp raster tương thích và tuân thủ chính sách của nhà cung cấp. Nếu tile lỗi, liên kết chỉ đường vẫn dùng được.

GPS cần HTTPS và header `Permissions-Policy` của Nginx/CDN không được ghi đè thành `geolocation=()`. Laravel cho `geolocation=(self)` ở `/dai-ly` và các trang con; trang chủ cũng được phép khi block Đại lý và tùy chọn định vị đều bật. Khách chủ động bấm nút mới được hỏi vị trí; tọa độ gửi POST có CSRF, không xuất hiện trên URL. Review khách không cần tài khoản, luôn chờ duyệt tại `/admin/dealer-reviews`.

Phân giải map short-link chỉ chạy khi Admin bấm lấy tọa độ. Server cần PHP CLI có `dns_get_record`, quyền chạy subprocess, cURL/TLS và truy cập HTTPS outbound. DNS và HTTP đều có timeout, kiểm tra IP public và pin kết nối; nếu hosting không cho subprocess hoặc link không trả tọa độ, nhập latitude/longitude thủ công. Không cần API key Google Maps.

### Cấu hình hiển thị Đại lý trên trang chủ

Trong **Cài đặt → Display**, bật/tắt block Đại lý, chọn chế độ `auto`, `nearby`, `featured`, `region` hoặc `manual`, đặt số lượng và kiểu thẻ. Dùng mục **Thứ tự section trang chủ** để kéo section Đại lý tới vị trí mong muốn; thay đổi vị trí không tự bật block. Chọn kiểu hiển thị Brand, dòng sản phẩm và dịch vụ tại nhóm tùy chọn hiển thị Đại lý. Nếu danh sách thủ công không có đại lý đang hoạt động/công khai, block không tự thay bằng đại lý khác.

Để dùng `manual`, chọn **Chọn thủ công**, chọn các đại lý đang công khai, kéo thả các mục đã chọn theo thứ tự muốn hiển thị rồi nhấn **Lưu cấu hình**. Tải lại trang cài đặt và trang chủ để kiểm tra thứ tự; đại lý bị tắt hoặc xóa sẽ không xuất hiện. Để dùng `region`, chọn **Theo khu vực mặc định** rồi chọn tỉnh hiện hành. Chế độ `featured` chỉ hiển thị đại lý công khai được đánh dấu nổi bật; khi chưa có đại lý nổi bật, danh sách sẽ rỗng. Dữ liệu địa giới hiện hành là Tỉnh/Thành → Phường/Xã; địa chỉ cũ có thêm Quận/Huyện.

Sau khi cập nhật từ phiên bản cũ, chạy các lệnh import và đồng bộ quyền ở mục **Module Đại lý** nếu server chưa thực hiện các bước đó. Đây là các lệnh riêng, không nằm trong `migrate --force`; chạy bản kiểm tra trước, sao lưu database và xem kết quả trước khi dùng `--apply`. Trên server đã cài module, chúng có thể được chạy lại để đồng bộ bộ dữ liệu đi kèm. Trước khi cập nhật hãy lưu backup database và giữ nguyên `.env` cùng `APP_KEY`.

GPS không được hỏi lúc tải trang. Khách phải bấm **Tìm đại lý gần tôi**; nếu từ chối, directory và lọc theo Tỉnh/Xã vẫn dùng được. Bản đồ tải tile theo cấu hình `DEALER_TILE_URL`; giữ attribution và tuân thủ chính sách sử dụng/cache của nhà cung cấp.
