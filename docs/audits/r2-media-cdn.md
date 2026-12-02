# R2, Media và CDN — báo cáo kiểm toán

Ngày kiểm toán: 30-11-2026
Trạng thái: PARTIAL — code đã sửa và Local migration đã chạy; chưa đủ điều kiện phát hành.

## Baseline

| Thuộc tính | Kết quả |
|---|---|
| Version ban đầu | 1.33.18 |
| Branch | main |
| SHA local ban đầu | c295725f2fe3c366cc5adf86e1ed5e8fe1db4e68 |
| SHA origin/main sau fetch | c295725f2fe3c366cc5adf86e1ed5e8fe1db4e68 |
| Tag trước bản R2 | v1.33.19 |
| PHP / Laravel | 8.3.16 / 13.42.0 |
| Filament / Livewire | 5.11.2 / 4.4.8 |
| AWS SDK / Flysystem S3 | 3.393.4 / 3.32.0 |
| Migration mới | 2026_11_30_000001_add_r2_sync_operation_diagnostics |
| Trạng thái migration Local | Ran |
| Version dự kiến cho R2 | v1.33.20; người dùng miễn chạy thêm test |

DEPLOY.md, deploy.sh, tests/scripts/deploy-preflight.sh và README.md đã có chỉnh sửa từ công việc triển khai trước đó. Các thay đổi này được giữ nguyên; chưa stage hoặc đưa vào commit.

## Nguyên nhân gốc đã xác minh

### Settings Test báo PASS trong khi Media & CDN Test báo FAIL

ROOT_CAUSE: Hai nút đã thực hiện hai phép thử khác nhau. Settings Test cũ gọi HTTP GET tới Public URL và coi cả HTTP 403 lẫn 404 là thành công. Media & CDN Test gọi S3 API HeadBucket, vì vậy mới phát hiện quyền hoặc cấu hình bucket không dùng được.

EVIDENCE: Bản gốc của ManageSiteSettings.php chứa điều kiện successful hoặc status 403/404. Bản gốc của R2SyncManager.php gọi R2ConnectionService::testConnection(). Hiện cả hai nút đều gọi cùng diagnostic service và hiển thị rõ rằng HeadBucket không kiểm tra upload, delete hay CDN.

FILE:LINE: app/Filament/Pages/ManageSiteSettings.php, action test_r2; app/Filament/Pages/R2SyncManager.php, action test_r2; app/Services/Media/R2ConnectionService.php, testConnection.

### Ba file upload thất bại

ROOT_CAUSE: Chưa thể xác định lỗi API thực tế của từng file. Ảnh Live chỉ chứng minh 3/3 file được xử lý và 3 file thất bại; không có job artifact hoặc sanitized error từng file. Không gọi R2 hoặc đọc Live database để đoán nguyên nhân.

FIX: Job mới lưu operation, attempt_count, last_attempted_at và error_code cho từng file. Nó so sánh SHA-256 nếu object đã tồn tại, không ghi đè object có nội dung khác, xác minh object sau upload và ghi metadata trong transaction. UI chỉ báo SUCCESS khi tất cả file thành công; kết quả hỗn hợp là PARTIAL, toàn bộ thất bại là FAILED.

REPRODUCTION: Các regression tests dùng fake storage bao phủ file lỗi local, object conflict, partial failure, retry với object trùng nội dung và job bị chặn bởi lock.

### Credential và nguồn cấu hình

R2 runtime dùng SiteSetting qua SettingService làm nguồn hiệu lực. Credential được mã hóa bằng Laravel Crypt. AppServiceProvider áp dụng cấu hình đó vào filesystem disk khi khởi động; MediaDiskService và worker sync làm mới cache cấu hình để worker sống lâu không dùng disk cũ. Các biến CLOUDFLARE_R2_* còn trong config/.env.example là cấu hình legacy; runtime có bảng SiteSetting sẽ ghi đè disk từ DB. Không tìm thấy consumer của config media.r2.

R2 Access Key và Secret đã được loại khỏi state của form settings chung. Super Admin thay cả cặp trong action riêng; hành động không có nghĩa là UNCHANGED, thay cặp là SET_NEW_VALUE, xóa cặp là CLEAR_VALUE và chỉ khả dụng khi R2 đã tắt. Candidate HeadBucket thất bại thì giữ cặp cũ. Logs chỉ ghi actor và tên trường.

Route hiện hành cho settings là ManageSiteSettings; ManageSettings cũ không được đăng ký route.

### Queue và trạng thái job

Sync Upload trước đây chạy bằng dispatchSync trong request. Job mới vào queue default, timeout 900 giây, retry_after mặc định 960 giây. Worker reload SiteSetting và xóa Laravel disk cache trước khi dùng R2. Cache lock chặn upload song song; action retry và run-now cũng từ chối job upload khác đang active.

## Inventory và call path

