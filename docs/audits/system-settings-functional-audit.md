# Audit hệ thống và phụ thuộc Settings — 05-12-2026

Chỉ mục vùng mã system-module-inventory.md sinh từ 1.095 file, 74 vùng đường dẫn. Đây là khám phá tĩnh, không phải danh sách nghiệp vụ hoàn chỉnh. Mỗi vùng chưa trace đủ 12 khía cạnh giữ NOT_AUDITED; không báo toàn hệ thống PASS.

| Vùng / concern | Bằng chứng đã xem | Trạng thái |
|---|---|---|
| Settings/cache | SettingService, SiteSetting, ManageSiteSettings, resource ẩn; fallback và update trực tiếp đã sửa | PARTIAL: dynamic callers, types, errors cần trace |
| Hero/Product/Brand upload | HeroSlideForm, ProductForm, BrandForm, UploadSettingService | PARTIAL: các upload khác và browser edit chưa đủ |
| Product review | ProductInteractionController, review-section, admin Review; UI legacy đánh dấu chỉ đọc | PARTIAL: error/cleanup upload chưa kiểm thử |
| Dealer/content/icons | DealerResource 4096 KB, HomeBenefitItem/QuoteCommitment 512 KB | NEEDS_RUNTIME_VERIFICATION: chính sách riêng chưa rõ |
| SEO | SeoSettingsRuntimeTest robots/sitemap PASS | PARTIAL: precedence entity chưa trace hết |
| AI | AIQueueHealth/provider/guard và full PHPUnit | PARTIAL: multi-worker/providers chưa xác minh |
| Import/export | DataImportService, SpreadsheetFileGuard, import-export config có cap riêng | PARTIAL: chưa trace mọi job/format |
| Media/R2 | MediaDiskService, R2ConnectionService, SyncR2MediaJob; fixture regression PASS | PARTIAL: chưa kiểm tra PUT/GET/CDN thật |
| Queue/scheduler | AppServiceProvider boot cấu hình Livewire/R2; workers dài hạn có state riêng | NOT_VERIFIED trên worker thật |
| Quyền | ManageSiteSettings settings.view/edit; resource Settings permission map | PARTIAL: chưa xác minh mọi action/API |

Chạy python scripts/audit_settings_inventory.py tạo lại hai chỉ mục; scanner không đọc .env/DB. Để kết luận hoàn tất cần inventory key động/writer/consumer, effective values, 12 khía cạnh từng entrypoint, MySQL integration cô lập, worker, web/proxy runtime, browser còn thiếu và xử lý P0/P1 phát hiện thêm. Không dùng số match tĩnh làm coverage. Tổng thể PARTIAL, chưa đủ điều kiện release.
