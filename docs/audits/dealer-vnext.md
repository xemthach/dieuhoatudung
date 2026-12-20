# Dealer Module vNEXT — baseline và implementation report

**Cập nhật review RC:** xem [release report v1.33.25-rc.1](../release/v1.33.25-rc.1.md) để lấy kết quả mới nhất. Các số liệu bên dưới là mốc khảo sát trước review; RC đã bổ sung field-key UI, reauthorization worker, approved-payload hash, legacy geography/explicit clear, routing UI, draft edit/reject, Redirect 301 và browser Dealer AI. Không dùng số liệu cũ để chứng nhận Live.

Ngày: 06-12-2026. Baseline code `main`/v1.33.24 tại SHA `2bfac49e530d3abef5856665b1bbf54776840b71`; working tree đã có thay đổi Content Studio từ nhiệm vụ trước và được giữ nguyên. Không có thay đổi Production.

## DEALER_BASELINE_REPORT

`dealers` được tạo tại `database/migrations/2026_11_19_000001_create_dealer_directory.php`. Identity gồm `id`, `code` unique, `name`, `slug` unique. Contact gồm phone/hotline/email/website. Address gồm `address_line`, current/legacy geography FKs, coordinates và map URLs. Content gồm `short_description`, `description`; SEO gồm `seo_title`, `seo_description`, `is_indexable`; media gồm logo/cover; publishing gồm active/featured/verified/review flags/sort order. Quan hệ thực tế: `brands`, `categories`, `services`, `reviews` trong `app/Models/Dealer.php`.

`DealerResource` (`app/Filament/Resources/Dealers/DealerResource.php`) đã có tabs Thông tin, Địa chỉ, Bản đồ, Brand/Category, Service, Reviews, SEO; backend `DealerValidation` kiểm tra email, URL, cặp tọa độ và hierarchy geography. `Dealer` saving hook dùng `SlugGeneratorService::unique`, tự cấp code ULID khi thiếu và bảo toàn slug khi tên đổi. Public routes/SEO nằm trong `app/Http/Controllers/DealerController.php`.

Trước thay đổi, `ModuleRegistry` chỉ có Product/Lead/Quote/BTU nên DataTransfer Center không hiển thị Dealer. Dealer không có AI draft action; `AdminContentAutomation` chỉ được gắn cho Brand/ProductCategory/Promotion. Global AI Gateway và `AiContentJob` đã tồn tại, vì vậy Dealer dùng lại các authority này.

## IMPORT_EXPORT_ARCHITECTURE

Đã thêm Dealer vào `ModuleRegistry` và dùng `DataExportService`, `DataImportService`, `DataImportJob`, receipts, preview, checksum file và queue/transaction hiện có. Không tạo service Import/Export thứ hai. `DealerDataContract` là field authority chung cho export/template/import:

- identity/contact/address/content/SEO/publishing/media và relation slugs;
- geography resolve theo code trước, slug sau, đúng `scheme=current`, `dataset_version` và parent;
- relations resolve theo slug trong Brand/ProductCategory/DealerService; không tạo quan hệ còn thiếu;
- absent column giữ field/quan hệ cũ; `__NULL__` mới clear scalar; relation column có mặt nhưng rỗng mới clear quan hệ;
- stable matching là `code` hoặc `slug`, không dùng auto-increment ID.

`DealerImportHandler` (`app/Services/DataTransfer/Modules/DealerImportHandler.php`) thực hiện validate dòng, create/update/upsert trong transaction, chống ghi đè Create khi code/slug đã tồn tại, normalize boolean/numeric, map geography và sync quan hệ. DataExport virtual fields (province/ward code/slug, relation slugs) được xử lý ở `DealerDataContract` và filter quan hệ được chuyển thành `whereHas`; không phát sinh SQL tay ngoài Eloquent query builder.

`DealerTemplateService` tạo XLSX với sheet `Dealers` và `Instructions`, CSV UTF-8 BOM, JSON contract `DEALER_DATA_EDIT_V1` với rows lồng và hướng dẫn. `DataImportService` nhận wrapper JSON hoặc list object, kiểm tra version nếu contract được khai báo, rồi chạy preview/validation/confirm chung. Error report từng dòng được giữ ở `DataImportJob`; file import checksum vẫn được kiểm tra trước execute.

## AUTO_SLUG

Slug có implementation ở `Dealer::booted()` và `SlugGeneratorService`. RC tái sử dụng bảng Redirect đã tồn tại: DealerSlugService lưu slug edit và 301 từ URL công khai cũ trong cùng transaction. Slug lịch sử được giữ chỗ, collision bị từ chối. Đổi tên không tự đổi URL; import từ chối đổi slug công khai, cập nhật theo code vẫn đúng. Test HTTP 301 và blank/absent slug được bổ sung.

## AI_GATEWAY_INTEGRATION / AI_DRAFT / AI_REVIEW / AI_APPLY / AI_AUDIT

