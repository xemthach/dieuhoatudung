# P0 — Product Import/Export và Fact Check: forensic chỉ đọc

Baseline Local: branch `fix/product-data-edit-workflow`, HEAD `b9cfdcd8caa52b37ca13e2d86d5fd91850228430`, VERSION `1.33.25-rc.2`. Working tree có các thay đổi chưa commit từ các nhiệm vụ trước.

## Product

Hai lần truy vấn Local MySQL qua `tests/scripts/product-incident-readonly.php` đều cho thấy Product chưa xóa = 0, Product đã xóa mềm = 0, đếm trực tiếp bảng `products` không áp dụng scope = 0. Lịch sử job #11 ghi `completed`, 225/225 success; job #40 ghi `failed`, 61 success / 226 fail trên 287 dòng, không có receipt. Job #40 có tên file khác với file sự cố. Các bộ đếm job không chứng minh trạng thái commit cuối cùng; chưa có bằng chứng xác định Product bị mất khi nào hoặc thao tác nào gây ra. Không suy luận đây là lỗi checksum hoặc lỗi restore.

Ảnh Product List trước đó đang dùng bộ lọc “Chỉ bản ghi đã xóa”; điều đó giải thích ảnh với điều kiện chỉ có bản ghi active. Tuy nhiên lúc kiểm tra hiện tại bảng vật lý cũng rỗng nên filter không giải thích được tình trạng database hiện tại. Chưa có số lượng Product ngay trước/sau lần upload thực tế; hai phép đếm 0 trong đợt kiểm tra này không phải bằng chứng về trước/sau sự cố.

File `tests/browser/product_export_selected_fix_0612.xlsx` có kích thước 565.694 byte, SHA-256 `65de8905f25c2c23055e19de4051484d5a477a4c107116e6d119f3ed364f0ccd`. Sheet gồm `Data`, `_PRODUCT_TRANSFER_PAYLOAD`, `_PRODUCT_TRANSFER`. Parser hiện tại trả `PRODUCT_TRANSFER: Checksum nội dung không khớp`. Đây là file Transfer có metadata, không phải Business Edit; không được downgrade để bỏ qua integrity. Chưa xác nhận nội dung cụ thể bị sửa hoặc nguồn export chính xác chỉ bằng tên file.

`DataImportService::uploadAndPreview` gọi `readWorkbook()` và kiểm checksum trước khi đối chiếu intent `business`, khiến file Transfer sai checksum hiển thị lỗi Transfer trước thông báo contract mismatch. `readWorkbook` không ghi Product; nếu exception trong giai đoạn này, code xóa bản copy upload tạm và không tạo Import Job. Chưa có evidence riêng của request thực tế để kết luận không có mutation từ thao tác khác đồng thời.

## Fact Check

Tại thời điểm đọc, `btu_per_m2` có effective `WARN`, nguồn `DEFAULT` cho cả Blog và Product, `configured=false`, version `fact-v1:a10f0b6e7cbdc1a3cd5410d7c1927514707432d94282af3a0fa4c524d87aabc3`. Đây là snapshot runtime đọc hiện tại, không chứng minh lần lưu trước đã được gửi hay worker cũ đã reload. `FactCheckPolicies::effective` dùng module `blog` khi đang hiển thị Global nên module default của Blog có thể làm nhãn Global gây hiểu nhầm với rule có default khác theo module. Quy trình persistence/UI cần được kiểm tra tiếp trên database test riêng.

## Tạm dừng theo yêu cầu bảo toàn dữ liệu

Tình trạng bảng Product rỗng so với lịch sử thành công là bất thường chưa giải thích. Theo chỉ thị P0 “Nếu nghi ngờ dữ liệu bị thay đổi, dừng mutation và lập báo cáo forensic”, đợt này chỉ chạy truy vấn đọc và phân tích workbook. Không import, restore, seed, migrate hoặc sửa dữ liệu Local/Live. Chưa thực hiện UI redesign, test ghi, hoặc release. Đề nghị xác minh database Local đang kết nối có phải dữ liệu mong đợi, đối chiếu backup/log và lịch sử vận hành trước khi tiếp tục thao tác ghi. Không tự khôi phục.

## Tiếp tục theo chỉ thị người dùng ngày 07-12

Code đã thay đổi để kiểm tra metadata sheet theo mục đích trước khi xác thực nội dung: Business Edit nhận thông báo sai hợp đồng với Transfer/Restore; chọn Transfer vẫn kiểm checksum đầy đủ. Chế độ create thông báo Product đã tồn tại và yêu cầu chọn mode khác; không đổi mode tự động. Test XLSX đổi tên/giá và giữ kỹ thuật, Transfer bị sửa, sai contract, create-only đạt trên database test.

Fact Check Global hiện dùng đúng default Global thay vì giả lập scope Blog; module-specific default vẫn giữ ở module. UI chuyển thành bảng tìm kiếm/lọc theo nhóm, mode và mandatory. Lưu/reload Global và override Blog cùng fixture được thử qua Playwright. UI vẫn chưa có modal chỉnh rule, bulk edit hoặc filter inherited/overridden; báo PARTIAL. Cần thêm thông tin actor/time theo từng rule và kiểm thử tất cả consumers/worker thật trước certification.

Kết quả ngày 07-12: SQLite 25 tests/136 assertions PASS; MySQL Product 55/267 và Fact Check 55/250 PASS, cả hai báo `source_unchanged=true`; Playwright Fact Policies + Product export 2/2 PASS; policy search và viewport 375/768/1024/1440/1920 PASS Chromium; Vite build, Blade cache, diff check PASS. Đếm Product Local sau kiểm thử vẫn 0 active / 0 deleted / 0 raw. Chưa có full regression mới sau các sửa đổi cuối, cross-browser, job provider thật hoặc xác nhận worker dùng policy mới. Database Local vẫn cần điều tra/khôi phục theo quy trình riêng; không tự khôi phục.