| Entry point | Luồng | Ghi chú |
|---|---|---|
| Admin → Cài đặt website, ManageSiteSettings | Lưu bucket, endpoint, CDN URL, default folder và trạng thái enabled vào SiteSetting | Credential có action riêng và mã hóa |
| Admin → Media & CDN, R2SyncManager | HeadBucket, quét local, tạo upload job, dry-run/apply URL | Quyền tách theo r2.view, r2.test, r2.scan, r2.sync |
| AppServiceProvider | DB settings → cấu hình Laravel disk | Disk cache bị xóa khi refresh |
| MediaDiskService | Upload, disk selection, local fallback | Lỗi cấu hình bật R2 được log bằng mã, không tự fallback credential khác |
| R2SyncService | Scan Storage public, tạo stable object key theo default folder | Bao gồm ảnh, tài liệu và video local; không scan ZIP/import payload |
| SyncR2MediaJob | Local read → SHA → HEAD/compare → upload nếu thiếu → remote read/verify → transaction metadata | Giữ local file mặc định; delete chỉ khi setting retention bật rõ ràng |
| MediaUrlReplaceService / ReplaceMediaUrlsJob | Thay URL cho MediaFile có object key đã xác nhận | Hỗ trợ path Unicode/space và URL JSON escaped; dry-run cần cùng nguồn/đích trước Apply |
| media_url helper | MediaFile.r2_key → exact/default key → CDN URL; nếu không có remote key thì local URL nếu tồn tại | Mã hóa từng path segment, không lặp prefix |
| media:audit | Database media references → local Storage → MediaFile metadata | Không gọi R2, không xác nhận CDN |
| Product/Brand/Category/Post/Case Study/Dealer/Banner/Review | Các accessor/view dùng media_url | Ảnh private và upload Import/Export nằm trên local private disk, không public hóa |

Không tìm thấy R2 API route riêng. Việc chẩn đoán và đồng bộ đi qua Filament pages và queue jobs. Các R2 path không chia sẻ logic Import/Export hoặc Catalog Import.

## Thay đổi đã thực hiện

- Thống nhất Settings Test và Media & CDN Test trên HeadBucket.
- Thêm validation tách configured/enabled/syntax-valid; không dùng độ dài cố định Access Key/Secret.
- Thêm status riêng cho bucket access, write/delete not tested, CDN configured/not tested.
- Thêm action thay cặp credential, action xóa credential khi R2 tắt, masking và audit log không chứa giá trị.
- Refresh filesystem disk từ SiteSetting trong upload và long-lived worker; fallback public nếu env default là r2 nhưng R2 đang tắt hoặc không hợp lệ.
- Đưa upload sync sang queue; thêm lock, retry rõ ràng, file-level diagnostics, SHA verification và object conflict guard.
- Hiển thị progress processed/success/failed/skipped với màu theo trạng thái; làm sạch nội dung lỗi cũ trước khi render.
- Dùng exact r2_key cho public URL và URL migration; không ghi đè object khác nội dung.
- Mở rộng local media scan sang AVIF và video phổ biến; loại archive/private import payload.
- Thêm migration chẩn đoán và status completed_with_errors. Trên SQLite, migration giữ status scanned tương thích để regression tests phản ánh MySQL.
- Sửa media:audit để gọi rõ đây là kiểm tra local/metadata; không còn tuyên bố “missing everywhere” hoặc “R2 OK” khi chưa gọi remote.

## Backup, migration và dữ liệu Local

Backup Local MySQL mới nhất có 387,699,701 bytes, SHA-256 61f20c365804d22d081a49421136216244827dfd7888e14f83078b6a14f8f3ed. Restore thử thành công: 95 bảng và 378 Product; source không đổi trong backup-only verification. Dump giữ trong storage/app/private/import-export-audit, ngoài Git.

Migration chạy thành công trên Local MySQL. Sau migration, 378 Product, 56 Brand, 22 Category, 221 SiteSetting và 15 MediaFile giữ nguyên count/checksum. R2 job/item có checksum vật lý khác do enum và cột mới; projection tất cả cột cũ so với dump trước migration bằng nhau: 7 job và 75 item. Migration có trạng thái Ran, diagnostic columns tồn tại.

Một backup verification trước đó phát hiện local app tạo thêm record data_export_jobs trong lúc kiểm tra dài. Không sửa hoặc xóa các record đó. Backup cuối được tạo lại sau đó và source ổn định trong toàn bộ lượt dump/restore.

## Media inventory Local

Lệnh media:audit sau khi mở rộng field map quét 1,536 trường, trong đó 1,292 rỗng; tìm thấy 1 path local, 324 path không có file local, 1 reference có MediaFile metadata synced, 0 untracked CDN URL và 0 object R2 được kiểm tra.

