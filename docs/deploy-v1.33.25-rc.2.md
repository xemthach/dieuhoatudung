# Triển khai thử v1.33.25-rc.2 — Content Studio, Dealer và catalogue review

Đây là release candidate sau v1.33.24 trên nhánh `release/v1.33.25-rc.2`, VERSION `1.33.25-rc.2`. Dùng cho staging và review trước khi cân nhắc Live. Agent chỉ publish code/tag; không xác nhận Production đã cập nhật. Các capability Web Research, vision/image editing và provider ảnh thật vẫn chưa được chứng nhận. Operator phải hoàn tất rehearsal/proof trước apply; không đổi PASS hoặc waiver để vượt gate.

## 1. Kiểm tra trước khi đổi code

Đăng nhập bằng owner của `/home/lps_chonmaylanhcom/public_html`. Nếu đang root, kiểm tra bằng `stat -c '%U %G %n' /home/lps_chonmaylanhcom/public_html`, rồi mở shell owner qua `runuser -l SITE_OWNER`. Không chạy Composer với root.

Phiên bản Production thực tế chưa được đọc trong nhiệm vụ đồng bộ GitHub này. `cat VERSION`, `git rev-parse HEAD` trên server là source version/SHA để điền proof, không lấy nhánh main hoặc phiên bản Local thay thế. Nếu SHA hiện tại không là ancestor của tag, dừng để review lịch sử; không reset/force checkout.

RC2 chứa bản sửa Import Governance thiếu lý do (field validation thay cho 500) và bảo vệ owner/umask trong deploy.sh. Script từ chối root và tài khoản khác owner. Backup, `.env` và report dùng 077; riêng checkout/Composer/cache dùng 022 để source/vendor/assets có thể đọc bởi PHP-FPM. Không dùng `chmod -R 777`, không chown toàn server và không đổi permission `.env` thành public để chữa lỗi.

Nếu lần deploy trước đã tạo file thuộc root, owner cần ghi nhận chính xác file nào bị ảnh hưởng bằng `find`/`stat`; sysadmin sửa ownership từng phạm vi đã xác minh về owner/group của website. Trước khi checkout, owner xác nhận source writable và PHP-FPM đọc được public/build, vendor và bootstrap/cache theo cấu hình pool thực tế. Không mặc định user PHP-FPM trùng SSH owner; không sửa hàng loạt storage hoặc .env khi chưa đối chiếu nhóm/quyền của pool.

