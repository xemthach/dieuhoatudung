# Audit CSS/UI và responsive · 05-12-2026

## UI-01 · Catalogue pagination · Fixed

Trang `/admin/catalogue-dossier` render `dossierModels()->links()` qua view pagination Tailwind của Livewire. View này sinh SVG với `w-5 h-5`. Theme Admin chỉ quét app/Filament và resources/views/filament, vì vậy các utility dùng riêng trong view vendor Livewire không được build. Trang nhận hai bộ nút mobile/desktop hiển thị sai và SVG dùng kích thước intrinsic.

Bằng chứng trong resources/views/filament/pages/catalogue-dossier.blade.php tại component phân trang. Style source trong resources/css/filament/admin/theme.css dòng 1–4 và vendor/livewire/livewire/src/Features/SupportPagination/SupportPagination.php. Public CSS có source riêng cho Laravel pagination, trong khi Admin nhập theme Filament. Vite manifest và stylesheet của request đều tải thành công.

| Viewport | SVG trước | Vùng pagination trước | Vùng pagination sau |
|---|---:|---:|---:|
| 375 | 154,59 px | 256,59 px | 36 px |
| 768 | 192,73 px | 274,73 px | 36 px |
| 1024 | 192,73 px | 274,73 px | 36 px |
| 1440 | 192,73 px | 274,73 px | 36 px |
| 1920 | 192,73 px | 274,73 px | 36 px |

Thay bằng `x-filament::pagination`, giữ paginator và Livewire WithPagination hiện hành. Icon Filament sử dụng selector `.fi-icon.fi-size-md` với width/height `calc(var(--spacing) * 5)`, specificity (0,2,0), computed 20 px. Icon ẩn theo breakpoint đo bounding rect 0, CSS vẫn 20 px. Parent hiện là nav.fi-pagination. Chuyển sang trang 2 đã được kiểm tra bằng thay đổi record đầu.

Nguồn ảnh trước/sau và DOM/computed-style JSON tại storage/framework/testing/ui-pagination. before-375/768/1024/1440/1920.png và after tương ứng. before.json lưu DOM/class/kích thước/stylesheets, after.json có thêm CSS rule khớp sizing. Các ảnh được chụp cùng viewport, chiều cao 1000 px và scroll đến paginator. Nội dung sau fix có vị trí dọc khác do chiều cao component đã giảm.

## Layout và các thành phần dùng chung

Model catalogue thêm min-w-0 và break-words cho vùng tiêu đề để hỗ trợ mã dài. Không thêm selector toàn cục cho SVG. Các bảng Filament của Product/AI/Dealer đã dùng pagination Filament. Quét các lệnh links() hiện thấy catalogue là custom Admin page duy nhất dùng links trực tiếp, các nơi còn lại thuộc public views. Public CSS có nguồn Laravel pagination riêng.

Browser test tests/browser/ui-pagination.spec.ts thực hiện 5 viewport trên catalogue, 50 lượt route/viewport trên 10 route khác, đo overflow trang, kích thước icon pagination và danh sách stylesheet, chụp screenshot, theo dõi pageerror và lỗi HTTP build/Livewire. Routes gồm Product, AI Product Jobs, Data Transfer, Product Governance, Dealer, Settings, Media/CDN, public Product, Dealer và Compare. Kết quả PASS trên Chrome. Chi tiết ở system-smoke.json cùng thư mục evidence.

Các trang đang có dữ liệu test thể hiện trạng thái thực từ fixture. Smoke route không chứng nhận mọi modal/nested table hoặc mọi nội dung dài. Import Preview có payload thực, AI Review với mọi trạng thái, chart, RichEditor và các custom widget vẫn cần coverage cụ thể. Cross-browser Firefox/WebKit chưa chạy, Live/CDN cache chưa xác minh. Không ghi toàn hệ thống PASS.

## Gate đã chạy

- Browser trước sửa FAIL tại kích thước SVG/pagination, sau sửa PASS và chuyển trang thành công.
- Browser smoke 50 route/viewport PASS, không page overflow hoặc lỗi build/Livewire được ghi nhận.
- Vite production build PASS và php artisan view:cache PASS.
- Full PHPUnit và MySQL AI kết quả được cập nhật ở báo cáo cross-module cùng đợt.
- Kết quả cuối gồm PHPUnit 829 passed/1 skipped/4915 assertions, MySQL 31 passed/97 assertions.

## Phát hiện ngoài pagination

UI-02 · Marketing campaign video preview · NOT_VERIFIED. Browser marketing-content.spec.ts không tìm thấy iframe YouTube ở fixture video popup. Năm scenario sau bị bỏ qua do nhóm serial. Các ca AI đã được chạy riêng và đạt 3/3. Cần trace renderer/modal/content state riêng trước khi kết luận nguyên nhân CSS. Không đổi dữ liệu hoặc policy để vượt qua phép kiểm này.