324 path thiếu file local không chứng minh object thiếu trên R2. Lệnh không gọi remote; vì vậy tình trạng 324 path vẫn UNVERIFIED. Cần chạy kiểm chứng trên bucket thử được cấp phép hoặc có artifact Live đã làm sạch. Không được upload/delete lại trên Live để làm xanh báo cáo.

## Kết quả kiểm thử và giới hạn

| Gate | Trạng thái |
|---|---|
| R2 focused regressions đã chạy trước waiver | PASS: 22 tests, 136 assertions |
| PHPUnit đầy đủ đã chạy trước waiver | PASS: 800 passed, 1 skipped, 4,783 assertions |
| Vite build trước waiver | PASS; asset phát hành được build lại từ working tree v1.33.20 |
| composer validate --strict trước waiver | PASS |
| PHP lint / git diff --check trước waiver | PASS |
| Browser trước waiver | Chạy riêng: 86 passed, 2 skipped. Các lượt test trên code Import/Export tiếp theo không thay thế kiểm chứng R2 thật |
| Backup restore / migration Local MySQL | PASS |
| MySQL synthetic 10k import + rollback script | Worker/rollback assertions đi qua; script lần đầu dừng vì concurrent data_export_jobs. Backup-only lần sau PASS |
| Real R2 HeadBucket | PASS ngày 01-12-2026: R2_BUCKET_ACCESS_OK, dùng cấu hình Local |
| Real R2 object read-write-delete | NOT_RUN: chưa có bucket thử riêng; người dùng chấp nhận phát hành theo waiver |
| CDN delivery | NOT_RUN: chưa có object test công khai; người dùng chấp nhận phát hành theo waiver |
| Live job artifact | NOT PROVIDED; nguyên nhân thật của 3 file lỗi chưa được chứng minh |
| Production verification | NOT PERFORMED |

## Release gates

CODE CHANGES: Có.
LOCAL MIGRATION: Ran sau backup/restore proof.
FULL TESTS AFTER LAST CHANGE: NOT_RUN_BY_USER_REQUEST; kết quả trước waiver ghi ở bảng trên.
REAL_R2_HEAD_BUCKET: PASS.
REAL_R2_OBJECT_TEST: WAIVED_BY_OPERATOR, chưa được xác minh.
MEDIA DATA PARITY: Chưa xác nhận trên R2; Local audit có 324 reference không có file local.
VERSION: v1.33.20 chứa bản vá R2 sau v1.33.19.
GITHUB COMMIT/PUSH/TAG CHO R2: Xem trạng thái remote thực tế khi phát hành; không ghi PASS từ báo cáo Local.
READY_FOR_LIVE_UPDATE: Người vận hành phải làm theo DEPLOY.md và giữ proof waiver/backup.
PRODUCTION_VERIFIED: NO.

Ngày 02-12-2026, code sync dùng PutObject với If-None-Match: * để ghi có điều kiện; AWS SDK hiện cài hỗ trợ header này. Cloudflare mô tả phép ghi là atomic trong [S3 API compatibility](https://developers.cloudflare.com/r2/api/s3/api/). Trường hợp 412 đọc lại và so SHA-256 với file local. Regression giả lập client cạnh tranh, 412 và CDN từ chối đã đạt 22 tests/136 assertions trước waiver.

Kiểm tra chỉ đọc trên cấu hình Local: HeadBucket thành công; 323/323 đường dẫn Product duy nhất và 15/15 MediaFile được đánh dấu synced không thấy object tương ứng trên R2; không có object sẵn để kiểm tra CDN. Cấu hình CDN thuộc domain Live. Các kết quả này chỉ phản ánh bucket đang gắn với Local, không xác nhận dữ liệu trên storage của Live server.

Do 15 MediaFile đã đánh dấu synced nhưng remote không thấy object, media_url() giờ kiểm tra key thật trước khi tạo CDN URL; khi key thiếu, nó kiểm tra local file và dùng fallback của caller. Cache key được tăng version để bỏ trạng thái đã ghi nhớ từ code trước.

Cấu hình Local đang bật sync và chính sách xóa local sau upload. Code mới kiểm tra nội dung CDN bằng GET có stream và so SHA-256 trước khi xóa; CDN lỗi khiến job failed và giữ file local. Upload/URL replace cũng kiểm tra các công tắc enable trong Site Settings. Chưa có bucket thử nghiệm riêng nên REAL_R2_OBJECT_TEST và CDN delivery vẫn BLOCKED.

Ghi đồng thời đã được xử lý ở mức code bằng PutObject có điều kiện và regression giả lập cạnh tranh. Chưa có bucket/prefix thử được cấp phép để kiểm tra upload, readback, delete tạm và cleanup; cũng chưa có object public để kiểm tra CDN độc lập. Người dùng đã xác nhận chấp nhận phát hành mà không chạy thêm test. Release v1.33.20 phải mô tả đúng giới hạn này; không được đánh dấu Production PASS chỉ vì đã push code.
