# HVAC Product Bundle Builder — Audit và triển khai

## EXISTING_ARCHITECTURE

- Product Edit đi qua `ProductResource` và `ProductForm`. Header actions được khai báo tại [EditProduct.php:139](../../app/Filament/Resources/Products/Pages/EditProduct.php#L139). Trước thay đổi, action `HvacProductActions` cùng một menu với bảy trục taxonomy, nguồn tài liệu, evidence claim, system, bundle và inventory.
- Backend đã có thể tái sử dụng `HvacTaxonomy`, `HvacCatalogue`, `HvacEvidence`, `HvacOffers`, `HvacProductView`, `HvacExchange` và `HvacExchangeApply`. Bundle lưu tại `hvac_bundles` và `hvac_bundle_items`. Compatibility nằm ở `hvac_product_compatibilities`. Evidence nằm ở `hvac_technical_evidence` và `hvac_fact_evidence`. [Schema graph](../../database/migrations/2026_12_16_010000_create_hvac_catalogue_graph.php#L11)
- Pricing mode đã có trong bundle gồm giá bộ riêng, cộng giá thành phần, giá khuyến mại và liên hệ báo giá. [Pricing migration](../../database/migrations/2026_12_19_090000_add_pricing_mode_to_hvac_bundles.php#L9) · [Pricing logic](../../app/Services/Catalogue/HvacOffers.php#L243)
- Product detail dùng `HvacProductView` và `hvac-configuration.blade.php` để hiện bundle, thành phần, role, giá, tồn, VAT và evidence. [ProductController.php:92](../../app/Http/Controllers/ProductController.php#L92) · [View](../../resources/views/components/product/hvac-configuration.blade.php)
- Import/export đã có exchange contract riêng với checksum và identity check. [HvacExchange.php](../../app/Services/Catalogue/HvacExchange.php) · [HvacExchangeApply.php](../../app/Services/Catalogue/HvacExchangeApply.php)

## UNNECESSARY_ADMIN_COMPLEXITY

Product #739 có SKU `FCC140AV1V-RC140AGY1V`, category `dieu-hoa-am-tran-cassette`, model `FCC140AV1V/RC140AGY1V`, nhưng lúc audit chưa có taxonomy verified và chưa có bundle record. Admin trước đây phải mở action kỹ thuật và tự hiểu các enum family, kind, system, role, form factor, sell mode và market.

Action chính đã được chuyển thành `Bộ máy & phụ kiện`. Màn hình chính dùng các lựa chọn tiếng Việt gồm loại máy, hình thức bán, vai trò khi bán riêng, thành phần, số lượng, phạm vi bán và cách tính giá. Các thao tác evidence giữ nguyên trong cùng action group với nhãn `Nguồn & xác minh` hoặc `Nâng cao`. [HvacProductActions.php:23](../../app/Filament/Resources/Products/Schemas/HvacProductActions.php#L23)

## REUSED_SERVICES

Không tạo Bundle Engine thứ hai. Builder gọi trực tiếp `HvacTaxonomy::fromAdminChoices`, `HvacCatalogue::classify`, `HvacOffers::putBundle`, `HvacOffers::putDraftBundle`, `HvacOffers::availability`, `HvacEvidence` và `PromotionPriceResolver`. [HvacTaxonomy.php:31](../../app/Services/Catalogue/HvacTaxonomy.php#L31) · [HvacOffers.php:29](../../app/Services/Catalogue/HvacOffers.php#L29)

## SIMPLIFIED_WORKFLOW

1. Admin mở Product Edit và chọn `Bộ máy & phụ kiện`.
2. Admin chọn loại máy bằng tiếng Việt. Hệ thống dựng taxonomy kỹ thuật tương ứng từ registry.
3. Admin chọn hình thức bán.
4. Admin chọn Product/SKU cho dàn lạnh, dàn nóng, panel, controller, receiver hoặc phụ kiện, rồi đặt quantity và phạm vi `Đã bao gồm`, `Bắt buộc mua riêng`, `Tùy chọn`.
5. Picker tìm theo SKU, model và tên. Mục đã xác minh được ưu tiên. Mục chưa xác minh hiển thị trạng thái cần xác minh.
6. Admin chọn pricing mode. Giá bộ riêng, cộng thành phần, giá khuyến mại và liên hệ báo giá được lưu riêng.
7. Nếu Product hoặc thành phần thiếu evidence, cấu hình được lưu vào bảng bundle hiện tại với `verification_status=CANDIDATE`. Cấu hình candidate hiển thị chờ xác minh và không được public như bundle hợp lệ.
8. Khi taxonomy và quan hệ đã được duyệt, backend tiếp tục dùng `putBundle` để lưu `VERIFIED`.

## PRODUCT_CLASSIFICATION

`HvacTaxonomy::fromAdminChoices()` ánh xạ các lựa chọn dễ hiểu sang enum schema. Cassette ánh xạ tới `form_factor=cassette`, treo tường tới `wall_mounted`, giấu trần tới `ducted`, tủ đứng tới `floor_standing`, VRV/VRF tới `system_family=vrf`. Sell mode quyết định kind `set`, `system` hoặc `equipment`. [HvacTaxonomy.php:31](../../app/Services/Catalogue/HvacTaxonomy.php#L31)

Taxonomy verified không bị ghi đè. Taxonomy thiếu hoặc candidate được cập nhật với `legacy_basis=admin_bundle_builder`. Product raw không bị fill hoặc save trong quá trình này.

## COMPONENT_PICKER

Picker chính cho bundle dùng query active Product theo SKU, model hoặc name và hiển thị `SKU · model`. Product chưa verified vẫn có thể đưa vào candidate để admin lập cấu hình, nhưng candidate không được xem là compatibility hợp lệ. Status được hiển thị ngay dưới mỗi dòng component. [HvacProductActions.php:288](../../app/Filament/Resources/Products/Schemas/HvacProductActions.php#L288)

Đã thêm thao tác `Tạo nhanh phụ kiện`. SKU duplicate bị từ chối. Product mới giữ brand/category hiện tại làm ngữ cảnh, được tạo ở trạng thái active và taxonomy candidate với role phụ kiện. [HvacProductActions.php:205](../../app/Filament/Resources/Products/Schemas/HvacProductActions.php#L205)

## BUNDLE_PRICING

`FIXED_SET_PRICE`, `SUM_COMPONENT_PRICES`, `PROMOTIONAL_SET_PRICE` và `QUOTE_ONLY` dùng logic hiện có của `HvacOffers`. Giá thành phần chỉ được cộng khi chọn mode cộng thành phần. Giá bộ riêng và giá khuyến mại lấy từ Product offer. VAT lấy qua `PromotionPriceResolver`. Candidate bundle không phát giá public. [HvacOffers.php:243](../../app/Services/Catalogue/HvacOffers.php#L243)

## COMPATIBILITY_VALIDATION

Bundle verified tiếp tục yêu cầu taxonomy verified, main product hợp lệ và compatibility evidence đúng model, quan hệ và requiredness. Bundle candidate chỉ lưu cấu hình tham chiếu trong các bảng đã có, với trạng thái rõ ràng. Product detail hiện cấu hình candidate bằng dòng `Cấu hình bộ đang chờ xác minh`. [HvacOffers.php:29](../../app/Services/Catalogue/HvacOffers.php#L29) · [HvacOffers.php:80](../../app/Services/Catalogue/HvacOffers.php#L80)

## CATALOGUE_EVIDENCE

Các action đăng ký, duyệt, ghi claim và thu hồi evidence vẫn giữ quyền `catalogue_dossier.review`. Builder không bypass evidence. Candidate status không được dùng để thỏa mãn `verifiedTaxonomy()`. [HvacProductActions.php:40](../../app/Filament/Resources/Products/Schemas/HvacProductActions.php#L40) · [HvacCatalogue.php:41](../../app/Services/Catalogue/HvacCatalogue.php#L41)

## FRONTEND

Product detail giữ nguyên layout cũ với Product chưa cấu hình. Khi có bundle candidate hoặc verified, component hiện thành phần, role, quantity, giá lẻ, tồn, VAT, giá bộ, liên kết Product và link evidence. Quote snapshot lấy từ `HvacOffers`, nên không tự suy đoán panel, remote hoặc outdoor từ dấu `/` trong model. [Product view](../../app/Services/Catalogue/HvacProductView.php) · [Bundle component](../../resources/views/components/product/hvac-configuration.blade.php)

## IMPORT_EXPORT

Không thay đổi Product Transfer V2 hoặc Business Edit. HVAC exchange hiện có thể bao gồm Bundle, Bundle Items, evidence và pricing mode. Candidate bundle giữ checksum và identity rules của exchange. [HvacExchange.php](../../app/Services/Catalogue/HvacExchange.php#L40) · [HvacExchangeApply.php](../../app/Services/Catalogue/HvacExchangeApply.php#L17)

## DATA_PRESERVATION

Product #739 được đọc read-only trong audit. Kết quả là Product ID 739, SKU và model hiện hữu, giá trống, category Cassette, không có taxonomy verified và không có bundle. Test builder so sánh `getRawOriginal()` trước và sau, rồi xác nhận Product không đổi. Chỉ các bảng taxonomy và bundle candidate nhận dữ liệu mới. [Test](../../tests/Feature/HvacCatalogueWorkflowTest.php#L391)

## TEST_RESULTS

- PHP syntax và `git diff --check` đạt.
- `HvacCatalogueWorkflowTest` đạt 13/13 với 146 assertions sau khi thêm builder candidate.
- Test xác nhận Product Edit hiển thị action builder ngay cả khi Product chưa có taxonomy, tạo candidate bundle, không đổi Product raw và vẫn tách quyền review evidence.
- Các ca trước đó vẫn bao phủ bundle price, VAT, quantity, partial inventory, quote snapshot, accessory compatibility, cassette panel, wired/wireless remote, receiver, VRF system, import/export và public detail.

## FILES_CHANGED

- `app/Filament/Resources/Products/Schemas/HvacProductActions.php`
- `app/Services/Catalogue/HvacTaxonomy.php`
- `app/Services/Catalogue/HvacOffers.php`
- `database/migrations/2026_12_19_100000_add_verification_status_to_hvac_bundles.php`
- `tests/Feature/HvacCatalogueWorkflowTest.php`
- `docs/audits/hvac-bundle-builder-2026-12-19.md`

## RELEASE_READINESS

PARTIAL. Local implementation and focused tests pass. Migration `2026_12_19_100000_add_verification_status_to_hvac_bundles.php` must run before the updated code. Product #739 has not been converted or modified by this work. Its builder configuration remains absent until an admin saves it. No Production deploy, credential change, or destructive database operation was performed.
