# AI Product bulk và Import Governance — kiểm toán Local 2026-12-06

## Nguyên nhân có bằng chứng

| Vấn đề | Nguồn | Kết luận |
| --- | --- | --- |
| Modal Duyệt hiện draft APPROVED | `ProductsTable::bulkProductSelection` | Options lấy toàn bộ preflight, chỉ `default` lọc `ready_to_approve`; vì vậy người dùng vẫn chọn được draft không đủ điều kiện. Backend `ProductAiBulkWorkflowService::eligibility` bỏ qua mục đó, nhưng UI gây hiểu sai. |
| Form thiếu `product_ids` | `ProductsTable::runAiBulkWorkflow` | Fallback sang toàn bộ `$recordIds`; đã bỏ fallback. |
| Modal Apply hiện cả draft stale/hard-block | `ProductsTable::bulkApplyForm` | Chỉ giá trị mặc định được lọc; options chưa lọc `ready_to_apply`. |
| Badge “Đã duyệt” | `AiContentStatusPresenter`, `ProductsTable::aiStatusView` | Trạng thái APPROVED_FOR_APPLY chưa ghi vào Product. Nhãn theo ngữ cảnh Product hiện ghi “Đã duyệt · Chưa áp dụng”. |
| Switch Governance không có hiệu lực | `ImportGovernanceService::definitions`, tìm consumer trong `app/` | `product_transfer.detach_catalog_lineage`, `manual_product_import.technical_values`, `bulk.import.enabled`, `bulk.update.enabled`, `bulk.retry.enabled` chỉ có definition, không có consumer trong runtime hiện tại. UI hiện đánh dấu “Chưa áp dụng” và không cho Save. |

## Quyết định và phạm vi

`ProductAiBulkWorkflowService::preflight` là nguồn duy nhất phân loại `ready_to_approve`, `ready_to_review`, `ready_to_apply`, `regenerate_available`. Mỗi modal chỉ đưa những hàng đủ điều kiện vào checkbox. CheckboxList của Filament có Chọn tất cả / Bỏ chọn tất cả trong tập đủ điều kiện. Bản ghi không đủ điều kiện vẫn xuất hiện trong bảng preflight để giải thích số lượng.

Filament table hỗ trợ chọn trang hiện tại và toàn bộ kết quả theo filter. `runAiBulkWorkflow` nhận IDs đã chọn từ Collection của table, giao tập đó với checkbox trong modal, và ghi scope vào operation. `ProductAiBulkWorkflowService::createOperation` đóng băng IDs và filter snapshot. Chọn tất cả **đủ điều kiện** trong modal chỉ áp dụng trên tập Product đã chọn ở table. Không có hành động mặc định mở rộng sang Product chưa được chọn.

Form chứa proof mã hóa, gắn actor, action, thời hạn, state/draft/item và fingerprint nội dung/cảnh báo của từng mục đủ điều kiện. Khi xác nhận, backend kiểm tra proof, quyền, tập ID và preflight mới. Nếu tập chọn hoặc draft đổi, thao tác dừng trước khi tạo operation và yêu cầu mở lại modal. `ProductAiBulkWorkflowService` còn kiểm tra quyền, state, hash và apply manifest ở lớp mutation.

`ImportGovernancePage` hiện cho biết nguồn cấu hình, giá trị hiệu lực, phạm vi và phân biệt policy bắt buộc với policy chưa có consumer. Các policy hoạt động tiếp tục dùng `SettingService`; bật `product_transfer.allow_update` không vô hiệu hóa `product_transfer.enabled`, checksum, mapping catalogue hoặc authorization. `product_transfer.detect_catalog_lineage` không tồn tại trong registry; khóa lịch sử thực tế là `product_transfer.detach_catalog_lineage`, không được Transfer v2 sử dụng.

## Ma trận Action Product AI

| Entry point | Mục đích | Quyền | Điều kiện quyết định | Side effect |
| --- | --- | --- | --- | --- |
| Product table / Edit → Generate, Rewrite, SEO, FAQ, Tags, Merchant | Tạo job nội dung theo output | `product.ai_generate` | `ProductAiGenerationReadiness` | Queue job, chưa Apply Product |
| Product table → Kiểm tra trước nội dung | Xem preflight | `bulk_ai_view`/approve/apply | `ProductAiBulkWorkflowService::preflight` | Read-only |
| Product table / Edit → Duyệt | Duyệt draft | `bulk_ai_approve` | `ready_to_approve` và `AIProductDraftApplyService::approve` | Draft approval + audit, chưa ghi Product |
| Product table → Từ chối/Loại bỏ | Đóng draft review | `bulk_ai_approve` | `ready_to_review` | Draft + audit |
| Product table → Áp dụng | Ghi nội dung đã duyệt | `bulk_ai_apply` | `ready_to_apply`, context/hash, confirmation, apply manifest | Chỉ content allowlist trên Product + audit |
| Product table → Tạo lại | Dispatch job mới | `product.ai_generate` | `regenerate_available`, worker/provider, policy | Queue job mới; lịch sử cũ giữ nguyên |
| AI Queue / Jobs | Theo dõi, retry, recovery | quyền vận hành tương ứng | Job lifecycle | Job/audit, không thay thế Approve/Apply |

Các nút Generate theo capability vẫn có cùng backend preflight và queue nhưng khác output/prompt; chúng không phải lệnh Approve/Apply. Header “AI theo trang/bộ lọc” là scope độc lập; nhóm Bulk “AI cho sản phẩm đã chọn” chỉ nhận checkbox. Các action tạo có nhãn tiếng Việt và cùng nhóm với Review/Approve/Apply để dễ tìm. Bulk modal có nhãn thao tác riêng và chỉ hiển thị checkbox của action tương ứng.

## Kiểm chứng và giới hạn

- PHPUnit: `ProductAiBulkWorkflowTest`, `ImportGovernanceTest` kiểm tra options theo action, không fallback all, draft đổi sau preflight, nhãn Product và policy không có consumer.
- Playwright trên SQLite cô lập sau fingerprint đạt 6/6. Lượt trước có một lần duyệt draft có cảnh báo không hoàn tất; kịch bản lỗi chạy lại độc lập đạt 1/1. Nguyên nhân không ổn định chưa xác định, cần tiếp tục theo dõi.
- Không có thao tác Apply trên Production. Không có thay đổi schema, catalogue, media hoặc thông số kỹ thuật trong phần sửa Bulk này.
- Browser Chromium đã kiểm tra modal Apply tại 375/768/1024/1440/1920 px và Chọn tất cả/Bỏ chọn tất cả. Tập 50 Product (42 APPROVED, 8 không draft) được kiểm chứng qua Livewire form trên SQLite cô lập. Browser E2E chọn đủ 287 Product theo filter qua nhiều trang, preflight hiển thị đúng 287 và không thực hiện mutation; truy vấn cũng được test không lẫn Product ngoài filter. Cross-browser là **NOT_VERIFIED** vì môi trường hiện chỉ có Chromium.
