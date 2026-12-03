# Nạp gói catalogue cùng bản cập nhật

Gói `data/catalogue/releases/catalogue-review-2026.12.02.1/` được sinh từ MySQL Local, gồm dataset.json và manifest.json. Có 28 nguồn/1.301 trang, 3.243 danh tính model và 7.500 statement; bao gồm 4.205 lượt ứng viên chưa xác minh. Profile `catalogue-review-v1` chỉ nạp vùng review, không sửa Product thương mại.

PDF gốc chưa được bàn giao qua Git/kho bất biến. Nạp review không cần PDF; duyệt/công bố phải cung cấp đúng PDF/hash. Không tự nâng trạng thái dữ liệu nhập. Bộ trích xuất vẫn PARTIAL; đây chưa phải toàn bộ sản phẩm catalogue đủ điều kiện công khai.

## Update sau khi đã backup và thử restore

Chạy bằng owner của site từ checkout có cả code, migration và gói:

```bash
php artisan migrate --force
# Đối chiếu dữ liệu nghiệp vụ trước/sau migration tại mốc này.
php artisan catalogue:dataset check data/catalogue/releases/catalogue-review-2026.12.02.1
php artisan catalogue:dataset dry-run data/catalogue/releases/catalogue-review-2026.12.02.1
# Chỉ tiếp tục khi valid=true, errors=[] và phạm vi review đã được cho phép.
php artisan catalogue:dataset apply data/catalogue/releases/catalogue-review-2026.12.02.1
php artisan catalogue:dataset verify data/catalogue/releases/catalogue-review-2026.12.02.1
```

Cài mới cũng theo thứ tự migrate → check → dry-run → apply → verify. Không chạy seed reset, migrate:fresh hoặc restore toàn DB dev lên Live. Script deploy hiện giữ maintenance để operator kiểm chứng; chạy chuỗi dataset sau đối soát schema và trước bước mở site. Không bật site khi verify thất bại.

`apply` đối soát scope rồi ghi receipt trong `catalog_dossier_releases` trong cùng transaction. Chạy lại cùng version/bytes không nhân bản. Cùng version nhưng manifest khác bị chặn. Lỗi phải trả exit code khác 0; dữ liệu vừa nạp và receipt bị rollback. Không drop bảng hay rollback schema có dữ liệu để khắc phục.

Giá/ảnh/SEO/slug và sản phẩm riêng của Live không nằm trong gói này. Khi nội dung dossier đích khác nguồn, lệnh dừng báo khóa xung đột. Version tiếp theo sửa/thu hồi dữ liệu và bảo toàn quyết định duyệt cần quy trình update riêng; hiện chưa hỗ trợ tự ghi đè. Thay đổi dữ liệu đã duyệt không thể đi qua profile review.

## Sinh từ Local và đối chiếu

```bash
php artisan catalogue:dataset build data/catalogue/releases/TEN_VERSION_MOI --dataset-version=TEN_VERSION_MOI
php artisan catalogue:dataset verify data/catalogue/releases/TEN_VERSION_MOI
php artisan catalogue:dossier-export artifacts/catalogue-dossier-exports
python scripts/verify_catalogue_dossier_exports.py artifacts/catalogue-dossier-exports
```

Thư mục build phải chưa tồn tại. Manifest có checksum file và fingerprint record logic sắp theo khóa; không nhúng SHA của commit chứa chính manifest. Release SHA phải ghi riêng trong báo cáo sau commit/push. Chỉ đưa gói catalogue và code vào Git; backup private, .env và dữ liệu khách hàng không thuộc gói. Push, clone remote, staging và Live có verdict riêng; không coi file có trên máy dev là bằng chứng remote.
