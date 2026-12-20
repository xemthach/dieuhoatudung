<?php

namespace App\Filament\Pages;

use App\Models\SiteSetting;
use App\Services\Media\MediaDiskService;
use App\Services\Media\R2ConnectionService;
use App\Services\Settings\SettingService;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class ManageSiteSettings extends Page
{
    use InteractsWithSchemas;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('settings.view') ?? false;
    }

    public static function getNavigationIcon(): ?string { return 'heroicon-o-cog-6-tooth'; }
    public static function getNavigationLabel(): string { return 'Cài đặt website'; }
    public static function getNavigationGroup(): ?string { return 'Hệ thống'; }
    protected static ?int $navigationSort = 7;
    protected static ?string $slug = 'manage-settings';
    protected string $view = 'filament.pages.manage-site-settings';

    public ?array $data = [];

    #[\Livewire\Attributes\Locked]
    public ?string $savedStatus = null;


    /** Encrypted keys: keep existing value when the form is saved with an empty value. */
    protected const ENCRYPTED_KEYS = [
        'r2_storage__r2_access_key_id',
        'r2_storage__r2_secret_access_key',
        'mail__mail_password',
        'mail__brevo_api_key',
        'mail__testmail_api_key',
        'mail__mailgun_api_key',
        'mail__sendgrid_api_key',
    ];

    /** FileUpload fields — must be stored as arrays for Livewire synthesizer compatibility */
    protected const FILE_UPLOAD_KEYS = [
        'branding__logo_image',
        'branding__logo_dark_image',
        'branding__logo_mobile_image',
        'branding__favicon',
        'branding__apple_touch_icon',
        'product_detail__default_product_image',
    ];

    public function mount(): void
    {
        $allSettings = SiteSetting::all();
        $formatted = [];

        foreach ($allSettings as $s) {
            $formKey = $s->group . '__' . $s->key;

            // Encrypted fields: show empty to avoid revealing ciphertext
            if ($s->is_encrypted || in_array($formKey, self::ENCRYPTED_KEYS, true)) {
                if (in_array($formKey, ['r2_storage__r2_access_key_id', 'r2_storage__r2_secret_access_key'], true)) {
                    continue;
                }
                $formatted[$formKey] = '';
                continue;
            }

            // Boolean type: cast '0'/'1' string to actual PHP bool
            // so that Filament Toggle displays the correct ON/OFF state.
            // Without this, string '0' is treated as truthy by Toggle.
            if ($s->type === 'boolean') {
                $formatted[$formKey] = filter_var($s->value, FILTER_VALIDATE_BOOLEAN);
                continue;
            }

            if ($s->type === 'json') {
                $jsonValue = json_decode((string) $s->value, true) ?: [];
                if ($s->group === 'navigation' && in_array($s->key, ['header_primary', 'header_top', 'footer_products'], true)) {
                    $jsonValue = array_map(static function (array $item): array {
                        $item['is_active'] ??= true;
                        $item['open_new_tab'] ??= false;
                        $item['link_type'] = $item['type'] ?? 'route';
                        unset($item['type']);
                        return $item;
                    }, $jsonValue);
                }
                $formatted[$formKey] = $jsonValue;
                continue;
            }

            // Legacy social-link defaults used '#' as a placeholder. These
            // fields now have URL validation, so keep placeholder data out of
            // the form state where it would block saving every setting.
            $formatted[$formKey] = $s->group === 'contact'
                && in_array($s->key, ['facebook_link', 'youtube_link', 'tiktok_link'], true)
                && trim((string) $s->value) === '#'
                    ? ''
                    : $s->value;
        }

        foreach (['CONTENT_TOO_SHORT', 'MISSING_H2_H3', 'MISSING_SEO', 'MISSING_MERCHANT', 'MISSING_FAQ'] as $guardKey) {
            $formatted['ai_guard_policy__'.$guardKey] ??= 'WARN';
        }
        foreach ([
            'r2_storage__r2_sync_enabled' => false,
            'r2_storage__r2_sync_replace_urls_enabled' => false,
            'r2_storage__r2_sync_delete_local_after_upload' => false,
            'r2_storage__r2_old_base_urls' => '',
            'site__product_scope' => 'all_products',
            'site__product_cta_type' => 'auto',
            'site__consultation_cta_type' => 'auto',
            'cta__mobile_bar_call_enabled' => true,
            'cta__mobile_bar_zalo_enabled' => true,
            'cta__mobile_bar_quote_enabled' => true,
            'display__homepage_dealers_show_address' => true,
            'display__homepage_dealers_show_contact' => true,
        ] as $key => $default) {
            $formatted[$key] ??= $default;
        }

        $formatted['display__homepage_section_order'] = app(\App\Services\Navigation\HomepageLayout::class)->rows();

        // FileUpload fields require array state for Livewire's deep-set path
        // (e.g. data.branding__logo_image.{uuid}). A plain string causes
        // "No synthesizer found for key" because Livewire treats the string
        // as a synthesizer key during recursive property hydration.
        foreach (self::FILE_UPLOAD_KEYS as $fileKey) {
            $current = $formatted[$fileKey] ?? null;

            // Sanitize corrupted values: '{}', '[]', empty arrays/objects
            // that were saved when the save method bypassed schema dehydration
            if (in_array($current, ['{}', '[]', null, ''], true)) {
                $formatted[$fileKey] = [];
                continue;
            }

            // Valid file path string → wrap in array for Filament
            $formatted[$fileKey] = is_string($current) ? [$current] : [];
        }

        foreach (['header_primary', 'header_top', 'footer_products'] as $location) {
            $formatted['navigation__'.$location] ??= array_map(static function (array $item): array {
                $item['is_active'] ??= true;
                $item['open_new_tab'] ??= false;
                $item['link_type'] = $item['type'];
                unset($item['type'], $item['url']);
                return $item;
            }, app(\App\Services\Navigation\PublicNavigationResolver::class)->items($location));
        }

        $this->data = $formatted;
    }


    public function settingsSchema(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('Settings')->contained(false)->tabs([

                    /* ── Tab 0: Branding / Logo ── */
                    Tabs\Tab::make('Branding')->icon('heroicon-o-paint-brush')->schema([
                        \Filament\Schemas\Components\Section::make('Site Identity')
                            ->description('Tên, tên viết tắt, slogan — nguồn cấu hình duy nhất cho toàn site.')
                            ->schema([
                                TextInput::make('general__site_name')->label('Tên website')
                                    ->helperText('Hiển thị header, title, schema, email, OG'),
                                TextInput::make('general__site_short_name')->label('Tên viết tắt')
                                    ->helperText('Dùng cho mobile, PWA manifest'),
                                TextInput::make('general__site_slogan')->label('Slogan')
                                    ->helperText('Hiển thị footer, meta description fallback'),
                                TextInput::make('general__company_name')->label('Tên công ty')
                                    ->helperText('Schema Organization, footer copyright'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('Logo')
                            ->description('Upload logo và chọn cách hiển thị.')
                            ->schema([
                                Select::make('branding__logo_display_mode')->label('Chế độ hiển thị logo')
                                    ->options([
                                        'logo_text' => 'Logo + Text',
                                        'logo_only' => 'Chỉ Logo',
                                        'text_only' => 'Chỉ Text',
                                    ])
                                    ->default('logo_text')
                                    ->helperText('Áp dụng toàn site. Header/Footer có thể override riêng.'),
                                FileUpload::make('branding__logo_image')->label('Logo chính')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->visibility('public')
                                    ->directory('branding')
                                    ->image()
                                    ->maxSize(2048)
                                    ->acceptedFileTypes(['image/png', 'image/svg+xml', 'image/webp']),
                                FileUpload::make('branding__logo_dark_image')->label('Logo dark/footer')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->visibility('public')
                                    ->directory('branding')
                                    ->image()
                                    ->maxSize(2048)
                                    ->helperText('Dùng trên nền tối (footer, dark mode)'),
                                FileUpload::make('branding__logo_mobile_image')->label('Logo mobile')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->visibility('public')
                                    ->directory('branding')
                                    ->image()
                                    ->maxSize(1024)
                                    ->helperText('Tùy chọn — nếu trống dùng logo chính'),
                                TextInput::make('branding__logo_alt_text')->label('Alt text logo')
                                    ->helperText('Nếu trống dùng tên website'),
                                TextInput::make('branding__logo_text')->label('Text logo (tùy chỉnh)')
                                    ->helperText('Nếu trống dùng tên website'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('Favicon & Icons')
                            ->schema([
                                FileUpload::make('branding__favicon')->label('Favicon')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->visibility('public')
                                    ->directory('branding')
                                    ->image()
                                    ->maxSize(512)
                                    ->helperText('PNG/ICO, 32x32 hoặc 48x48'),
                                FileUpload::make('branding__apple_touch_icon')->label('Apple Touch Icon')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->visibility('public')
                                    ->directory('branding')
                                    ->image()
                                    ->maxSize(512)
                                    ->helperText('PNG, 180x180'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('Kích thước & Màu sắc')
                            ->schema([
                                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                                    TextInput::make('branding__logo_width_desktop')->label('Chiều rộng desktop (px)')->numeric()->default(160),
                                    TextInput::make('branding__logo_width_mobile')->label('Chiều rộng mobile (px)')->numeric()->default(120),
                                    TextInput::make('branding__logo_height_max')->label('Chiều cao tối đa (px)')->numeric()->default(48),
                                ]),
                                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                                    TextInput::make('branding__brand_primary_color')->label('Primary Color')->placeholder('#1e40af'),
                                    TextInput::make('branding__brand_secondary_color')->label('Secondary Color')->placeholder('#0f766e'),
                                    TextInput::make('branding__brand_accent_color')->label('Accent Color')->placeholder('#f59e0b'),
                                ]),
                                TextInput::make('branding__logo_text_color')->label('Màu text logo')->placeholder('#1e293b'),
                            ])->collapsible()->collapsed(),

                        \Filament\Schemas\Components\Section::make('Header / Footer Override')
                            ->description('Override chế độ hiển thị logo cho từng khu vực.')
                            ->schema([
                                Select::make('branding__header_logo_mode')->label('Header logo mode')
                                    ->options([
                                        'auto' => 'Auto (theo global)',
                                        'logo_text' => 'Logo + Text',
                                        'logo_only' => 'Chỉ Logo',
                                        'text_only' => 'Chỉ Text',
                                    ])->default('auto'),
                                Select::make('branding__footer_logo_mode')->label('Footer logo mode')
                                    ->options([
                                        'auto' => 'Auto (theo global)',
                                        'logo_text' => 'Logo + Text',
                                        'logo_only' => 'Chỉ Logo',
                                        'text_only' => 'Chỉ Text',
                                    ])->default('auto'),
                                Toggle::make('branding__footer_show_slogan')->label('Hiện slogan ở footer')->default(true),
                                Toggle::make('branding__footer_show_company_name')->label('Hiện tên công ty ở footer')->default(true),
                                Toggle::make('branding__footer_show_contact')->label('Hiện thông tin liên hệ ở footer')->default(true),
                            ])->columns(2)->collapsible()->collapsed(),

                        \Filament\Schemas\Components\Section::make('Điều hướng public')
                            ->description('Một nguồn cấu hình dùng chung cho desktop/mobile. Category inactive hoặc route không hợp lệ sẽ không được render.')
                            ->schema([
                                $this->navigationRepeater('header_primary', 'Menu header chính'),
                                $this->navigationRepeater('header_top', 'Menu header trên'),
                                $this->navigationRepeater('footer_products', 'Liên kết sản phẩm ở footer'),
                            ])->collapsible()->collapsed(),
                    ]),

                    /* ── Tab 1: General ── */
                    Tabs\Tab::make('General')->icon('heroicon-o-building-office')->schema([
                        Textarea::make('general__company_address')->label('Địa chỉ công ty')->rows(2),
                        TextInput::make('general__company_tax_code')->label('Mã số thuế'),
                        TextInput::make('general__working_hours')->label('Giờ làm việc')
                            ->helperText('Hiển thị topbar header'),
                        \Filament\Schemas\Components\Section::make()
                            ->contained(false)
                            ->description('Tên website, slogan, logo → cấu hình tại tab Branding. Hotline, email, social links → tab Contact.')
                            ->schema([]),
                    ]),

                    /* ── Tab 2: Contact ── */
                    Tabs\Tab::make('Contact')->icon('heroicon-o-phone')->schema([
                        TextInput::make('contact__hotline')->label('Hotline'),
                        TextInput::make('contact__zalo_phone')->label('Số Zalo'),
                        TextInput::make('contact__zalo_link')->label('Link Zalo')->url(),
                        TextInput::make('contact__email')->label('Email liên hệ')->email(),
                        Textarea::make('contact__contact_address')->label('Địa chỉ liên hệ')->rows(2),
                        Textarea::make('contact__google_map_embed')->label('Google Map Embed HTML')->rows(3),
                        TextInput::make('contact__facebook_link')->label('Facebook')->url(),
                        TextInput::make('contact__youtube_link')->label('YouTube')->url(),
                        TextInput::make('contact__tiktok_link')->label('TikTok')->url(),
                    ]),

                    /* ── Tab 3: SEO ── */
                    Tabs\Tab::make('SEO')->icon('heroicon-o-magnifying-glass')->schema([
                        TextInput::make('seo__default_seo_title')->label('SEO Title mặc định'),
                        Textarea::make('seo__default_meta_description')->label('Meta Description mặc định')->rows(3),
                        Select::make('seo__default_robots')->label('Robots mặc định')->options([
                            'index,follow' => 'index,follow',
                            'noindex,follow' => 'noindex,follow',
                            'index,nofollow' => 'index,nofollow',
                            'noindex,nofollow'=> 'noindex,nofollow',
                        ]),
                        TextInput::make('seo__canonical_base_url')->label('Canonical Base URL'),
                        Toggle::make('seo__enable_schema')->label('Bật Schema JSON-LD'),
                        Toggle::make('seo__enable_breadcrumb_schema')->label('Bật Breadcrumb Schema'),
                        Toggle::make('seo__enable_faq_schema')->label('Bật FAQ Schema'),
                        Toggle::make('seo__enable_product_schema')->label('Bật Product Schema'),
                        Toggle::make('seo__enable_article_schema')->label('Bật Article Schema'),
                    ]),

                    /* ── Tab 4: Schema Organization ── */
                    Tabs\Tab::make('Schema Org')->icon('heroicon-o-rectangle-group')->schema([
                        TextInput::make('schema_organization__organization_name')->label('Tên tổ chức'),
                        TextInput::make('schema_organization__organization_url')->label('Website URL'),
                        TextInput::make('schema_organization__organization_phone')->label('Điện thoại'),
                        TextInput::make('schema_organization__organization_email')->label('Email')->email(),
                        Textarea::make('schema_organization__organization_address')->label('Địa chỉ')->rows(2),
                        Textarea::make('schema_organization__organization_same_as')->label('Social URLs (mỗi dòng 1 URL)')->rows(4)
                            ->helperText('Mỗi dòng một URL mạng xã hội'),
                    ]),

                    /* ── Tab 5: AI Content ── */
                    Tabs\Tab::make('AI Content')->icon('heroicon-o-cpu-chip')->schema([
                        \Filament\Schemas\Components\Section::make('Cấu hình AI Provider')
                            ->description('API Key, Model, Provider được quản lý tập trung tại trang AI Providers.')
                            ->schema([
                                \Filament\Schemas\Components\Actions::make([
                                    \Filament\Actions\Action::make('go_to_ai_providers')
                                        ->label('Quản lý AI Providers')
                                        ->color('primary')
                                        ->url('/admin/ai-providers'),
                                ]),
                            ]),
                        \Filament\Schemas\Components\Section::make('Tính năng AI cho Blog')
                            ->schema([
                                Select::make('ai__ai_default_language')->label('Ngôn ngữ mặc định')->options([
                                    'vi' => 'Tiếng Việt', 'en' => 'English',
                                ]),
                                Toggle::make('ai__ai_auto_tag_enabled')->label('Tự động gợi ý Tag'),
                                Toggle::make('ai__ai_auto_internal_link_enabled')->label('Tự động Internal Link'),
                                Toggle::make('ai__ai_auto_publish_enabled')
                                    ->label('Auto Publish (Nên TẮT)')
                                    ->helperText('NGUY HIỂM: Tự động publish bài AI chưa qua duyệt'),
                            ]),
                    ]),

                    /* ── Tab 6: Cloudflare R2 ── */
                    Tabs\Tab::make('AI Guard Policy')->icon('heroicon-o-shield-check')->schema([
                        \Filament\Schemas\Components\Section::make('Chính sách kiểm tra AI Product')
                            ->description('BLOCK dừng luồng; WARN vẫn tạo draft để duyệt; IGNORE không ảnh hưởng kết quả nhưng bằng chứng kỹ thuật vẫn được giữ.')
                            ->schema([
                                Select::make('ai_guard_policy__CONTENT_TOO_SHORT')->label('Nội dung ngắn hơn khuyến nghị')->options($this->guardModeOptions())->default('WARN')->required(),
                                Select::make('ai_guard_policy__MISSING_H2_H3')->label('Thiếu cấu trúc H2/H3')->options($this->guardModeOptions())->default('WARN')->required(),
                                Select::make('ai_guard_policy__MISSING_SEO')->label('Thiếu nội dung SEO')->options($this->guardModeOptions())->default('WARN')->required(),
                                Select::make('ai_guard_policy__MISSING_MERCHANT')->label('Thiếu nội dung Merchant')->options($this->guardModeOptions())->default('WARN')->required(),
                                Select::make('ai_guard_policy__MISSING_FAQ')->label('Thiếu FAQ')->options($this->guardModeOptions())->default('WARN')->required(),
                                TextInput::make('ai_guard_locked_fact')->label('Xung đột thông số kỹ thuật')->default('Bắt buộc — BLOCK')->disabled()->dehydrated(false),
                                TextInput::make('ai_guard_locked_integrity')->label('Quyền, stale target, duplicate và Apply integrity')->default('Bắt buộc — BLOCK')->disabled()->dehydrated(false),
                            ])->columns(2),
                    ]),

                    Tabs\Tab::make('R2 Storage')->icon('heroicon-o-cloud')->schema([
                        \Filament\Schemas\Components\Section::make('Trạng thái R2')
                            ->description('Bật/tắt Cloudflare R2 Storage cho toàn hệ thống. Khi TẮT, hệ thống dùng local disk.')
                            ->schema([
                                Toggle::make('r2_storage__r2_enabled')
                                    ->label('Bật Cloudflare R2 Storage')
                                    ->helperText('Khi BẬT: file upload sẽ lên R2, media_url() ưu tiên CDN. Khi TẮT: mọi thứ dùng local storage.')
                                    ->live(),
                                Placeholder::make('r2_effective_status')
                                    ->label('Trạng thái cấu hình hiệu lực')
                                    ->content(function (): string {
                                        $r2 = app(R2ConnectionService::class)->configurationStatus();
                                        $upload = app(MediaDiskService::class)->uploadStatus();

                                        return implode(' | ', [
                                            'Cấu hình: '.$r2['code'],
                                            'Disk upload: '.$upload['disk'],
                                            'Bucket access: '.$r2['checks']['bucket_access'],
                                            'CDN: '.$r2['checks']['public_cdn'],
                                        ]);
                                    }),
                            ]),

                        \Filament\Schemas\Components\Section::make('Thông tin kết nối R2')
                            ->description('Lấy từ Cloudflare Dashboard > R2 > API Tokens. Access Key và Secret sẽ được mã hóa khi lưu.')
                            ->schema([
                                Placeholder::make('r2_credential_status')
                                    ->label('Credentials')
                                    ->content(function (SettingService $settings): string {
                                        $access = $settings->get('r2_storage.r2_access_key_id');
                                        $secret = $settings->get('r2_storage.r2_secret_access_key');
                                        if (blank($access) || blank($secret)) return 'Chưa cấu hình';

                                        return 'Đã cấu hình · Access Key '.($settings->maskSecret((string) $access) ?? '********')
                                            .' · Secret '.($settings->maskSecret((string) $secret) ?? '********');
                                    }),
                                TextInput::make('r2_storage__r2_bucket')
                                    ->label('Bucket Name')
                                    ->helperText('Tên bucket trên Cloudflare R2'),
                                TextInput::make('r2_storage__r2_endpoint')
                                    ->label('Endpoint URL')
                                    ->helperText('Dạng: https://<account_id>.r2.cloudflarestorage.com'),
                                TextInput::make('r2_storage__r2_public_url')
                                    ->label('Public URL (CDN)')
                                    ->helperText('URL công khai để truy cập file. Vd: https://cloud-data.yourdomain.com'),
                                TextInput::make('r2_storage__r2_default_folder')
                                    ->label('Default Folder')
                                    ->helperText('Thư mục gốc trên R2. Để trống nếu lưu ở root bucket.'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('Cấu hình đồng bộ (Sync)')
                            ->description('Điều khiển quá trình upload file local lên R2 và thay thế URL trong database.')
                            ->icon('heroicon-o-arrow-path')
                            ->schema([
                                Toggle::make('r2_storage__r2_sync_enabled')
                                    ->label('Bật tính năng Sync')
                                    ->helperText('Cho phép chạy Sync Upload từ R2 Sync Manager.'),
                                Toggle::make('r2_storage__r2_sync_replace_urls_enabled')
                                    ->label('Bật tính năng thay thế URL')
                                    ->helperText('Cho phép Replace URLs từ R2 Sync Manager. Chỉ thay thế file đã xác nhận sync.'),
                                Toggle::make('r2_storage__r2_sync_delete_local_after_upload')
                                    ->label('Xóa local file sau khi upload')
                                    ->helperText('⚠️ NGUY HIỂM: File trên server sẽ bị xóa vĩnh viễn sau khi upload lên R2. Chỉ bật khi đã xác nhận R2 hoạt động ổn định.')
                                    ->default(false),
                                TextInput::make('r2_storage__r2_sync_batch_size')
                                    ->label('Batch Size')
                                    ->numeric()
                                    ->default(50)
                                    ->helperText('Số file xử lý mỗi batch. Giảm nếu server yếu.'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('URL Replace Config')
                            ->description('Cấu hình cho chức năng thay thế URL cũ thành CDN URL mới trong database.')
                            ->icon('heroicon-o-link')
                            ->schema([
                                Textarea::make('r2_storage__r2_old_base_urls')
                                    ->label('Các URL cũ cần thay thế (Old Base URLs)')
                                    ->helperText('Mỗi dòng 1 URL. Vd: http://localhost/storage hoặc https://old-domain.com/storage')
                                    ->rows(3),
                                TextInput::make('r2_storage__r2_new_cdn_base_url')
                                    ->label('New CDN Base URL (override)')
                                    ->helperText('Nếu trống, hệ thống tự dùng Public URL ở trên.'),
                            ]),

                        \Filament\Schemas\Components\Actions::make([
                            \Filament\Actions\Action::make('open_sync_manager')
                                ->label('Mở R2 Sync Manager')
                                ->icon('heroicon-o-arrow-top-right-on-square')
                                ->color('primary')
                                ->url('/admin/r2-sync-manager'),
                        ]),
                    ]),

                    /* ── Tab 7: Lead Form ── */
                    Tabs\Tab::make('Lead Form')->icon('heroicon-o-clipboard-document-list')->schema([
                        TextInput::make('lead__lead_notify_email')->label('Email nhận thông báo')->email(),
                        Textarea::make('lead__lead_success_message')->label('Thông báo thành công')->rows(2),
                        Toggle::make('lead__lead_required_phone')->label('Bắt buộc nhập SĐT'),
                        Toggle::make('lead__lead_required_email')->label('Bắt buộc nhập Email'),
                        Select::make('lead__lead_default_status')->label('Trạng thái mặc định')->options([
                            'new' => 'Mới',
                            'contacted' => 'Đã liên hệ',
                            'qualified' => 'Tiềm năng',
                            'rejected' => 'Từ chối',
                        ]),
                        Toggle::make('lead__lead_spam_protection_enabled')->label('Bật chống spam'),
                    ]),

                    /* ── Tab 8: Sitemap ── */
                    Tabs\Tab::make('Sitemap')->icon('heroicon-o-map')->schema([
                        Toggle::make('sitemap__sitemap_enabled')->label('Bật Sitemap'),
                        Toggle::make('sitemap__sitemap_include_products')->label('Include Sản phẩm'),
                        Toggle::make('sitemap__sitemap_include_posts')->label('Include Bài viết'),
                        Toggle::make('sitemap__sitemap_include_categories')->label('Include Danh mục'),
                        Toggle::make('sitemap__sitemap_include_tags')->label('Include Tags'),
                        Toggle::make('sitemap__sitemap_include_case_studies')->label('Include Case Studies'),
                        Toggle::make('sitemap__sitemap_exclude_noindex')->label('Loại trừ noindex'),
                        TextInput::make('sitemap__sitemap_cache_minutes')->label('Cache (phút)')->numeric(),
                    ]),

                    /* ── Tab 9: Robots ── */
                    Tabs\Tab::make('Robots')->icon('heroicon-o-document-text')->schema([
                        Textarea::make('robots__robots_content')
                            ->label('Nội dung robots.txt (ghi đè tự động)')
                            ->rows(8)
                            ->placeholder("User-agent: *\nAllow: /\nDisallow: /admin\n\nSitemap: https://example.com/sitemap.xml"),
                        Toggle::make('robots__robots_disallow_admin')->label('Disallow /admin'),
                        Toggle::make('robots__robots_disallow_search')->label('Disallow /search'),
                        Toggle::make('robots__robots_disallow_filter_urls')->label('Disallow Filter URLs'),
                    ]),

                    /* ── Tab 10: Tracking ── */
                    Tabs\Tab::make('Tracking')->icon('heroicon-o-chart-bar')->schema([
                        TextInput::make('tracking__google_analytics_id')->label('Google Analytics ID'),
                        TextInput::make('tracking__google_tag_manager_id')->label('Google Tag Manager ID'),
                        TextInput::make('tracking__facebook_pixel_id')->label('Facebook Pixel ID'),
                        \Filament\Schemas\Components\Section::make('Google Ads Offline Conversions')
                            ->description('Dùng cho upload lead/báo giá offline qua Google Ads API. Có thể cấu hình bằng ENV hoặc lưu tại đây.')
                            ->schema([
                                TextInput::make('integrations__google_ads_customer_id')->label('Customer ID'),
                                TextInput::make('integrations__google_ads_login_customer_id')->label('Login Customer ID')->helperText('Chỉ cần khi dùng MCC.'),
                                TextInput::make('integrations__google_ads_developer_token')->label('Developer token')->password()->revealable(),
                                TextInput::make('integrations__google_ads_access_token')->label('OAuth access token')->password()->revealable(),
                                TextInput::make('integrations__google_ads_conversion_action_resource_name')
                                    ->label('Conversion action resource name')
                                    ->placeholder('customers/1234567890/conversionActions/987654321'),
                                TextInput::make('integrations__google_ads_conversion_action_id')
                                    ->label('Conversion action ID')
                                    ->helperText('Fallback nếu không nhập full resource name.'),
                                TextInput::make('tracking__google_ads_default_conversion_value')->label('Default conversion value')->numeric(),
                            ])
                            ->columns(2),
                        Textarea::make('tracking__custom_head_scripts')->label('Custom <head> Scripts')->rows(4),
                        Textarea::make('tracking__custom_body_scripts')->label('Custom <body> Scripts')->rows(4),
                        Textarea::make('tracking__custom_footer_scripts')->label('Custom Footer Scripts')->rows(4),
                    ]),

                    /* ── Tab 11: Display ── */
                    Tabs\Tab::make('Display')->icon('heroicon-o-computer-desktop')->schema([
                        \Filament\Schemas\Components\Section::make('Phạm vi sản phẩm')
                            ->schema([
                                Select::make('site__product_scope')->label('Phạm vi website')
                                    ->options(['all_products' => 'Tất cả sản phẩm', 'primary_category' => 'Danh mục chính'])
                                    ->default('all_products')->required()->live(),
                                Select::make('site__primary_product_category_id')->label('Danh mục chính')
                                    ->options(fn () => \App\Models\ProductCategory::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__product_scope') === 'primary_category'),
                                TextInput::make('site__product_label')->label('Tên gọi sản phẩm')->maxLength(180)->placeholder('Tự động'),
                                TextInput::make('site__product_cta_label')->label('Nhãn nút sản phẩm')->maxLength(100)->placeholder('Xem sản phẩm'),
                                TextInput::make('site__compare_title')->label('Tiêu đề so sánh')->maxLength(180)->placeholder('Tự động'),
                                TextInput::make('site__compare_description')->label('Mô tả so sánh')->maxLength(250)->placeholder('Tự động'),
                                TextInput::make('site__consultation_title')->label('Tiêu đề tư vấn')->maxLength(180)->placeholder('Tự động'),
                                TextInput::make('site__consultation_description')->label('Mô tả tư vấn')->maxLength(250)->placeholder('Tự động'),
                                Select::make('site__product_cta_type')->label('Đích nút xem sản phẩm')
                                    ->options(['auto' => 'Theo phạm vi sản phẩm', 'route' => 'Trang hệ thống', 'product_category' => 'Danh mục sản phẩm', 'brand' => 'Thương hiệu', 'page' => 'Trang chính sách', 'custom_url' => 'URL tùy chỉnh', 'phone' => 'Số điện thoại', 'quote' => 'Báo giá'])
                                    ->default('auto')->live(),
                                Select::make('site__product_cta_route')->label('Trang hệ thống')
                                    ->options(['products.index' => 'Danh sách sản phẩm', 'price-list' => 'Bảng giá', 'quote.index' => 'Báo giá', 'dealers.index' => 'Đại lý', 'contact' => 'Liên hệ'])
                                    ->visible(fn (callable $get) => $get('site__product_cta_type') === 'route'),
                                Select::make('site__product_cta_product_category')->label('Danh mục đích')
                                    ->options(fn () => \App\Models\ProductCategory::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__product_cta_type') === 'product_category'),
                                Select::make('site__product_cta_brand')->label('Thương hiệu đích')
                                    ->options(fn () => \App\Models\Brand::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__product_cta_type') === 'brand'),
                                Select::make('site__product_cta_page')->label('Trang chính sách đích')
                                    ->options(fn () => \App\Models\PolicyPage::query()->where('is_active', true)->orderBy('title')->pluck('title', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__product_cta_type') === 'page'),
                                TextInput::make('site__product_cta_custom_url')->label('URL đích')->maxLength(2048)
                                    ->helperText('Đường dẫn nội bộ bắt đầu bằng / hoặc URL ngoài site dùng HTTPS.')
                                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                        if (filled($value) && app(\App\Services\Navigation\PublicNavigationResolver::class)->targetUrl('custom_url', $value) === null) $fail('URL không hợp lệ.');
                                    }])
                                    ->visible(fn (callable $get) => $get('site__product_cta_type') === 'custom_url'),
                                TextInput::make('site__product_cta_phone')->label('Số điện thoại đích')->tel()->maxLength(25)
                                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                        if (filled($value) && app(\App\Services\Navigation\PublicNavigationResolver::class)->targetUrl('phone', $value) === null) $fail('Số điện thoại không hợp lệ.');
                                    }])
                                    ->visible(fn (callable $get) => $get('site__product_cta_type') === 'phone'),
                                Select::make('site__consultation_cta_type')->label('Đích nút tư vấn')
                                    ->options(['auto' => 'Theo cấu hình hiện có', 'route' => 'Trang hệ thống', 'product_category' => 'Danh mục sản phẩm', 'brand' => 'Thương hiệu', 'page' => 'Trang chính sách', 'custom_url' => 'URL tùy chỉnh', 'phone' => 'Số điện thoại', 'quote' => 'Báo giá'])
                                    ->default('auto')->live(),
                                Select::make('site__consultation_cta_route')->label('Trang tư vấn đích')
                                    ->options(['quote.index' => 'Báo giá', 'products.index' => 'Danh sách sản phẩm', 'price-list' => 'Bảng giá', 'dealers.index' => 'Đại lý', 'contact' => 'Liên hệ'])
                                    ->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'route'),
                                Select::make('site__consultation_cta_product_category')->label('Danh mục tư vấn')
                                    ->options(fn () => \App\Models\ProductCategory::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'product_category'),
                                Select::make('site__consultation_cta_brand')->label('Thương hiệu tư vấn')
                                    ->options(fn () => \App\Models\Brand::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'brand'),
                                Select::make('site__consultation_cta_page')->label('Trang chính sách tư vấn')
                                    ->options(fn () => \App\Models\PolicyPage::query()->where('is_active', true)->orderBy('title')->pluck('title', 'id')->all())
                                    ->searchable()->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'page'),
                                TextInput::make('site__consultation_cta_custom_url')->label('URL tư vấn')->maxLength(2048)
                                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                        if (filled($value) && app(\App\Services\Navigation\PublicNavigationResolver::class)->targetUrl('custom_url', $value) === null) $fail('URL không hợp lệ.');
                                    }])->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'custom_url'),
                                TextInput::make('site__consultation_cta_phone')->label('Điện thoại tư vấn')->tel()->maxLength(25)
                                    ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                        if (filled($value) && app(\App\Services\Navigation\PublicNavigationResolver::class)->targetUrl('phone', $value) === null) $fail('Số điện thoại không hợp lệ.');
                                    }])->visible(fn (callable $get) => $get('site__consultation_cta_type') === 'phone'),
                            ])->columns(2)->collapsible(),
                        TextInput::make('display__products_per_page')->label('Sản phẩm/trang')->numeric(),
                        TextInput::make('display__posts_per_page')->label('Bài viết/trang')->numeric(),
                        TextInput::make('display__featured_products_limit')->label('Sản phẩm nổi bật')->numeric(),
                        TextInput::make('display__related_products_limit')->label('Sản phẩm liên quan')->numeric(),
                        TextInput::make('display__related_posts_limit')->label('Bài viết liên quan')->numeric(),
                        TextInput::make('display__homepage_featured_limit')->label('Nổi bật trang chủ')->numeric(),
                        \Filament\Schemas\Components\Section::make('Đại lý trên trang chủ')
                            ->description('Cấu hình block đại lý, chế độ hiển thị và thông tin trên thẻ.')
                            ->schema([

                                Toggle::make('display__homepage_dealers_geolocation')->label('Cho phép nút tìm đại lý gần tôi')->default(true),
                                TextInput::make('display__homepage_dealers_title')->label('Tiêu đề')->maxLength(120)->default('Đại lý gần bạn'),
                                TextInput::make('display__homepage_dealers_subtitle')->label('Mô tả')->maxLength(240)
                                    ->default('Tìm đại lý và đơn vị dịch vụ gần khu vực của bạn.'),
                                Select::make('display__homepage_dealers_mode')->label('Chế độ')
                                    ->options(['auto' => 'Tự động', 'nearby' => 'Gần tôi (cần khách bấm nút)',
                                        'featured' => 'Đại lý nổi bật', 'region' => 'Theo khu vực mặc định', 'manual' => 'Chọn thủ công'])
                                    ->default('auto')->required()->live(),
                                TextInput::make('display__homepage_dealers_limit')->label('Số đại lý')->numeric()
                                    ->minValue(1)->maxValue(12)->default(4)->required(),
                                Select::make('display__homepage_dealers_radius_km')->label('Bán kính mặc định')
                                    ->options(collect(config('dealers.radii'))->mapWithKeys(fn ($radius) => [$radius => $radius.' km'])->all())
                                    ->default(20)->required(),
                                Select::make('display__homepage_dealers_default_province')->label('Tỉnh/thành mặc định')
                                    ->options(fn () => \App\Models\AdministrativeUnit::query()->where('scheme', 'current')
                                        ->where('dataset_version', config('dealers.current_version'))->where('kind', 'province')
                                        ->orderBy('name')->pluck('full_name', 'id')->all())
                                    ->searchable()->placeholder('Chưa chọn')
                                    ->visible(fn (callable $get) => $get('display__homepage_dealers_mode') === 'region'),
                                Select::make('display__homepage_dealers_manual')->label('Đại lý được chọn')
                                    ->multiple()->reorderable()->searchable()->preload()
                                    ->helperText('Kéo thả các đại lý đã chọn để sắp xếp thứ tự hiển thị.')
                                    ->options(fn () => \App\Models\Dealer::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                                    ->visible(fn (callable $get) => $get('display__homepage_dealers_mode') === 'manual'),
                                Toggle::make('display__homepage_dealers_show_address')->label('Hiển thị địa chỉ')->default(true),
                                Toggle::make('display__homepage_dealers_show_contact')->label('Hiển thị liên hệ')->default(true),
                                Toggle::make('display__homepage_dealers_show_logo')->label('Logo đại lý')->default(true),
                                Toggle::make('display__homepage_dealers_show_verified')->label('Nhãn đã xác minh')->default(true),
                                Toggle::make('display__homepage_dealers_show_distance')->label('Khoảng cách')->default(true),
                                Toggle::make('display__homepage_dealers_show_rating')->label('Điểm đánh giá')->default(true),
                                Toggle::make('display__homepage_dealers_show_review_count')->label('Số lượt đánh giá')->default(true),
                                Toggle::make('display__homepage_dealers_show_brands')->label('Thương hiệu')->default(true),
                                Toggle::make('display__homepage_dealers_show_categories')->label('Dòng sản phẩm')->default(true),
                                Toggle::make('display__homepage_dealers_show_services')->label('Dịch vụ')->default(true),
                                Toggle::make('display__homepage_dealers_show_phone')->label('Nút gọi điện')->default(true),
                                Select::make('display__dealer_card_style')->label('Kiểu thẻ đại lý')
                                    ->options(['compact' => 'Gọn', 'standard' => 'Tiêu chuẩn', 'detailed' => 'Chi tiết'])
                                    ->default('standard')->required(),
                                Select::make('display__dealer_brand_style')->label('Cách hiển thị thương hiệu')
                                    ->options(['logo' => 'Chỉ logo', 'badge' => 'Nhãn', 'logo_name' => 'Logo + tên', 'text' => 'Chỉ chữ'])
                                    ->default('logo_name')->required(),
                                Select::make('display__dealer_product_line_style')->label('Cách hiển thị dòng sản phẩm')
                                    ->options(['icon_badge' => 'Icon + nhãn', 'badge' => 'Nhãn', 'icon_list' => 'Danh sách icon', 'grid' => 'Lưới'])
                                    ->default('icon_badge')->required(),
                                Select::make('display__dealer_service_style')->label('Cách hiển thị dịch vụ')
                                    ->options(['icon_badge' => 'Icon + nhãn', 'badge' => 'Nhãn', 'compact' => 'Danh sách gọn', 'grid' => 'Lưới'])
                                    ->default('icon_badge')->required(),
                                TextInput::make('display__dealer_max_brands')->label('Số thương hiệu tối đa')->numeric()->minValue(1)->maxValue(12)->default(4),
                                TextInput::make('display__dealer_max_product_lines')->label('Số dòng sản phẩm tối đa')->numeric()->minValue(1)->maxValue(12)->default(4),
                                TextInput::make('display__dealer_max_services')->label('Số dịch vụ tối đa')->numeric()->minValue(1)->maxValue(12)->default(4),
                                Repeater::make('display__homepage_section_order')->label('Các khối trang chủ')
                                    ->schema([
                                        \Filament\Forms\Components\Hidden::make('section')->required(),
                                        Toggle::make('enabled')->label('Hiển thị')->default(true),
                                    ])->itemLabel(fn (array $state): string => \App\Services\Navigation\HomepageLayout::SECTIONS[$state['section'] ?? ''] ?? 'Khối')
                                    ->addable(false)->deletable(false)->reorderable()->reorderableWithButtons()
                                    ->orderColumn('sort_order')->columns(1)->columnSpanFull(),
                            ])->columns(2),
                        TextInput::make('display__landing_featured_products_limit')->label('Sản phẩm landing page')->numeric(),
                        \Filament\Schemas\Components\Section::make('Ảnh mặc định sản phẩm')
                            ->description('Hiển thị khi sản phẩm chưa có ảnh. Ưu tiên: ảnh này → ảnh public/images/placeholders/product-default.jpg')
                            ->schema([
                                FileUpload::make('product_detail__default_product_image')
                                    ->label('Ảnh mặc định sản phẩm')
                                    ->disk(fn () => app(\App\Services\Media\MediaDiskService::class)->getUploadDisk())
                                    ->directory('placeholders')
                                    ->image()
                                    ->maxSize(fn () => app(\App\Services\Settings\UploadSettingService::class)->imageMaxSizeKb())
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->helperText(fn () => 'Tối đa ' . app(\App\Services\Settings\UploadSettingService::class)->formatMb(app(\App\Services\Settings\UploadSettingService::class)->imageMaxSizeKb()) . '. Định dạng JPG, PNG, WebP.'),
                            ]),

                        \Filament\Schemas\Components\Section::make('Giới hạn Upload File / Hình ảnh')
                            ->icon('heroicon-o-arrow-up-tray')
                            ->description('Giới hạn theo từng loại; một số chức năng có chính sách riêng. Đơn vị: KB (1 MB = 1024 KB). Máy chủ hoặc proxy có thể giới hạn thấp hơn.')
                            ->schema([
                                Placeholder::make('upload_runtime_diagnostics')
                                    ->label('Giới hạn ảnh chung đang áp dụng')
                                    ->content(function (): string {
                                        $uploads = app(\App\Services\Settings\UploadSettingService::class);
                                        $d = $uploads->imageDiagnostics();
                                        $limit = fn ($kb) => $kb === null ? 'không xác định' : $uploads->formatMb($kb);
                                        return 'Cấu hình: '.$limit($d['global_kb']).'; Livewire tạm: '.$limit($d['temporary_kb'])
                                            .'; PHP upload: '.$limit($d['php_upload_kb']).'; PHP POST: '.$limit($d['php_post_kb'])
                                            .'; mức tối đa đã biết: '.$limit($d['known_ceiling_kb']).'. Proxy/Nginx/CDN: chưa xác minh.';
                                    }),
                                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                                    TextInput::make('upload__image_max_size_kb')
                                        ->label('Ảnh chung (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 5120 (5 MB)'),
                                    TextInput::make('upload__avatar_max_size_kb')
                                        ->label('Avatar user (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 2048 (2 MB)'),
                                    TextInput::make('upload__product_image_max_size_kb')
                                        ->label('Ảnh sản phẩm (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 5120 (5 MB)'),
                                ]),
                                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                                    TextInput::make('upload__review_image_max_size_kb')
                                        ->label('Ảnh đánh giá (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 3072 (3 MB)'),
                                    TextInput::make('upload__brand_logo_max_size_kb')
                                        ->label('Logo thương hiệu (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 2048 (2 MB)'),
                                    TextInput::make('upload__document_max_size_kb')
                                        ->label('Tài liệu (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 51200 (50 MB)'),
                                ]),
                                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                                    TextInput::make('upload__file_max_size_kb')
                                        ->label('File chung (KB)')
                                        ->integer()->minValue(1)
                                        ->suffix('KB')
                                        ->helperText('Mặc định: 51200 (50 MB)'),
                                    TextInput::make('upload__max_images_per_upload')
                                        ->label('Số ảnh tối đa / lần upload')
                                        ->integer()->minValue(1)
                                        ->helperText('Mặc định: 10'),
                                ]),
                                Textarea::make('upload__allowed_image_types')
                                    ->label('MIME types ảnh cho phép')
                                    ->helperText('Phân cách bởi dấu phẩy. Ví dụ: image/jpeg,image/png,image/webp,image/gif')
                                    ->rows(2),
                                Textarea::make('upload__allowed_file_types')
                                    ->label('MIME types file cho phép')
                                    ->helperText('Phân cách bởi dấu phẩy. Ví dụ: application/pdf,application/msword')
                                    ->rows(2),
                            ])
                            ->collapsible()
                            ->collapsed(false),
                    ]),

                    /* ── Tab 12: Product Detail ── */
                    Tabs\Tab::make('Product Detail')->icon('heroicon-o-shopping-bag')->schema([
                        \Filament\Schemas\Components\Section::make('Mô tả rút gọn (Collapsible Description)')
                            ->description('Cấu hình hiển thị mô tả sản phẩm kiểu Thegioididong')
                            ->schema([
                                Toggle::make('product_detail__enable_collapsible_description')
                                    ->label('Bật tính năng rút gọn mô tả')
                                    ->default(true),
                                TextInput::make('product_detail__description_collapsed_height')
                                    ->label('Chiều cao rút gọn (px)')
                                    ->numeric()
                                    ->default(420)
                                    ->helperText('Chiều cao tối đa khi rút gọn (đơn vị: pixel)'),
                                Toggle::make('product_detail__show_read_more_button')
                                    ->label('Hiện nút Xem thêm')
                                    ->default(true),
                            ]),
                        \Filament\Schemas\Components\Section::make('Đánh giá sản phẩm (Reviews)')
                            ->description('Cấu hình module đánh giá / review sản phẩm')
                            ->schema([
                                Toggle::make('product_detail__enable_reviews')
                                    ->label('Bật tính năng đánh giá')
                                    ->default(true),
                                Toggle::make('product_detail__review_auto_approve')
                                    ->label('Tự động duyệt đánh giá')
                                    ->helperText('Nếu bật, đánh giá sẽ hiển thị ngay khi gửi. Không khuyến nghị.')
                                    ->default(false),
                                Toggle::make('product_detail__review_require_phone')
                                    ->label('Bắt buộc nhập SĐT khi đánh giá')
                                    ->default(false),
                                Toggle::make('product_detail__review_allow_images')
                                    ->label('Cho phép gửi ảnh khi đánh giá')
                                    ->default(true),
                                TextInput::make('product_detail__review_max_images')
                                    ->label('Số ảnh tối đa / đánh giá')
                                    ->numeric()
                                    ->default(3),
                                TextInput::make('product_detail__review_max_image_size_mb')
                                    ->label('Dung lượng ảnh cũ (MB)')
                                    ->numeric()
                                    ->default(3)
                                    ->disabled()->dehydrated(false)
                                    ->helperText('Giá trị cũ được giữ lại. Giới hạn hiện hành đặt tại Upload → Ảnh đánh giá (KB).'),
                                TextInput::make('product_detail__review_allowed_image_types')
                                    ->label('Định dạng ảnh cũ')
                                    ->default('jpg,jpeg,png,webp')
                                    ->disabled()->dehydrated(false)
                                    ->helperText('Giá trị cũ được giữ lại. Định dạng hiện hành lấy từ MIME ảnh trong Upload.'),
                                Toggle::make('product_detail__review_show_verified_badge')
                                    ->label('Hiện badge "Đã mua hàng"')
                                    ->default(true),
                            ]),
                        \Filament\Schemas\Components\Section::make('Hỏi đáp sản phẩm (Q&A)')
                            ->description('Cấu hình module hỏi đáp sản phẩm')
                            ->schema([
                                Toggle::make('product_detail__enable_questions')
                                    ->label('Bật tính năng hỏi đáp')
                                    ->default(true),
                                Toggle::make('product_detail__question_auto_approve')
                                    ->label('Tự động duyệt câu hỏi')
                                    ->default(false),
                                Toggle::make('product_detail__question_require_phone')
                                    ->label('Bắt buộc nhập SĐT khi hỏi')
                                    ->default(false),
                                Toggle::make('product_detail__question_show_only_answered')
                                    ->label('Chỉ hiện câu hỏi đã trả lời')
                                    ->default(false),
                            ]),
                    ]),

                    /* ── Tab 13: CTA ── */
                    Tabs\Tab::make('CTA')->icon('heroicon-o-cursor-arrow-rays')->schema([
                        \Filament\Schemas\Components\Section::make('CTA Buttons')
                            ->description('Cấu hình text và link cho các nút CTA toàn site.')
                            ->schema([
                                TextInput::make('cta__global_cta_text')->label('CTA Text toàn site')
                                    ->helperText('Nút CTA chính trên header, hero, sections'),
                                TextInput::make('cta__quote_cta_text')->label('Quote CTA Text'),
                                TextInput::make('cta__phone_cta_text')->label('Phone CTA Text')
                                    ->helperText('Label nút gọi điện. Vd: "Gọi ngay", "Gọi hotline tư vấn"'),
                                TextInput::make('cta__zalo_cta_text')->label('Zalo CTA Text')
                                    ->helperText('Label nút Zalo. Vd: "Chat Zalo", "Nhắn Zalo"'),
                            ])->columns(2),

                        \Filament\Schemas\Components\Section::make('Mobile Bottom Bar')
                            ->description('Bật/tắt từng nút trên thanh CTA cố định dưới cùng (mobile).')
                            ->schema([
                                Toggle::make('cta__mobile_bar_call_enabled')->label('Hiện nút Gọi ngay')->default(true),
                                Toggle::make('cta__mobile_bar_zalo_enabled')->label('Hiện nút Zalo')->default(true),
                                Toggle::make('cta__mobile_bar_quote_enabled')->label('Hiện nút Báo giá')->default(true),
                            ])->columns(3),

                        \Filament\Schemas\Components\Section::make('Hiển thị số điện thoại')
                            ->description('Số hiển thị cho khách (có thể format khác với số dùng cho tel:)')
                            ->schema([
                                TextInput::make('contact__hotline_display')->label('Hotline hiển thị')
                                    ->helperText('Vd: "0909.123.456" hoặc "1800 1234". Nếu trống, dùng hotline gốc.'),
                            ]),
                    ]),


                    /* ── Tab 7: Mail Server ── */
                    Tabs\Tab::make('Mail Server')->icon('heroicon-o-envelope')->schema([

                        \Filament\Schemas\Components\Section::make('Cấu hình chung')
                            ->schema([
                                Toggle::make('mail__mail_enabled')
                                    ->label('Bật/tắt gửi mail')
                                    ->helperText('Tắt = toàn bộ mail bị block, mọi send đều bị log là skipped.'),
                                Select::make('mail__mail_provider')
                                    ->label('Provider hiện tại')
                                    ->options([
                                        'smtp' => 'SMTP',
                                        'brevo' => 'Brevo (Sendinblue) API',
                                        'mailgun' => 'Mailgun API',
                                        'sendgrid' => 'SendGrid API',
                                        'testmail' => 'Testmail.app (preview only)',
                                    ])
                                    ->required()
                                    ->live(),
                                TextInput::make('mail__mail_from_name')->label('From Name'),
                                TextInput::make('mail__mail_from_address')->label('From Address')->email(),
                                TextInput::make('mail__mail_test_recipient')
                                    ->label('Email nhận test')
                                    ->email()
                                    ->helperText('Dùng nút "Gửi test" trong Mail Templates.'),
                            ]),

                        \Filament\Schemas\Components\Section::make('SMTP')
                            ->schema([
                                TextInput::make('mail__mail_host')->label('Host'),
                                TextInput::make('mail__mail_port')->label('Port')->numeric(),
                                Select::make('mail__mail_encryption')->label('Encryption')
                                    ->options(['tls' => 'TLS', 'ssl' => 'SSL', '' => 'None']),
                                TextInput::make('mail__mail_username')->label('Username'),
                                TextInput::make('mail__mail_password')->label('Password')->password()->revealable()
                                    ->placeholder('Để trống = giữ nguyên'),
                            ])->visible(fn ($get) => $get('mail__mail_provider') === 'smtp'),

                        \Filament\Schemas\Components\Section::make('Brevo (Sendinblue) API')
                            ->schema([
                                TextInput::make('mail__brevo_api_key')->label('API Key')->password()->revealable()
                                    ->placeholder('Để trống = giữ nguyên'),
                                TextInput::make('mail__brevo_sender_name')->label('Sender Name'),
                                TextInput::make('mail__brevo_sender_email')->label('Sender Email')->email(),
                            ])->visible(fn ($get) => $get('mail__mail_provider') === 'brevo'),

                        \Filament\Schemas\Components\Section::make('Testmail.app')
                            ->schema([
                                TextInput::make('mail__testmail_api_key')->label('API Key')->password()->revealable()
                                    ->placeholder('Để trống = giữ nguyên'),
                                TextInput::make('mail__testmail_namespace')->label('Namespace'),
                                TextInput::make('mail__testmail_tag')->label('Tag'),
                            ])->visible(fn ($get) => $get('mail__mail_provider') === 'testmail'),

                        \Filament\Schemas\Components\Section::make('Mailgun API')
                            ->schema([
                                TextInput::make('mail__mailgun_api_key')->label('API Key')->password()->revealable()
                                    ->placeholder('Để trống = giữ nguyên'),
                                TextInput::make('mail__mailgun_domain')->label('Domain'),
                                TextInput::make('mail__mailgun_endpoint')->label('Endpoint')->default('api.mailgun.net'),
                                TextInput::make('mail__mailgun_from_address')->label('From Address (Override)')->email(),
                            ])->visible(fn ($get) => $get('mail__mail_provider') === 'mailgun'),

                        \Filament\Schemas\Components\Section::make('SendGrid API')
                            ->schema([
                                TextInput::make('mail__sendgrid_api_key')->label('API Key')->password()->revealable()
                                    ->placeholder('Để trống = giữ nguyên'),
                                TextInput::make('mail__sendgrid_from_name')->label('From Name (Override)'),
                                TextInput::make('mail__sendgrid_from_address')->label('From Address (Override)')->email(),
                            ])->visible(fn ($get) => $get('mail__mail_provider') === 'sendgrid'),

                        \Filament\Schemas\Components\Section::make('Thông báo Email (Mail Notify)')
                            ->description('Bật/tắt từng loại email thông báo. Email override để trống thì dùng "Email nhận lead" làm fallback.')
                            ->schema([
                                \Filament\Schemas\Components\Section::make('Lead / Liên hệ')
                                    ->schema([
                                        Toggle::make('mail_notify__lead_admin')
                                            ->label('Thông báo admin khi có lead mới')
                                            ->helperText('Gửi email khi khách điền form liên hệ, BTU calculator.')
                                            ->default(true),
                                        Toggle::make('mail_notify__lead_customer')
                                            ->label('Gửi xác nhận cho khách sau khi lead')
                                            ->helperText('Cần khách có email. Template: lead_customer_confirmation.')
                                            ->default(false),
                                        TextInput::make('lead__lead_notify_email')
                                            ->label('Email nhận thông báo lead (fallback chung)')
                                            ->email()
                                            ->columnSpanFull(),
                                    ])->columns(2),

                                \Filament\Schemas\Components\Section::make('Báo giá')
                                    ->schema([
                                        Toggle::make('mail_notify__quote_admin')
                                            ->label('Thông báo admin khi có báo giá mới')
                                            ->default(true),
                                        Toggle::make('mail_notify__quote_customer')
                                            ->label('Gửi xác nhận cho khách sau khi báo giá')
                                            ->helperText('Template: quote_customer_confirmation.')
                                            ->default(false),
                                        TextInput::make('mail_notify__quote_notify_email')
                                            ->label('Email nhận báo giá (override)')
                                            ->email()
                                            ->helperText('Để trống = dùng email nhận lead.')
                                            ->columnSpanFull(),
                                    ])->columns(2),

                                \Filament\Schemas\Components\Section::make('Đánh giá sản phẩm')
                                    ->schema([
                                        Toggle::make('mail_notify__review_admin')
                                            ->label('Thông báo admin khi có đánh giá mới')
                                            ->default(true),
                                        Toggle::make('mail_notify__review_customer')
                                            ->label('Thông báo khách khi đánh giá được duyệt')
                                            ->helperText('Template: review_approved_customer.')
                                            ->default(false),
                                        TextInput::make('mail_notify__review_notify_email')
                                            ->label('Email nhận đánh giá (override)')
                                            ->email()
                                            ->helperText('Để trống = dùng email nhận lead.')
                                            ->columnSpanFull(),
                                    ])->columns(2),

                                \Filament\Schemas\Components\Section::make('Hỏi đáp sản phẩm')
                                    ->schema([
                                        Toggle::make('mail_notify__question_admin')
                                            ->label('Thông báo admin khi có câu hỏi mới')
                                            ->default(true),
                                        Toggle::make('mail_notify__question_customer')
                                            ->label('Thông báo khách khi câu hỏi được trả lời')
                                            ->helperText('Template: question_answered_customer.')
                                            ->default(false),
                                        TextInput::make('mail_notify__question_notify_email')
                                            ->label('Email nhận câu hỏi (override)')
                                            ->email()
                                            ->helperText('Để trống = dùng email nhận lead.')
                                            ->columnSpanFull(),
                                    ])->columns(2),

                                \Filament\Schemas\Components\Section::make('Cảnh báo hệ thống')
                                    ->schema([
                                        Toggle::make('mail_notify__system_admin')
                                            ->label('Gửi email cảnh báo khi có lỗi hệ thống')
                                            ->helperText('R2 fail, AI job fail. Template: system_alert.')
                                            ->default(false),
                                    ]),
                            ]),
                    ]),

                ])->columnSpanFull(),
            ]);
    }

    public function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Lưu cấu hình')
                ->icon('heroicon-o-document-check')
                ->color('primary')
                ->visible(fn (): bool => auth()->user()?->can('settings.edit') ?? false)
                ->action('saveSettings'),

            Action::make('clear_cache')
                ->label('Xóa Cache')
                ->icon('heroicon-o-trash')
                ->color('warning')
                ->requiresConfirmation()
                ->action(function (SettingService $svc) {
                    $svc->clearAllCache();
                    Notification::make()->title('Đã xóa cache settings')->success()->send();
                }),

            Action::make('test_ai_providers')
                ->label('Test AI Providers')
                ->icon('heroicon-o-cpu-chip')
                ->color('info')
                ->action(function () {
                    $activeCount = \App\Models\AiProvider::where('status', 'active')->count();
                    if ($activeCount === 0) {
                        Notification::make()->title('Chưa có AI Provider nào đang hoạt động')->danger()->send();
                        return;
                    }
                    Notification::make()
                        ->title('Có ' . $activeCount . ' AI Provider(s) đang hoạt động')
                        ->body('Truy cập AI Providers để test từng provider.')
                        ->success()
                        ->send();
                }),

            Action::make('edit_r2_credentials')
                ->label('Chỉnh sửa credentials R2')
                ->icon('heroicon-o-key')
                ->color('warning')
                ->visible(fn (): bool => (bool) auth()->user()?->isSuperAdmin())
                ->modalHeading('Thay cặp credentials R2')
                ->modalDescription('Nhập đầy đủ cặp Access Key và Secret mới. Credentials hiện tại được giữ nguyên nếu kiểm tra hoặc lưu thất bại.')
                ->modalSubmitActionLabel('Kiểm tra và lưu')
                ->form([
                    TextInput::make('access_key_id')
                        ->label('Access Key ID mới')
                        ->password()
                        ->required()
                        ->maxLength(255)
                        ->placeholder(fn (SettingService $settings): string => $settings->maskSecret((string) $settings->get('r2_storage.r2_access_key_id')) ?? 'Chưa cấu hình'),
                    TextInput::make('secret_access_key')
                        ->label('Secret Access Key mới')
                        ->password()
                        ->required()
                        ->maxLength(255)
                        ->placeholder(fn (SettingService $settings): string => $settings->maskSecret((string) $settings->get('r2_storage.r2_secret_access_key')) ?? 'Chưa cấu hình'),
                    Toggle::make('verify_bucket_access')
                        ->label('Kiểm tra quyền truy cập bucket trước khi lưu')
                        ->default(true)
                        ->helperText('Chỉ gọi HeadBucket. Không tạo, ghi, đọc hoặc xóa object. Có thể bỏ chọn nếu token không có quyền kiểm tra bucket.'),
                ])
                ->action(function (array $data, SettingService $settings, R2ConnectionService $connection): void {
                    abort_unless(auth()->user()?->isSuperAdmin(), 403);

                    $access = trim((string) ($data['access_key_id'] ?? ''));
                    $secret = trim((string) ($data['secret_access_key'] ?? ''));
                    if ($access === '' || $secret === '' || str_contains($access.$secret, '*')
                        || preg_match('/[\x00-\x20\x7f]/', $access.$secret) === 1) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'access_key_id' => 'Nhập đầy đủ cặp credential mới, không dùng giá trị đã che hoặc ký tự khoảng trắng.',
                        ]);
                    }

                    $verified = false;
                    if ((bool) ($data['verify_bucket_access'] ?? true)) {
                        $result = $connection->testConnectionWithCredentials($access, $secret);
                        if (! $result['success']) {
                            Notification::make()->title('Credentials chưa được lưu')
                                ->body($result['code'].': '.$result['message'])
                                ->danger()->send();
                            return;
                        }
                        $verified = true;
                    }

                    \Illuminate\Support\Facades\DB::transaction(function () use ($settings, $access, $secret): void {
                        $settings->set('r2_access_key_id', $access, 'r2_storage', encrypted: true);
                        $settings->set('r2_secret_access_key', $secret, 'r2_storage', encrypted: true);
                    });
                    $settings->clearAllCache();
                    $connection->refreshFilesystemConfiguration();
                    \Illuminate\Support\Facades\Log::notice('r2_credentials_updated', [
                        'actor_id' => auth()->id(),
                        'fields' => ['access_key_id', 'secret_access_key'],
                        'bucket_access_verified' => $verified,
                    ]);

                    $notification = Notification::make()->title('Đã lưu cặp credentials R2 mới.')
                        ->body($verified ? 'HeadBucket thành công. Quyền upload/xóa và CDN chưa được kiểm tra.' : 'Credentials đã lưu nhưng chưa kiểm tra kết nối.');
                    ($verified ? $notification->success() : $notification->warning())->send();
                }),

            Action::make('clear_r2_credentials')
                ->label('Xóa credentials R2 đã lưu')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => (bool) auth()->user()?->isSuperAdmin())
                ->requiresConfirmation()
                ->modalHeading('Xóa cặp credentials R2')
                ->modalDescription('Chỉ xóa khi R2 đã tắt. Việc này không xóa object; các lần upload sau tiếp tục dùng local storage.')
                ->modalSubmitActionLabel('Xóa credentials')
                ->action(function (SettingService $settings, R2ConnectionService $connection): void {
                    abort_unless(auth()->user()?->isSuperAdmin(), 403);
                    if ($connection->isEnabled()) {
                        Notification::make()->title('Tắt R2 trước khi xóa credentials.')
                            ->danger()->send();
                        return;
                    }

                    \Illuminate\Support\Facades\DB::transaction(function () use ($settings): void {
                        $settings->set('r2_access_key_id', '', 'r2_storage', encrypted: true);
                        $settings->set('r2_secret_access_key', '', 'r2_storage', encrypted: true);
                    });
                    $settings->clearAllCache();
                    $connection->refreshFilesystemConfiguration();
                    \Illuminate\Support\Facades\Log::notice('r2_credentials_cleared', [
                        'actor_id' => auth()->id(),
                        'fields' => ['access_key_id', 'secret_access_key'],
                    ]);

                    Notification::make()->title('Đã xóa cặp credentials R2 đã lưu.')->success()->send();
                }),

            Action::make('test_r2')
                ->label('Test R2')
                ->icon('heroicon-o-cloud')
                ->color('info')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.test'))
                ->action(function (\App\Services\Media\R2ConnectionService $svc) {
                    abort_unless(auth()->user()?->can('r2.test'), 403);
                    $result = $svc->testConnection();
                    $notification = Notification::make()->title($result['message']);
                    ($result['success'] ? $notification->success() : $notification->danger())->send();
                }),

            Action::make('test_mail')
                ->label('Test Mail')
                ->icon('heroicon-o-envelope')
                ->color('info')
                ->action(function () {
                    try {
                        $mailService = app(\App\Services\Mail\MailProviderService::class);
                        $recipient   = auth()->user()->email ?? 'test@example.com';

                        $result = $mailService->send(
                            payload: [
                                'to'      => $recipient,
                                'subject' => '[Test] Kiểm tra kết nối mail — ' . setting('general.site_name', config('app.name')),
                                'html'    => '<div style="font-family:sans-serif;max-width:500px;margin:0 auto;padding:24px">
                                    <h2 style="color:#1a56db">Kết nối mail thành công!</h2>
                                    <p>Email này xác nhận hệ thống mail đang hoạt động bình thường.</p>
                                    <p style="color:#9ca3af;font-size:12px">' . setting('general.site_name', '') . ' | ' . now()->format('d/m/Y H:i:s') . '</p>
                                </div>',
                                'text'    => 'Kết nối mail thành công! — ' . now()->format('d/m/Y H:i:s'),
                            ],
                            eventKey:    'system_test',
                            templateKey: ''
                        );

                        if ($result['success']) {
                            Notification::make()->title('Đã gửi mail test thành công!')->body("Tới: {$recipient}")->success()->send();
                        } else {
                            Notification::make()->title('Gửi test thất bại')->body($result['message'])->danger()->send();
                        }
                    } catch (\Exception $e) {
                        Notification::make()->title('Lỗi Mail: ' . $e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function saveSettings(SettingService $svc): void
    {
        abort_unless(auth()->user()?->can('settings.edit'), 403);
        // CRITICAL: Use getState() to trigger Filament's beforeStateDehydrated
        // hooks on all schema components. This is what moves TemporaryUploadedFile
        // objects from livewire-tmp/ to their permanent disk location (branding/)
        // and converts them to path strings. Reading $this->data directly would
        // bypass this, leaving files in livewire-tmp and saving {} to the database.
        // The navigation repeater has reactive Select state. On a save action,
        // schema dehydration can retain the previous choice even though the
        // Livewire component data already contains the user's latest selection.
        // Capture it before getState(), which can dehydrate the repeater back to
        // its stale hydrated value. Other fields still use schema dehydration.
        $navigationState = [];
        foreach (['header_primary', 'header_top', 'footer_products'] as $location) {
            $key = 'navigation__'.$location;
            $navigationState[$key] = data_get($this->data, $key);
        }
        $sectionState = data_get($this->data, 'display__homepage_section_order');
        $state = $this->settingsSchema->getState();
        if (is_array($sectionState)) {
            $rows = array_values($sectionState);
            foreach ($rows as $i => &$row) $row['sort_order'] = ($i + 1) * 10;
            unset($row);
            $state['display__homepage_section_order'] = app(\App\Services\Navigation\HomepageLayout::class)->normalize($rows);
        }
        foreach ($navigationState as $key => $items) {
            if (is_array($items)) $state[$key] = $items;
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($state, $svc): void {
            foreach ($state as $formKey => $value) {
                if (! str_contains($formKey, '__')) continue;

                [$group, $settingKey] = explode('__', $formKey, 2);

                $isEncrypted = in_array($formKey, self::ENCRYPTED_KEYS);

                if ($group === 'navigation' && in_array($settingKey, ['header_primary', 'header_top', 'footer_products'], true) && is_array($value)) {
                    $value = array_map(static function (array $item): array {
                        $item['type'] = $item['link_type'] ?? 'route';
                        unset($item['link_type']);
                        return $item;
                    }, $value);
                }

                if ($isEncrypted && ($value === null || $value === '')) continue;

                // FileUpload fields return arrays after dehydration — extract the
                // first filename string (or empty string) before persisting.
                if (in_array($formKey, self::FILE_UPLOAD_KEYS)) {
                    $value = is_array($value) ? (collect($value)->first() ?? '') : ($value ?? '');
                }

                $type = is_array($value) ? 'json' : (is_bool($value) ? 'boolean' : 'text');
                $oldValue = $group === 'ai_guard_policy' ? $svc->get($settingKey, null, $group) : null;
                $svc->set(
                    $settingKey,
                    is_array($value) ? $value : (is_bool($value) ? ($value ? '1' : '0') : (string) $value),
                    $group,
                    $isEncrypted,
                    $type
                );
                if ($group === 'ai_guard_policy' && (string) $oldValue !== (string) $value) {
                    app(\App\Services\AI\AITechnicalLogger::class)->event('ai_guard_policy', 'policy_changed', 'AI guard policy changed.', [
                        'guard_code' => $settingKey,
                        'old_value' => $oldValue,
                        'new_value' => $value,
                        'actor_id' => auth()->id(),
                        'policy_version' => 'ai-guard-policy-v1',
                    ]);
                }
            }
        });

        $svc->clearAllCache();
        app(R2ConnectionService::class)->refreshFilesystemConfiguration();

        $this->savedStatus = 'Đã lưu cấu hình. Cache đã được xóa.';

        Notification::make()->title('Đã lưu cấu hình. Cache đã được xóa.')->success()->send();
    }

    private function navigationRepeater(string $location, string $label): Repeater
    {
        return Repeater::make('navigation__'.$location)->label($label)->schema([
                                        TextInput::make('label')->label('Nhãn')->required(),
                                        Select::make('link_type')->label('Loại')->options(['route'=>'Route hệ thống','product_category'=>'Danh mục sản phẩm','brand'=>'Thương hiệu','page'=>'Trang chính sách','custom_url'=>'URL tùy chỉnh'])->required()->live(),
                                        Select::make('target')->label('Route')->helperText('Chỉ dùng khi loại là Route hệ thống.')
                                            ->options(['home'=>'Trang chủ','products.index'=>'Sản phẩm','price-list'=>'Bảng giá','blog.index'=>'Blog','faq.dieu-hoa'=>'FAQ','contact'=>'Liên hệ','quote.index'=>'Báo giá','brands.index'=>'Thương hiệu','dealers.index'=>'Đại lý','case-studies.index'=>'Dự án','policy-pages.index'=>'Chính sách']),
                                        Select::make('category_target')->label('Danh mục')->helperText('Chỉ dùng khi loại là Danh mục sản phẩm.')
                                            ->options(fn () => \App\Models\ProductCategory::query()->orderBy('sort_order')->pluck('name','id')->all()),
                                        Select::make('brand_target')->label('Thương hiệu')->options(fn () => \App\Models\Brand::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())->visible(fn (callable $get) => $get('link_type') === 'brand'),
                                        Select::make('page_target')->label('Trang chính sách')->options(fn () => \App\Models\PolicyPage::query()->where('is_active', true)->orderBy('title')->pluck('title', 'id')->all())->visible(fn (callable $get) => $get('link_type') === 'page'),
                                        TextInput::make('custom_target')->label('URL tùy chỉnh')->helperText('Đường dẫn nội bộ bắt đầu bằng / hoặc URL ngoài site dùng HTTPS.')
                                            ->maxLength(2048)->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                                if (filled($value) && app(\App\Services\Navigation\PublicNavigationResolver::class)->targetUrl('custom_url', $value) === null) $fail('URL không hợp lệ.');
                                            }]),
                                        TextInput::make('sort_order')->label('Thứ tự')->numeric()->default(10)->required(),
                                        Toggle::make('is_active')->label('Hiển thị')->default(true)->live(),
                                        Toggle::make('open_new_tab')->label('Tab mới')->default(false)->live(),
                                    ])->columns(2)->orderColumn('sort_order')->defaultItems(0);
    }

    /** @return array<string,string> */
    private function guardModeOptions(): array
    {
        return ['BLOCK' => 'Chặn', 'WARN' => 'Cảnh báo', 'IGNORE' => 'Bỏ qua'];
    }
}