Lệnh dưới chạy trong **subshell**: dán cả dấu `(` và `)`. Không chạy `set -e` trực tiếp trong shell SSH, không `source deploy.sh`, không `exec bash deploy.sh`. `test` trả mã 1 sẽ kết thúc subshell/script; shell đăng nhập vẫn còn. Có thể dùng tmux để giữ phiên khi dump/restore lâu.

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
  git tag --sort=-version:refname | head -10
  php artisan migrate:status --no-ansi
)
```

Nếu worktree bẩn: lưu `git diff --binary`, bản sao và SHA-256 từng file vào thư mục private ngoài public_html; xem khác biệt trước khi giải quyết từng file. Không reset --hard/git clean/ép checkout. Đặc biệt giữ `.env`, storage, PDF Catalogue và bản deploy.sh tùy biến của server. Asset build phải lấy đúng bộ đã review trong tag, không tự build rồi ghi đè manifest trong Git.

## 2. Chọn tag đã được công bố và tạo thư mục vận hành

Tag dùng trong hướng dẫn là **v1.33.25-rc.2**. Giữ cùng giá trị trong các bước sau. Kiểm tra SHA với GitHub và report trước khi tiếp tục. Không merge/check out nhánh mới nhất thay cho tag.

```bash
(
  set -euo pipefail
  umask 077
  cd /home/lps_chonmaylanhcom/public_html
  studio_tag=v1.33.25-rc.2
  studio_ops=/home/lps_chonmaylanhcom/release-ops/"$studio_tag"
  test -z "$(git status --porcelain)"
  studio_sha=$(git rev-parse --verify "refs/tags/$studio_tag^{commit}")
  git ls-remote origin "refs/tags/$studio_tag*"
  test "$(git show "$studio_tag:VERSION" | tr -d '\r\n')" = "${studio_tag#v}"
  git merge-base --is-ancestor HEAD "$studio_sha"
  git cat-file -e "$studio_sha:database/migrations/2026_12_06_000001_add_ai_content_capabilities_and_media_evidence.php"
  mkdir -p "$studio_ops"
  chmod 700 "$studio_ops"
  git rev-parse HEAD > "$studio_ops/previous-sha.txt"
  printf '%s\n' "$studio_sha" > "$studio_ops/release-sha.txt"
  git show "$studio_sha:deploy.sh" > "$studio_ops/deploy.sh"
  bash -n "$studio_ops/deploy.sh"
)
```

## 3. Drain worker, backup DB/storage và restore thử

Ghi process manager/queue đang dùng, desired state, worker status, job đang chạy và SHA cũ. Dừng nhận việc mới theo quy trình đang dùng; đợi AI/Import/Export/R2 sync kết thúc rồi dừng đúng chương trình worker của site. Maintenance không dừng queue. Không bật worker hoặc chạy AI hàng loạt để thử deploy.

File MySQL options đặt ngoài webroot, quyền 600, chứa thông tin đúng DB. Không đưa mật khẩu vào câu lệnh/history hoặc tài liệu. Kiểm tra file backup và quyền truy cập, thay các placeholder trước khi chạy:

```bash
(
  set -euo pipefail
  umask 077
  cd /home/lps_chonmaylanhcom/public_html
  studio_tag=v1.33.25-rc.2
  studio_ops=/home/lps_chonmaylanhcom/release-ops/"$studio_tag"
  studio_mysql=/PRIVATE/mysql-backup.cnf
  studio_db=TEN_DATABASE_LIVE
  test -f "$studio_mysql"
  test -z "$(git status --porcelain)"
  php artisan down --retry=60
  mysqldump --defaults-extra-file="$studio_mysql" --single-transaction --quick --routines --triggers --events --set-gtid-purged=OFF "$studio_db" | gzip > "$studio_ops/database.sql.gz"
  tar -czf "$studio_ops/storage.tar.gz" storage
  cp -- .env "$studio_ops/env.backup"
  gzip -t "$studio_ops/database.sql.gz"
  tar -tzf "$studio_ops/storage.tar.gz" >/dev/null
  sha256sum "$studio_ops/database.sql.gz" "$studio_ops/storage.tar.gz" "$studio_ops/env.backup" > "$studio_ops/backup-sha256.txt"
)
```

Sao lưu thêm PDF/source ngoài storage và xác nhận bản sao/versioning media R2 theo vận hành của site. Restore DB và storage vào server/DB staging riêng, giữ staging mail/provider thật tắt. Đối chiếu số hàng và hash **các cột gốc** trước/sau migration. Không dùng `migrate:fresh`, seed hoặc import overwrite trên Live. Bản dump SQL chỉ được restore vào DB thử nghiệm đã xác nhận tên riêng.

Migration mới thêm `ai_providers.capabilities_json`, `routing_config_json`, `media_files.content_evidence_json`, `ai_generation_sessions.result_json`, `request_sha256`. Không cần backfill hoặc thay dữ liệu Product. Up tiếp tục được sau DDL dở dang; nếu migration có lỗi, giữ maintenance và xem schema từng cột, không xóa dữ liệu để chạy lại.

## 4. Proof và chạy script của đúng tag

Tạo `verified-release.json` ở thư mục private của release. Dùng giá trị thật từ backup/report; mỗi PASS phải có phép kiểm tương ứng. Không dùng waiver R2 của v1.33.20 cho bản này.

```json
{
  "verified_at": "YYYY-MM-DDTHH:MM:SS+07:00",
  "verified_by": "OPERATOR",
  "source_sha": "SHA_CODE_CU",
  "release_sha": "SHA_TAG_STUDIO",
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

Chạy `--check` trước; chỉ đổi thành `--apply` khi PREFLIGHT=PASS và đã review report. Script giữ maintenance sau apply để operator kiểm tra, không tự mở site:

```bash
(
  set -euo pipefail
  studio_root=/home/lps_chonmaylanhcom/public_html
  studio_tag=v1.33.25-rc.2
  studio_ops=/home/lps_chonmaylanhcom/release-ops/"$studio_tag"
  studio_sha=$(cat "$studio_ops/release-sha.txt")
  bash "$studio_ops/deploy.sh" --app-dir "$studio_root" --tag "$studio_tag" --sha "$studio_sha" \
    --db-backup "$studio_ops/database.sql.gz" --storage-backup "$studio_ops/storage.tar.gz" \
    --proof "$studio_ops/verified-release.json" --already-in-maintenance --check
)
```

Với `--apply`, script checkout SHA/tag, cài locked dependencies, migrate additive, rebuild Laravel caches và đối chiếu dữ liệu. Nó tạo `business-columns.json` trước migration và file SHA-256 bảo vệ danh sách cột; đối chiếu toàn bộ giá trị cũ sau migration và sau bước dataset catalogue. Cột mới NULL không làm sai phép so sánh. Không sửa report/hash/columns list khi có mismatch; cần điều tra thay đổi thật. Các bảng lịch sử/provider AI cũng được đưa vào đối soát. Đọc `REPORT=` do script in ra và giữ report private.

## 5. Cấu hình và smoke test trên staging trước

1. `/admin/ai-providers`: giữ credentials/model cũ. Provider text phải có text + structured; rewrite/SEO/bài dài cần capability tương ứng. AUTO xét availability, capability, context, giới hạn, priority/weight và giá đã khai báo. MANUAL không tự chuyển model. Model trống/không hỗ trợ phải báo không khả dụng.
2. Ảnh AI chỉ bật khi owner đã xác nhận provider/image endpoint/capability, quyền sử dụng đầu ra, size, response format và trần giá mỗi ảnh. Điền ngân sách USD ở Studio. Adapter chỉ nhận base64 từ `/images/generations`. Không thử một request tốn phí trên Live khi chưa có quyền/hạn mức/môi trường.
3. `/admin/content-media-library`: chọn đúng Product và ảnh còn thuộc main image/gallery; xác nhận model/SKU/brand, indoor/outdoor/set, nguồn và quyền owned/licensed. Chỉ Super Admin đăng ký evidence. Ảnh chưa đăng ký không được auto-chọn; không tự gán quyền để làm test pass.
4. Product → Tạo nội dung AI → Content Studio: bật lập dàn ý, chọn loại bài/ảnh, chọn chỉ output cần tạo. Generate phải chỉ tạo AiProductDraft, không sửa Product ngay.
5. Xem bài viết và ảnh; kiểm tra caption/alt đúng model. Sửa section/caption hoặc rewrite một section. Nội dung/ảnh các phần khác phải giữ nguyên. Apply chỉ field đã yêu cầu/đã duyệt; kỹ thuật, SKU/model, SEO ngoài scope và FAQ/tags ngoài scope giữ nguyên.
6. Blog → AI & SEO Content → Content Studio: chọn Product, audience/keyword, preset và ảnh. Generate → preview desktop/mobile → sửa → duyệt/apply → reload. Giữ nguyên Post ID/slug và Draft status; không tự publish.
7. Thử thiếu ảnh, sai model/vai trò dàn, evidence đổi sau generate, quyền actor bị thu hồi và target content bị sửa. Phải từ chối mutation tương ứng hoặc để image unavailable rõ ràng; không ghi success giả.
8. Kiểm tra 375/768/1024/1440/1920 px, ảnh tải đúng URL/disk, không tràn ngang, không thiếu Vite asset. Không hard-code URL CDN hoặc đổi R2 để che lỗi.
9. Catalogue dossier: candidate chưa xác minh không nằm trong lựa chọn liên kết Product. Submit stale candidate hoặc thiếu PDF trả lỗi ngay field, không màn hình exception. Quyền/verify provenance vẫn được giữ.

10. Dealer Import/Export trong Data Center: thử cả XLSX/CSV/JSON; khóa đối chiếu code/slug, geography dùng code + phiên bản, quan hệ dùng slug. Giá trị thiếu cột hoặc blank scalar giữ dữ liệu cũ; JSON null hoặc `__NULL__` xóa field nullable. Quan hệ rỗng chỉ xóa khi cột hiện diện. Tập có lỗi bị chặn nguyên lô; không chuyển Local FK sang Live. Địa giới cũ province/district/ward phải còn đầy đủ.
11. Dealer → Tạo nội dung AI: chọn đúng tên field (không chỉ số), mode/template, AUTO/preferred/manual và ngân sách. Không có provider thì chỉ có template nội bộ, được ghi rõ `internal_template`; không coi đó là AI provider thành công hoặc external fact. Có provider thì Gateway kiểm capability/cost. Sửa draft, duyệt và Apply phải giữ code/slug, field ngoài lựa chọn và quan hệ. Đổi dữ liệu sau generate hoặc sửa payload sau approve phải chặn Apply. Retry/history của Dealer không được chuyển sang Blog.
12. Đổi slug Dealer công khai trên trang Edit: URL cũ phải trả 301 bằng Redirect system hiện có. Import từ chối đổi slug công khai; cập nhật theo code vẫn đúng sau rename. Không sửa code định danh qua file.
13. Đồng bộ registry quyền mới bằng `php artisan permissions:sync --apply` sau backup và review output, **không** thêm `--reset-default-roles` và không seed. Chỉ cấp `dealer.import`/`dealer.export` cho role đã được owner phê duyệt; không tự mở rộng quyền cho mọi nhân viên. Lệnh cache quyền có thể dùng `php artisan permission:cache-reset` nếu đã có trong bản cài.

Lệnh apply giống nguyên khối `--check` ở bước 4, thay đúng một tham số cuối thành `--apply`. Script giữ maintenance sau thành công. Kiểm tra `REPORT=`: business-before/after/after-dataset khớp; migrate và catalogue dataset verify đạt. Nếu site đã review/thay đổi dataset catalogue so với snapshot cũ, bước dataset có thể dừng: giữ nguyên dữ liệu, điều tra report, không hạ trạng thái duyệt hoặc xóa bản ghi để vượt kiểm tra.

Studio chưa có vision/research/image-editing transport và chưa chứng nhận billing/provider thật. Dealer có luồng nội dung riêng dùng Gateway/job chung; Landing Studio chưa có. Các capability chưa kiểm chứng không được đánh dấu PASS từ fake tests. Xem báo cáo RC2 tại `docs/releases/v1.33.25-rc.2.md`; không trình bày bản này như certification toàn hệ thống.

## 6. Mở site và rollback code khi cần

Kiểm tra VERSION/SHA, migrate:status, governance health, manifest và toàn bộ report parity. Khởi động lại **đúng** worker trước đó bằng process manager của site, kiểm tra queue/heartbeat/SHA mới rồi owner mới chạy `php artisan up`. `queue:restart` chỉ gửi tín hiệu thoát sau job, không khởi động worker. Không tạo thêm worker tự chạy song song.

Nếu có lỗi, giữ maintenance/worker dừng và lưu log redacted. Trước mutation nội dung mới, có thể rollback code về previous-sha đã ghi bằng quy trình tag/checkout đã review, cài lại dependencies/cache tương ứng và **giữ schema additive**. Migration down chủ động từ chối khi có evidence. Không rollback DB cũ hoặc drop cột để gỡ code: làm vậy có thể mất drafts/usage/media mới. Nếu dữ liệu thật bị thay đổi, xử lý theo kế hoạch phục hồi đã duyệt và đối chiếu backup trên bản sao; không ghi đè database Live tự động.