`DealerAiWorkflowService` dùng `AIManager`, `AiProvider`/capability registry, `AiContentJob`, `AITechnicalLogger` và queue `ai_governed`. Không có API key/model riêng. Context gồm identity, address/geography, contact, current content/SEO, brands/categories/services. Modes/templates/tones nằm trong `config/ai-dealer.php` có version.

Luồng: Generate → queued job → draft → Review → Apply selected fields. Apply lock row, kiểm tra `context_hash`, permission `dealer.edit` + `ai_content_job.view`, chỉ ghi field được chọn và không đụng code/slug/quan hệ/geography. Nếu Dealer đổi sau Generate, Apply trả `DEALER_AI_DRAFT_STALE`. Local governed fallback dùng nội bộ dealer khi không có provider; đây là nội dung biên tập trung lập, không phải chứng cứ bên ngoài.

Web Research hiện `PARTIAL/NOT_CONFIGURED`: UI ghi `NOT_CONFIGURED_OPTIONAL` và nội dung internal-data vẫn chạy; chưa có search adapter hợp lệ trong repository nên không scrape/call provider giả. Không tuyên bố verified external facts. Các claim chính hãng/độc quyền/tốt nhất/bảo hành chính hãng đều bị từ chối trong `DealerAiWorkflowService`.

## TEST EVIDENCE

- `DealerVNextTest`: **5 passed / 43 assertions**. Kiểm tra templates, XLSX/CSV/JSON round-trip, stable code + relation/geography, absent-field preservation, unknown relation rejection, AI draft/review/apply/stale/idempotency, unauthorized action.
- `DealerModuleTest` + `DealerVNextTest`: **48 passed / 358 assertions**. Existing public directory, SEO, geography, review moderation, permissions và regression Dealer vẫn đạt.
- `ContentStudioTest`: **18 passed / 88 assertions** sau Dealer thay đổi; không ảnh hưởng Content Studio.
- MySQL disposable sau Dealer: **111 tests / 454 assertions PASS**, source Local unchanged. Full PHPUnit sau Dealer: **861 passed, 1 skipped, 5.108 assertions PASS**.
- Browser Dealer fixture `tests/browser/dealer-fixture.php`: **7/7 passed** gồm admin/geography/review, SEO/map, nearby, homepage và mobile fallback. Browser round-trip Import/Export và AI modal riêng chưa tự động hóa: `BROWSER_DEALER_IMPORT_AI_VNEXT=NOT_VERIFIED`.

## FINAL STATUS MATRIX

| Hạng mục | Trạng thái | Bằng chứng |
|---|---|---|
| DEALER_BASELINE | PASS | Model/migration/Resource/Controller đã trace |
| DEALER_SCHEMA | PASS | Migration + model relationships |
| IMPORT_EXPORT_ARCHITECTURE | PASS | ModuleRegistry + shared DataTransfer + Dealer contract |
| XLSX_IMPORT_EXPORT | PASS | DealerVNextTest round-trip |
| CSV_IMPORT_EXPORT | PASS | DealerVNextTest round-trip |
| JSON_IMPORT_EXPORT | PASS | Wrapper contract + round-trip test |
| TEMPLATE_DOWNLOAD | PASS | DealerTemplateService + test |
| AUTO_SLUG | PASS | Existing model hook + existing Dealer tests |
| URL_HISTORY_301 | PASS Local | DealerSlugService dùng Redirect hiện có, HTTP 301 regression |
| SEO_INTEGRATION | PASS | Existing Dealer fields/controller + AI selected SEO fields |
| AI_GATEWAY_INTEGRATION | PASS | DealerAiWorkflowService dùng AIManager/AiProvider |
| AI_SHORT_INTRO / FULL_INTRO | PASS Local | Draft fallback + workflow test |
| AI_SEO_TITLE / DESCRIPTION | PASS Local | Selected fields + apply boundary |
| AI_PROMPT_TEMPLATES | PASS Local | Versioned config/validation |
| AI_MODEL_ROUTING | PARTIAL | RC có AUTO/preferred/manual và cost ceiling; provider thật chưa được gọi |
| WEB_RESEARCH | NOT_VERIFIED | Optional status only; no configured search adapter |
| AI_DRAFT / REVIEW / APPLY / AUDIT | PASS Local | AiContentJob, lock/stale/audit tests |
| GLOBAL_SETTINGS_PARITY | PARTIAL | Shared queue/provider/media settings; Dealer-specific budget/research UI chưa có |
| MYSQL_INTEGRATION | PASS | Disposable MySQL 111/454, source unchanged |
| BROWSER_E2E | PARTIAL | Existing Dealer browser 7/7 PASS; Import/Export + AI modal browser chưa có |
| FULL_REGRESSION | PASS | Full PHPUnit 861/1 skipped/5108 assertions; build/view/composer/diff checks PASS |
| DATA_PRESERVATION | PASS Local | Absent field/relations + stale tests |
| RELEASE_READINESS | NO | Browser VNext, full rerun and review remain |
