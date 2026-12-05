# Audit Global Settings — 05-12-2026

Baseline main f9b522b4f42fd1a99898a2c1ed701e202ab12594, VERSION 1.33.21. MySQL Local, file cache, 234 settings, 22 group, không có group/key trùng. Snapshot hash trước/sau: 52e6d06c0a9a03dd38488fbbe958f6bfbc368f685e6f1354a43da4637e514299. Production chưa kiểm tra và không thay đổi.

Chỉ mục literal tại settings-static-inventory.md: 1.095 file, 156 key setting, 132 key config, 180 tên env, 86 match upload. Đây không phải tổng số settings hoặc consumer: lời gọi động, seed, writer và alias cần đối chiếu thủ công.

| ID | Trạng thái | Bằng chứng / nguyên nhân | Sửa / kiểm tra |
|---|---|---|---|
| GS-01 P1 | Fixed | HeroSlideForm cố định 5120 KB và MIME; DB Local image_max_size_kb=5120; ảnh user là môi trường chưa xác minh | Hero dùng ảnh chung/MIME chung; feature và browser 6451 KB PASS |
| GS-02 P1 | Fixed | SettingService cache fallback caller đầu khi key thiếu | Cache record version mới, fallback theo caller; test missing/set PASS |
| GS-03 P1 | Fixed | Resource SiteSetting ẩn sửa model trực tiếp không xóa cache | Model events invalidate key cũ/mới và afterCommit; bulk delete fetch records |
| GS-04 P1 | Fixed | BrandForm logo không đọc brand_logo_max_size_kb | Form dùng policy logo/MIME; test 8192 KB PASS |
| GS-05 P2 | Fixed UI | Hai trường product_detail.review_max_image_size_mb và review_allowed_image_types có UI nhưng controller dùng upload.review_image_max_size_kb / allowed_image_types | Giữ dữ liệu legacy, chuyển sang chỉ đọc và ghi nguồn hiện hành |
| GS-06 P1 | Fixed | Livewire temp ceiling có thể thấp hơn hợp đồng video/import/dossier | Bao gồm ngưỡng của các luồng riêng; guard riêng tiếp tục áp dụng |
| GS-07 P2 | Needs verification | Dealer 4096 KB; icon 512 KB; admin review max 5 | Cần xác minh chính sách trước khi đổi; giữ nguyên |
| GS-08 P1 | Partial | PHP/Livewire boot, worker dài hạn, cache nhiều process | Invalidate sau commit; worker/proxy thực chưa kiểm chứng |
| GS-09 P1 | Open | integerSetting/csvSetting fallback cho rỗng/sai; SettingService nuốt lỗi/casts invalid | UI upload yêu cầu số nguyên dương; cần xác định fail policy từng key và log không lộ secret |

Ảnh chung default 5120 KB; avatar/brand 2048; product 5120; review 3072; document/file 51200. PHP CLI Local: upload_max_filesize=2G, post_max_size=2G. PHP web, Nginx, proxy, Cloudflare và Live: NOT_VERIFIED. Diagnostics Admin đọc PHP request hiện tại và báo proxy chưa xác minh; POST có overhead nên bound không bảo đảm upload sát ngưỡng.

Feature + Admin: 19 tests/108 assertions PASS; AI guard, Product Transfer, SEO và R2: 32 tests/188 assertions PASS. Browser Hero: 1 PASS, đổi setting qua Admin 5120 → 20480, reload rồi upload PNG 6451 KB và tạo slide trên SQLite cô lập. Full PHPUnit sau sửa cuối: 815 passed, 1 skipped, 4862 assertions; Vite build PASS. Trạng thái toàn hệ thống PARTIAL.
