<?php

namespace App\Filament\Resources\Dealers;

use App\Filament\Traits\HasResourcePermissions;
use App\Models\AdministrativeUnit;
use App\Models\Dealer;
use App\Services\DataTransfer\DataExportService;
use App\Services\Dealer\DealerCodeGenerator;
use App\Services\Dealer\DealerMediaService;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Dealer\MapCoordinateParser;
use App\Services\Dealer\SafeMapLinkResolver;
use App\Services\Media\MediaDiskService;
use App\Services\Settings\UploadSettingService;
use App\Services\SlugGeneratorService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DealerResource extends Resource
{
    use HasResourcePermissions;

    protected static ?string $model = Dealer::class;

    protected static ?string $navigationLabel = 'Đại lý';

    protected static ?string $modelLabel = 'Đại lý';

    protected static ?string $pluralModelLabel = 'Đại lý';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static array $permissionMap = ['viewAny' => 'dealer.view', 'create' => 'dealer.create', 'edit' => 'dealer.edit', 'delete' => 'dealer.delete'];

    public static function getNavigationGroup(): ?string
    {
        return 'Đại lý';
    }

    private static function location(string $field, string $label, string $scheme, string $kind, ?string $parent = null): Select
    {
        return Select::make($field)->label($label)->searchable()->live()->native(false)
            ->options(function (Get $get) use ($scheme, $kind, $parent) {
                $query = AdministrativeUnit::where('scheme', $scheme)->where('kind', $kind)
                    ->where('dataset_version', config('dealers.'.$scheme.'_version'));
                if ($parent) {
                    $query->where('parent_id', $get($parent) ?: 0);
                }

                return $query->orderBy('name')->limit($kind === 'province' ? 100 : 50)->pluck('full_name', 'id');
            })
            ->getSearchResultsUsing(function (string $search, Get $get) use ($scheme, $kind, $parent) {
                $query = AdministrativeUnit::where('scheme', $scheme)->where('kind', $kind)
                    ->where('dataset_version', config('dealers.'.$scheme.'_version'))->where('full_name', 'like', '%'.$search.'%');
                if ($parent) {
                    $query->where('parent_id', $get($parent) ?: 0);
                }

                return $query->limit(50)->pluck('full_name', 'id');
            })
            ->getOptionLabelUsing(fn ($value) => AdministrativeUnit::find($value)?->full_name);
    }

    public static function form(Schema $schema): Schema
    {
        $mapAction = function (string $field, string $label) {
            return Action::make('parse_'.$field)->label($label)->action(function (Get $get, Set $set) use ($field) {
                abort_unless(auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create'), 403);
                try {
                    $url = (string) $get($field);
                    $parser = app(MapCoordinateParser::class);
                    $point = $parser->parse($url) ?? app(SafeMapLinkResolver::class)->resolve($url);
                    if (! $point) {
                        Notification::make()->warning()->title('Không tìm thấy tọa độ. Hãy nhập latitude/longitude.')->send();

                        return;
                    }
                    $set('latitude', $point['latitude']);
                    $set('longitude', $point['longitude']);
                    Notification::make()->success()->title('Kiểm tra vị trí trên bản đồ trước khi lưu.')->send();
                } catch (\Throwable $exception) {
                    Notification::make()->warning()->title('Không phân giải được liên kết an toàn. Hãy nhập tọa độ thủ công.')->send();
                }
            });
        };

        return $schema->columns(1)->components([
            Tabs::make('dealer_tabs')->tabs([
                Tabs\Tab::make('Thông tin')->schema([
                    Hidden::make('_slug_auto_source')->dehydrated(false),
                    TextInput::make('name')->label('Tên đại lý')->required()->maxLength(255)->live(debounce: 400)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state, ?Dealer $record): void {
                            if (! $record && app(DealerOnboardingSettings::class)->get('auto_generate_slug') && (blank($get('slug')) || $get('slug') === $get('_slug_auto_source'))) {
                                $next = app(SlugGeneratorService::class)->normalize($state, 'dai-ly');
                                $set('slug', $next);
                                $set('_slug_auto_source', $next);
                            }
                        }),
                    TextInput::make('slug')->maxLength(200)->unique(ignoreRecord: true)->live(onBlur: true)
                        ->helperText(fn (Get $get) => route('dealers.show', $get('slug') ?: 'slug-dai-ly'))
                        ->suffixAction(Action::make('regenerate_slug')->label('Tạo lại slug')->icon('heroicon-o-arrow-path')
                            ->action(fn (Get $get, Set $set) => $set('slug', app(SlugGeneratorService::class)->normalize($get('name'), 'dai-ly')))),
                    Hidden::make('_code_signature'),
                    TextInput::make('code')->label('Mã đại lý')->maxLength(255)
                        ->rule(fn (Get $get, ?Dealer $record) => ! $record && app(DealerCodeGenerator::class)->isGeneratedPreview((string) $get('code'), $get('_code_signature'))
                            ? null : Rule::unique('dealers', 'code')->ignore($record?->id))
                        ->afterStateHydrated(function (?string $state, ?Dealer $record, Set $set): void {
                            if (! $record && blank($state) && app(DealerOnboardingSettings::class)->get('auto_generate_code')) {
                                $generator = app(DealerCodeGenerator::class);
                                $code = $generator->generate();
                                $set('code', $code);
                                $set('_code_signature', $generator->signature($code));
                            }
                        })
                        ->helperText('Mã được giữ ổn định. Nhập mã thủ công cần policy và quyền ghi đè mã.')
                        ->suffixAction(Action::make('regenerate_code')->label('Tạo mã khác')->icon('heroicon-o-arrow-path')
                            ->visible(fn (?Dealer $record) => ! $record && app(DealerOnboardingSettings::class)->get('auto_generate_code'))
                            ->action(function (Set $set): void {
                                abort_unless(auth()->user()?->can('dealer.create'), 403);
                                $generator = app(DealerCodeGenerator::class);
                                $code = $generator->generate();
                                $set('code', $code);
                                $set('_code_signature', $generator->signature($code));
                            })),
                    Placeholder::make('onboarding_help')->hiddenLabel()->content('Lưu đại lý chưa công khai trước, sau đó dùng “Hoàn thiện nội dung bằng AI” trên trang sửa để tạo, duyệt và Apply bản nháp.'),
                    Textarea::make('short_description')->label('Giới thiệu ngắn')->maxLength(1000),
                    Textarea::make('description')->label('Giới thiệu')->rows(6),
                    TextInput::make('phone')->label('Điện thoại')->maxLength(40),
                    TextInput::make('hotline')->label('Hotline')->maxLength(40),
                    TextInput::make('email')->email(),
                    TextInput::make('website')->url(),
                    Hidden::make('_logo_signature')->dehydrated(false),
                    Hidden::make('_cover_signature')->dehydrated(false),
                    Select::make('_logo_mode')->label('Chế độ logo')->dehydrated(false)
                        ->options(['INITIALS_LOGO' => 'Logo chữ (ảnh đại diện tự tạo)', 'PROJECT_DEFAULT' => 'Logo mặc định dự án', 'MANUAL_UPLOAD' => 'Tải logo thủ công'])
                        ->default(fn () => app(DealerOnboardingSettings::class)->get('logo_default_mode'))
                        ->helperText('Chỉ áp dụng khi tạo mới và chưa có logo. Không phải logo chính thức đã được doanh nghiệp xác nhận.'),
                    Actions::make([
                        Action::make('generate_initials_logo')->label('Tạo / tạo lại logo chữ')->requiresConfirmation()
                            ->modalDescription('Thay lựa chọn logo trên form bằng ảnh đại diện chữ. Chỉ có hiệu lực với đại lý khi lưu form.')
                            ->action(function (Get $get, Set $set): void {
                                abort_unless(auth()->user()?->is_active && (auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create')), 403);
                                if (blank($get('name'))) {
                                    throw ValidationException::withMessages(['data.name' => 'Nhập tên đại lý trước khi tạo logo.']);
                                }
                                $path = app(DealerMediaService::class)->generateInitialsLogo($get('name'));
                                $set('logo', [$path]);
                                $set('_logo_signature', app(DealerMediaService::class)->selectionSignature('logo', $path));
                            }),
                        Action::make('use_project_logo')->label('Dùng logo mặc định dự án')->requiresConfirmation()
                            ->action(function (Set $set): void {
                                abort_unless(auth()->user()?->is_active && (auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create')), 403);
                                $path = app(DealerMediaService::class)->projectDefaultLogo();
                                if (! $path) {
                                    Notification::make()->warning()->title('Chưa có logo mặc định hợp lệ.')->send();

                                    return;
                                }
                                $set('logo', [$path]);
                                $set('_logo_signature', app(DealerMediaService::class)->selectionSignature('logo', $path));
                            }),
                    ]),
                    FileUpload::make('logo')->image()->fetchFileInformation(false)
                        ->preventFilePathTampering(allowFilePathUsing: fn (string $file, Get $get) => app(DealerMediaService::class)->isSignedSelection('logo', $file, $get('_logo_signature')))
                        ->getUploadedFileUsing(fn (string $file) => ['name' => basename($file), 'size' => 0, 'type' => null, 'url' => media_url($file)])
                        ->acceptedFileTypes(fn () => app(UploadSettingService::class)->allowedImageTypes())->disk(fn () => app(MediaDiskService::class)->getUploadDisk())->directory('dealers')->maxSize(fn () => app(UploadSettingService::class)->imageMaxSizeKb()),
                    Select::make('_cover_choice')->label('Chọn ảnh bìa từ thư viện')->dehydrated(false)->searchable()->live()
                        ->options(fn () => app(DealerMediaService::class)->coverOptions())
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            abort_unless(auth()->user()?->is_active && (auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create')), 403);
                            if ($state && array_key_exists($state, app(DealerMediaService::class)->coverOptions())) {
                                $set('cover_image', [$state]);
                                $set('_cover_signature', app(DealerMediaService::class)->selectionSignature('cover_image', $state));
                            }
                        }),
                    Actions::make([
                        Action::make('choose_random_cover')->label('Chọn lại ảnh bìa ngẫu nhiên')->requiresConfirmation()
                            ->action(function (Get $get, Set $set): void {
                                abort_unless(auth()->user()?->is_active && (auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create')), 403);
                                $current = $get('cover_image');
                                $path = app(DealerMediaService::class)->chooseCover(is_array($current) ? collect($current)->first() : $current);
                                if (! $path) {
                                    Notification::make()->warning()->title('Không có ảnh bìa hợp lệ khác hoặc ảnh mặc định.')->send();

                                    return;
                                }
                                $set('cover_image', [$path]);
                                $set('_cover_signature', app(DealerMediaService::class)->selectionSignature('cover_image', $path));
                                $set('_cover_choice', $path);
                            }),
                    ]),
                    FileUpload::make('cover_image')->label('Ảnh bìa')->image()->fetchFileInformation(false)
                        ->preventFilePathTampering(allowFilePathUsing: fn (string $file, Get $get) => app(DealerMediaService::class)->isSignedSelection('cover_image', $file, $get('_cover_signature')))
                        ->getUploadedFileUsing(fn (string $file) => ['name' => basename($file), 'size' => 0, 'type' => null, 'url' => media_url($file)])
                        ->acceptedFileTypes(fn () => app(UploadSettingService::class)->allowedImageTypes())->disk(fn () => app(MediaDiskService::class)->getUploadDisk())->directory('dealers')->maxSize(fn () => app(UploadSettingService::class)->imageMaxSizeKb()),
                    Toggle::make('is_active')->label('Công khai')->default(false),
                    Toggle::make('is_featured')->label('Nổi bật'),
                    Toggle::make('is_verified')->label('Đã xác minh'),
                    TextInput::make('sort_order')->label('Thứ tự')->integer()->default(0),
                ]),
                Tabs\Tab::make('Địa chỉ')->schema([
                    TextInput::make('address_line')->label('Số nhà, đường')->required()->maxLength(255),
                    self::location('province_id', 'Tỉnh/Thành hiện hành', 'current', 'province')->required()
                        ->afterStateUpdated(fn (Set $set) => $set('ward_id', null)),
                    self::location('ward_id', 'Phường/Xã hiện hành', 'current', 'ward', 'province_id')->required(),
                    TextInput::make('legacy_address_line')->label('Số nhà, đường cũ')->maxLength(255),
                    self::location('legacy_province_id', 'Tỉnh/Thành cũ', 'legacy', 'province')
                        ->afterStateUpdated(function (Set $set) {
                            $set('legacy_district_id', null);
                            $set('legacy_ward_id', null);
                        }),
                    self::location('legacy_district_id', 'Quận/Huyện cũ', 'legacy', 'district', 'legacy_province_id')
                        ->afterStateUpdated(fn (Set $set) => $set('legacy_ward_id', null)),
                    self::location('legacy_ward_id', 'Phường/Xã cũ', 'legacy', 'ward', 'legacy_district_id'),
                ]),
                Tabs\Tab::make('Bản đồ')->schema([
                    TextInput::make('latitude')->label('Latitude')->numeric()->minValue(-90)->maxValue(90)->live(onBlur: true),
                    TextInput::make('longitude')->label('Longitude')->numeric()->minValue(-180)->maxValue(180)->live(onBlur: true),
                    TextInput::make('google_maps_url')->label('Google Maps URL')->url()->maxLength(1000),
                    TextInput::make('openstreetmap_url')->label('OpenStreetMap URL')->url()->maxLength(1000),
                    Actions::make([$mapAction('google_maps_url', 'Lấy tọa độ Google'), $mapAction('openstreetmap_url', 'Lấy tọa độ OSM')]),
                    Placeholder::make('map_preview')->hiddenLabel()->content(fn (Get $get) => new HtmlString(view('components.dealer-map', [
                        'markers' => is_numeric($get('latitude')) && is_numeric($get('longitude'))
                            ? [['name' => 'Vị trí đã chọn', 'latitude' => $get('latitude'), 'longitude' => $get('longitude')]] : [],
                    ])->render())),
                ]),
                Tabs\Tab::make('Thương hiệu / Dòng sản phẩm')->schema([
                    Select::make('brands')->label('Thương hiệu')->relationship('brands', 'name')->multiple()->searchable()->preload(),
                    Select::make('categories')->label('Dòng sản phẩm')->relationship('categories', 'name')->multiple()->searchable()->preload(),
                ]),
                Tabs\Tab::make('Dịch vụ')->schema([
                    Select::make('services')->label('Dịch vụ')->relationship('services', 'name')->multiple()->searchable()->preload(),
                ]),
                Tabs\Tab::make('Reviews')->schema([
                    Toggle::make('review_enabled')->label('Nhận đánh giá mới')->default(true),
                    Toggle::make('reviews_visible')->label('Hiển thị đánh giá và rating')->default(true),
                    Placeholder::make('review_help')->hiddenLabel()->content('Duyệt, ẩn hoặc hiện đánh giá tại mục Đánh giá đại lý.'),
                ]),
                Tabs\Tab::make('SEO')->schema([
                    TextInput::make('seo_title')->label('SEO title')->maxLength(255),
                    Textarea::make('seo_description')->label('SEO description')->maxLength(1000),
                    Toggle::make('is_indexable')->label('Cho phép index trang đại lý')->default(true),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Đại lý')->searchable()->sortable(),
            TextColumn::make('province.full_name')->label('Tỉnh/Thành'),
            IconColumn::make('is_active')->label('Công khai')->boolean(),
            IconColumn::make('is_verified')->label('Xác minh')->boolean(),
            TextColumn::make('phone')->label('Điện thoại'),
        ])->filters([SelectFilter::make('province_id')->label('Tỉnh/Thành')->options(fn () => AdministrativeUnit::where('scheme', 'current')->where('kind', 'province')->pluck('full_name', 'id'))])
            ->toolbarActions([
                BulkAction::make('export_selected_dealers')->label('Xuất Đại lý đã chọn')->icon('heroicon-o-arrow-down-tray')
                    ->authorize(fn () => (bool) auth()->user()?->can('dealer.export'))
                    ->form([Select::make('file_type')->label('Định dạng')->options(['xlsx' => 'XLSX', 'csv' => 'CSV', 'json' => 'JSON'])->default('xlsx')->required()])
                    ->action(function (Collection $records, array $data) {
                        $job = app(DataExportService::class)->export('dealer', $data['file_type'], selectedIds: $records->modelKeys(), scope: 'selected', userId: auth()->id());

                        return response()->download(app(DataExportService::class)->getDownloadPath($job), $job->file_name);
                    }),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDealers::route('/'), 'create' => Pages\CreateDealer::route('/create'), 'edit' => Pages\EditDealer::route('/{record}/edit')];
    }
}
