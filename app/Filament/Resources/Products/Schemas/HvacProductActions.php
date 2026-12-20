<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\Product;
use App\Services\Catalogue\HvacAttributes;
use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacEvidence;
use App\Services\Catalogue\HvacOffers;
use App\Services\Catalogue\HvacTaxonomy;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Placeholder;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class HvacProductActions
{
    public static function make(Product $product): ActionGroup
    {
        $catalogue = app(HvacCatalogue::class);
        $axes = [];
        foreach (HvacTaxonomy::AXES as $axis => $options) {
            $axes[] = Select::make($axis)
                ->label(self::axisLabel($axis))
                ->options(self::localizedOptions($axis, $options))
                ->helperText(self::axisHelp($axis))
                ->searchable()
                ->required(in_array($axis, ['product_family', 'product_kind', 'sell_mode'], true));
        }

        return ActionGroup::make([
            self::action('hvac_classification', 'Nâng cao · Phân loại xác minh')
                ->modalDescription('Chọn mô tả dễ hiểu cho sản phẩm. Hệ thống sẽ lưu mã kỹ thuật tương ứng và không tự thay đổi dữ liệu đã được xác minh.')
                ->fillForm(fn () => (array) $catalogue->taxonomy($product))
                ->schema([...$axes, TextInput::make('market_region')->label('Thị trường')->default('VN')->maxLength(2)->helperText('Mã khu vực ISO, ví dụ VN.')])
                ->action(fn (array $data) => $catalogue->classify($product, $data)),
            self::action('hvac_register_document', 'Nguồn & xác minh · Đăng ký tài liệu')
                ->schema([
                    TextInput::make('document')->label('Tên tài liệu')->required()->maxLength(255),
                    Select::make('document_type')->options(array_combine(HvacTaxonomy::DOCUMENT_TYPES, HvacTaxonomy::DOCUMENT_TYPES))->required(),
                    TextInput::make('official_url')->label('URL chính hãng')->url()->required(),
                    TextInput::make('market_region')->label('Thị trường')->default('VN')->required()->length(2),
                    TextInput::make('revision')->label('Phiên bản')->required()->maxLength(80),
                    TextInput::make('sha256')->label('SHA-256')->required()->length(64),
                    DateTimePicker::make('retrieved_at')->label('Ngày truy xuất')->default(now())->required(),
                ])->action(fn (array $data) => app(HvacEvidence::class)->registerDocument($data + ['brand_id' => $product->brand_id])),
            self::action('hvac_verify_document', 'Nguồn & xác minh · Duyệt nguồn chính hãng', true)
                ->modalDescription('Đối chiếu đơn vị phát hành, phạm vi Việt Nam và checksum tài liệu gốc.')
                ->schema([Select::make('id')->label('Nguồn')->options(fn () => self::documents($product)
                    ->where('market_region', 'VN')->where('status', 'CANDIDATE')->pluck('document', 'id')->all())->required()])
                ->action(fn (array $data) => app(HvacEvidence::class)->verifyDocument((int) $data['id'], auth()->user())),
            self::action('hvac_register_fact', 'Nguồn & xác minh · Ghi bằng chứng', true)
                ->modalDescription('Chọn model liên quan và khai báo quan hệ trực tiếp. Hệ thống vẫn yêu cầu tài liệu chính hãng và bước duyệt trước khi quan hệ xuất hiện công khai.')
                ->schema([
                    Select::make('document_id')->label('Tài liệu chính hãng')->options(fn () => self::documents($product)->pluck('document', 'id')->all())->required(),
                    Select::make('claim')->label('Loại tuyên bố')->options(fn () => self::claims($product))
                        ->required()->searchable()->live(),
                    self::productPicker('related_product_id', 'Model / phụ kiện liên quan', $product)
                        ->visible(fn (Get $get) => str_starts_with((string) $get('claim'), 'relation:') || $get('claim') === 'system_member')
                        ->required(fn (Get $get) => str_starts_with((string) $get('claim'), 'relation:') || $get('claim') === 'system_member'),
                    Select::make('relation_requiredness')->label('Phạm vi lắp / bán')
                        ->options(['INCLUDED' => 'Bao gồm', 'REQUIRED_SEPARATE' => 'Bắt buộc mua riêng', 'OPTIONAL' => 'Tùy chọn', 'CONDITIONAL' => 'Bắt buộc theo điều kiện'])
                        ->visible(fn (Get $get) => str_starts_with((string) $get('claim'), 'relation:'))
                        ->required(fn (Get $get) => str_starts_with((string) $get('claim'), 'relation:')),
                    TextInput::make('system_quantity')->label('Số lượng trong hệ thống')->integer()->minValue(1)->default(1)
                        ->visible(fn (Get $get) => $get('claim') === 'system_member')
                        ->required(fn (Get $get) => $get('claim') === 'system_member'),
                    Select::make('system_requiredness')->label('Phạm vi trong hệ thống')
                        ->options(['INCLUDED' => 'Bao gồm', 'REQUIRED_SEPARATE' => 'Bắt buộc mua riêng', 'OPTIONAL' => 'Tùy chọn'])
                        ->visible(fn (Get $get) => $get('claim') === 'system_member')
                        ->required(fn (Get $get) => $get('claim') === 'system_member'),
                    Select::make('system_id')->label('Tổ hợp kỹ thuật')->options(fn () => DB::table('hvac_systems')
                        ->where('product_id', $product->id)->pluck('name', 'id')->all())
                        ->visible(fn (Get $get) => $get('claim') === 'system_member' || $get('system_id')),
                    TextInput::make('location')->label('Trang hoặc bảng trong tài liệu')->required()->maxLength(255),
                    Textarea::make('excerpt')->label('Trích đoạn chứng minh')->required()->maxLength(8000),
                    Textarea::make('value')->label('Giá trị JSON cho claim khác')
                        ->helperText('Với relation và system member, hệ thống tự tạo JSON từ các trường ở trên.')
                        ->visible(fn (Get $get) => ! str_starts_with((string) $get('claim'), 'relation:') && $get('claim') !== 'system_member')
                        ->required(fn (Get $get) => ! str_starts_with((string) $get('claim'), 'relation:') && $get('claim') !== 'system_member'),
                ])->action(function (array $data) use ($product): void {
                    $systemId = filled($data['system_id'] ?? null) ? (int) $data['system_id'] : null;
                    abort_unless(self::documents($product)->where('id', $data['document_id'])->exists()
                        && ($systemId === null || DB::table('hvac_systems')->where('id', $systemId)->where('product_id', $product->id)->exists()), 403);
                    $value = str_starts_with((string) $data['claim'], 'relation:')
                        ? ['requiredness' => $data['relation_requiredness'], 'condition' => null]
                        : ($data['claim'] === 'system_member'
                            ? ['quantity' => (int) $data['system_quantity'], 'requiredness' => $data['system_requiredness']]
                            : self::value($data['value']));
                    app(HvacEvidence::class)->registerFact((int) $data['document_id'], $data['claim'], $value,
                        $data['location'], $data['excerpt'], $systemId === null ? $product : null, $systemId,
                        Product::find($data['related_product_id'] ?? null));
                }),
            self::action('hvac_publish_fact', 'Nguồn & xác minh · Duyệt và áp dụng', true)
                ->modalDescription('Xác nhận đúng model và phạm vi giao kèm trong tài liệu gốc.')
                ->schema([Select::make('id')->label('Trích dẫn chờ duyệt')->options(fn () => self::facts($product)
                    ->where('status', 'CANDIDATE')->get()->mapWithKeys(fn ($fact) => [$fact->id => $fact->claim.' · '.$fact->page_or_table])->all())->required()])
                ->action(fn (array $data) => self::publishFact($product, (int) $data['id'])),
            self::action('hvac_revoke_fact', 'Nguồn & xác minh · Thu hồi trích dẫn', true)
                ->requiresConfirmation()
                ->schema([Select::make('id')->label('Trích dẫn đã duyệt')->options(fn () => self::facts($product)
                    ->where('status', 'VERIFIED')->get()->mapWithKeys(fn ($fact) => [$fact->id => $fact->claim.' · '.$fact->page_or_table])->all())->required()])
                ->action(function (array $data) use ($product): void {
                    abort_unless(self::facts($product)->where('id', $data['id'])->exists(), 403);
                    app(HvacEvidence::class)->revokeFact((int) $data['id'], auth()->user());
                }),
            self::action('hvac_create_system', 'Nâng cao · Tạo hệ thống kỹ thuật')
                ->visible(fn () => $catalogue->verifiedTaxonomy($product)?->product_kind === 'system')
                ->schema([TextInput::make('code')->required()->maxLength(120), TextInput::make('name')->required()->maxLength(255)])
                ->action(fn (array $data) => $catalogue->createSystem($product, $data['code'], $data['name'])),
            self::action('hvac_edit_bundle', 'Bộ máy & phụ kiện')
                ->modalHeading('Bộ máy & phụ kiện')
                ->fillForm(function () use ($product, $catalogue): array {
                    $bundle = app(HvacOffers::class)->bundle($product);
                    $taxonomy = $catalogue->taxonomy($product);

                    return ($bundle ? (array) $bundle : []) + [
                        'machine_type' => self::machineTypeFor($product, $taxonomy),
                        'sell_mode' => $taxonomy?->sell_mode ?? 'complete_set',
                        'component_role' => $taxonomy?->component_role ?? 'indoor',
                        'main_product_id' => $bundle?->main_product_id ?? $product->id,
                        'code' => $bundle?->code ?? ('bundle-'.$product->sku),
                        'pricing_mode' => $bundle?->pricing_mode ?? 'FIXED_SET_PRICE',
                        'items' => $bundle ? DB::table('hvac_bundle_items')->where('bundle_id', $bundle->id)->get()->map(fn ($item) => (array) $item)->all() : [[
                            'product_id' => $product->id, 'quantity' => 1, 'requiredness' => 'INCLUDED',
                        ]],
                    ];
                })
                ->modalDescription('Chọn loại máy và hình thức bán. Sau đó thêm dàn lạnh, dàn nóng và phụ kiện. Hệ thống tự lưu mã kỹ thuật, giữ nguyên Product hiện tại và đánh dấu Cần xác minh khi nguồn chưa đủ.')
                ->schema([
                    Select::make('machine_type')->label('Loại máy')->options([
                        'wall_mounted' => 'Treo tường',
                        'cassette' => 'Âm trần Cassette',
                        'ducted' => 'Giấu trần nối ống gió',
                        'floor_standing' => 'Tủ đứng',
                        'vrf' => 'VRV / VRF',
                        'other' => 'Nhóm khác',
                    ])->required()->live(),
                    Select::make('sell_mode')->label('Hình thức bán')->options([
                        'complete_set' => 'Bộ hoàn chỉnh',
                        'individual' => 'Thiết bị riêng lẻ',
                        'configurable' => 'Bộ tùy chọn cấu hình',
                        'quote_only' => 'Liên hệ báo giá',
                    ])->required()->live(),
                    Select::make('component_role')->label('Vai trò của sản phẩm này')->options([
                        'indoor' => 'Dàn lạnh', 'outdoor' => 'Dàn nóng', 'other_accessory' => 'Phụ kiện khác',
                    ])->visible(fn (Get $get): bool => in_array($get('sell_mode'), ['individual', 'quote_only'], true)),
                    TextInput::make('code')->label('Mã bộ')->helperText('Mã nội bộ duy nhất cho bộ máy.')->required()->maxLength(120),
                    Select::make('pricing_mode')->label('Cách tính giá bộ')->options([
                        'FIXED_SET_PRICE' => 'Giá bộ riêng',
                        'SUM_COMPONENT_PRICES' => 'Tự cộng giá thành phần',
                        'PROMOTIONAL_SET_PRICE' => 'Giá bộ khuyến mại',
                        'QUOTE_ONLY' => 'Liên hệ báo giá',
                    ])->helperText('Không tự cộng giá nếu chọn giá bộ riêng hoặc khuyến mại.')->default('FIXED_SET_PRICE')->required(),
                    self::bundleProductPicker('main_product_id', 'Sản phẩm đại diện')->helperText('Mặc định dùng Product đang chỉnh sửa.')->required(),
                    Select::make('system_id')->label('Hệ thống kỹ thuật (nếu có)')->options(fn () => DB::table('hvac_systems')->pluck('name', 'id')->all()),
                    Toggle::make('retailer_created')->label('Bộ do nhà bán lẻ lập')->helperText('Bật khi bộ được lập theo chính sách bán hàng nội bộ.'),
                    Repeater::make('items')->label('Dàn máy và phụ kiện')->helperText('Thêm dàn lạnh, dàn nóng, panel, điều khiển hoặc phụ kiện tương thích.')->minItems(2)->schema([
                        self::bundleProductPicker('product_id', 'Sản phẩm / SKU')->required(),
                        TextInput::make('quantity')->label('Số lượng')->integer()->minValue(1)->default(1)->required(),
                        Select::make('requiredness')->label('Phạm vi bán')->options(['INCLUDED' => 'Đã bao gồm', 'REQUIRED_SEPARATE' => 'Bắt buộc mua riêng', 'OPTIONAL' => 'Tùy chọn'])->required(),
                        Placeholder::make('compatibility_status')->label('Trạng thái tương thích')->content(function (Get $get): string {
                            $id = $get('product_id');
                            if (! $id) {
                                return 'Chưa chọn thành phần';
                            }
                            $selected = Product::find($id);
                            return $selected && app(HvacCatalogue::class)->verifiedTaxonomy($selected)
                                ? 'Đã xác minh loại sản phẩm. Quan hệ chi tiết cần evidence tương ứng.'
                                : 'Cần xác minh · sẽ không được xuất bản là cấu hình hợp lệ.';
                        }),
                    ]),
                ])->action(function (array $data) use ($product, $catalogue): void {
                    $axes = HvacTaxonomy::fromAdminChoices($data['machine_type'], $data['sell_mode'], $data['component_role'] ?? null);
                    $current = $catalogue->taxonomy($product);
                    if ($current?->status !== 'VERIFIED') {
                        $catalogue->classify($product, $axes, legacyBasis: 'admin_bundle_builder');
                    }
                    if ($data['sell_mode'] === 'individual') {
                        return;
                    }
                    $main = Product::findOrFail((int) $data['main_product_id']);
                    $pricingMode = (string) ($data['pricing_mode'] ?? 'FIXED_SET_PRICE');
                    $systemId = filled($data['system_id'] ?? null) ? (int) $data['system_id'] : null;
                    $items = array_values($data['items']);
                    if ($catalogue->verifiedTaxonomy($product)?->product_kind === 'set'
                        && $catalogue->verifiedTaxonomy($main)) {
                        app(HvacOffers::class)->putBundle($product, $main, $data['code'], $items,
                            (bool) ($data['retailer_created'] ?? false), $systemId, $pricingMode);
                    } else {
                        app(HvacOffers::class)->putDraftBundle($product, $main, $data['code'], $items,
                            (bool) ($data['retailer_created'] ?? false), $systemId, $pricingMode);
                    }
                }),
            self::action('hvac_quick_component', 'Tạo nhanh phụ kiện')
                ->modalDescription('Tạo SKU mới để đưa vào danh sách thành phần. Sản phẩm mới luôn ở trạng thái cần xác minh cho đến khi có evidence.')
                ->schema([
                    TextInput::make('sku')->label('SKU mới')->required()->maxLength(100),
                    TextInput::make('model_code')->label('Mã model')->required()->maxLength(100),
                    TextInput::make('name')->label('Tên phụ kiện')->required()->maxLength(255),
                    Select::make('component_role')->label('Loại phụ kiện')->options([
                        'panel' => 'Mặt nạ / Panel', 'wired_controller' => 'Remote có dây',
                        'wireless_controller' => 'Remote không dây', 'receiver' => 'Receiver',
                        'other_accessory' => 'Phụ kiện khác',
                    ])->required(),
                ])->action(function (array $data) use ($product): void {
                    if (Product::query()->where('sku', $data['sku'])->exists()) {
                        HvacTaxonomy::reject('sku', 'SKU đã tồn tại.');
                    }
                    $component = Product::create([
                        'sku' => $data['sku'], 'model_code' => $data['model_code'], 'name' => $data['name'],
                        'brand_id' => $product->brand_id, 'product_category_id' => $product->product_category_id,
                        'is_active' => true, 'stock_status' => 'contact',
                    ]);
                    app(HvacCatalogue::class)->classify($component, [
                        'product_family' => 'accessory', 'product_kind' => 'component',
                        'component_role' => $data['component_role'], 'sell_mode' => 'individual', 'market_region' => 'VN',
                    ], legacyBasis: 'admin_quick_component');
                }),
            self::action('hvac_item_inventory', 'Tồn khả dụng')
                ->fillForm(fn () => ['available_quantity' => DB::table('hvac_item_inventory')->where('product_id', $product->id)->value('available_quantity')])
                ->schema([TextInput::make('available_quantity')->label('Số lượng')->integer()->minValue(0)->required()])
                ->action(fn (array $data) => app(HvacOffers::class)->setInventory($product, (int) $data['available_quantity'])),
        ])->label('Bộ máy & phụ kiện')->button()->icon('heroicon-o-squares-2x2');
    }

    private static function action(string $name, string $label, bool $review = false): Action
    {
        return Action::make($name)->label($label)->authorize(fn (): bool => (bool) (auth()->user()?->is_active
            && auth()->user()->can('product.edit') && (! $review || auth()->user()->can('catalogue_dossier.review'))));
    }

    private static function productPicker(string $name, string $label, ?Product $subject = null): Select
    {
        return Select::make($name)->label($label)->searchable()
            ->getSearchResultsUsing(function (string $search, Get $get) use ($subject): array {
                $catalogue = app(HvacCatalogue::class);
                $type = (string) $get('claim');
                $from = $subject ? $catalogue->verifiedTaxonomy($subject) : null;

                $needle = '%'.addcslashes(trim($search), '%_\\').'%';

                return Product::query()->where('is_active', true)->when($subject, fn ($q) => $q->whereKeyNot($subject->id))
                    ->where(fn ($query) => $query->where('sku', 'like', $needle)
                        ->orWhere('model_code', 'like', $needle)
                        ->orWhere('name', 'like', $needle))
                    ->limit(30)->get()
                    ->filter(function (Product $product) use ($catalogue, $type, $from): bool {
                        $to = $catalogue->verifiedTaxonomy($product);
                        if (! $to) {
                            return false;
                        }
                        if ($type === 'system_member') {
                            return in_array($to->product_kind, ['equipment', 'component'], true);
                        }

                        return ! str_starts_with($type, 'relation:') || ($from && collect(HvacTaxonomy::REQUIREDNESS)
                            ->contains(fn ($requiredness) => HvacTaxonomy::allowsRelation($from, $to, substr($type, 9), $requiredness)));
                    })->mapWithKeys(function (Product $product) use ($catalogue): array {
                        $taxonomy = $catalogue->verifiedTaxonomy($product);
                        $role = $taxonomy?->component_role ? ' · '.self::roleLabel($taxonomy->component_role) : '';

                        return [$product->id => $product->sku.' · '.$product->model_code.$role];
                    })->all();
            })
            ->getOptionLabelUsing(function ($value): ?string {
                $product = Product::find($value);
                if (! $product) {
                    return null;
                }

                $taxonomy = app(HvacCatalogue::class)->verifiedTaxonomy($product);

                return $product->sku.' · '.$product->model_code.($taxonomy?->component_role ? ' · '.self::roleLabel($taxonomy->component_role) : '');
            });
    }

    private static function bundleProductPicker(string $name, string $label): Select
    {
        return Select::make($name)->label($label)->searchable()->preload(false)
            ->options(fn (Get $get): array => Product::query()->whereKey(array_values(array_filter((array) $get($name))))
                ->get()->mapWithKeys(fn (Product $item): array => [$item->id => $item->sku.' · '.$item->model_code])->all())
            ->getSearchResultsUsing(function (string $search): array {
                $needle = '%'.addcslashes(trim($search), '%_\\').'%';
                return Product::query()->where('is_active', true)
                    ->where(fn ($query) => $query->where('sku', 'like', $needle)
                        ->orWhere('model_code', 'like', $needle)
                        ->orWhere('name', 'like', $needle))
                    ->with(['brand', 'category'])->limit(40)->get()
                    ->sortByDesc(fn (Product $item): int => app(HvacCatalogue::class)->verifiedTaxonomy($item) ? 1 : 0)
                    ->mapWithKeys(function (Product $item): array {
                        $taxonomy = app(HvacCatalogue::class)->verifiedTaxonomy($item);
                        $state = $taxonomy ? 'Đã xác minh' : 'Cần xác minh';
                        return [$item->id => $item->sku.' · '.$item->model_code.' · '.$state];
                    })->all();
            })
            ->getOptionLabelUsing(function ($value): ?string {
                $item = Product::find($value);
                return $item ? $item->sku.' · '.$item->model_code : null;
            });
    }

    private static function machineTypeFor(Product $product, ?object $taxonomy): string
    {
        if ($taxonomy?->system_family === 'vrf') {
            return 'vrf';
        }
        return match ($taxonomy?->form_factor ?? $product->category?->slug) {
            'wall_mounted', 'dieu-hoa-treo-tuong' => 'wall_mounted',
            'cassette', 'cassette_1_way', 'cassette_2_way', 'cassette_4_way', 'cassette_360', 'dieu-hoa-am-tran-cassette' => 'cassette',
            'ducted', 'ducted_low_static', 'ducted_medium_static', 'ducted_high_static', 'dieu-hoa-giau-tran-noi-ong-gio' => 'ducted',
            'floor_standing', 'dieu-hoa-tu-dung' => 'floor_standing',
            default => 'other',
        };
    }

    private static function claims(Product $product): array
    {
        $taxonomy = app(HvacCatalogue::class)->verifiedTaxonomy($product);
        $claims = ['taxonomy' => 'Phân loại HVAC'];
        if (! $taxonomy) {
            return $claims;
        }
        $owner = $taxonomy->component_role ?? ($taxonomy->product_kind === 'system' ? 'system' : $taxonomy->product_family);
        foreach (HvacAttributes::DEFINITIONS as $code => [$label, , , $owners]) {
            if (in_array($owner, $owners, true)) {
                $claims['attribute:'.$code] = $label;
            }
        }
        foreach (HvacTaxonomy::RELATIONS as $relation) {
            $claims['relation:'.$relation] = __('hvac.relations.'.$relation, locale: 'vi');
        }
        if ($taxonomy->product_kind === 'system') {
            $claims['system_member'] = 'Thành phần hệ thống';
        }
        foreach (HvacTaxonomy::warrantyScopes($taxonomy) as $scope) {
            $label = 'hvac.warranty_scope.'.$scope;
            $claims['warranty:'.$scope] = 'Bảo hành · '.(\Illuminate\Support\Facades\Lang::has($label, 'vi') ? __($label, locale: 'vi') : 'Mặt hàng');
        }

        return $claims;
    }

    private static function documents(Product $product): Builder
    {
        return DB::table('hvac_technical_evidence')->where('brand_id', $product->brand_id);
    }

    private static function facts(Product $product): Builder
    {
        return DB::table('hvac_fact_evidence')->where(fn ($query) => $query
            ->where('product_id', $product->id)->orWhereIn('system_id', DB::table('hvac_systems')->select('id')->where('product_id', $product->id)));
    }

    private static function publishFact(Product $product, int $id): void
    {
        DB::transaction(function () use ($product, $id): void {
            $fact = self::facts($product)->where('id', $id)->where('status', 'CANDIDATE')->first();
            if (! $fact) {
                HvacTaxonomy::reject('id', 'Trích dẫn không còn chờ duyệt cho sản phẩm này.');
            }
            $catalogue = app(HvacCatalogue::class);
            app(HvacEvidence::class)->verifyFact($id, auth()->user());
            $value = self::value($fact->value);
            [$type, $code] = array_pad(explode(':', $fact->claim, 2), 2, '');
            $related = $fact->related_product_id ? Product::find($fact->related_product_id) : null;
            $conditionSku = is_array($value) ? data_get($value, 'condition.sku') : null;
            $condition = $conditionSku ? Product::query()->where('sku', $conditionSku)->first() : null;

            match ($type) {
                'taxonomy' => $catalogue->classify($product, (array) $value, $id),
                'attribute' => $catalogue->putAttribute($code, $value, $id, $fact->system_id ? null : $product, $fact->system_id),
                'warranty' => $catalogue->putWarranty($product, $code, (int) $value, $id),
                'relation' => $related && is_array($value) ? $catalogue->recordCompatibility($product, $related, $code,
                    (string) ($value['requiredness'] ?? ''), $id, $condition) : HvacTaxonomy::reject('id', 'Thiếu model hoặc dữ liệu quan hệ.'),
                'system_member' => $fact->system_id && $related && is_array($value) ? $catalogue->addSystemMember((int) $fact->system_id,
                    $related, (int) ($value['quantity'] ?? 0), (string) ($value['requiredness'] ?? ''), $id) : HvacTaxonomy::reject('id', 'Thiếu tổ hợp hoặc thành phần.'),
                default => HvacTaxonomy::reject('claim', 'Tuyên bố này chưa có thao tác áp dụng.'),
            };
        });
    }

    private static function axisLabel(string $axis): string
    {
        return [
            'product_family' => 'Nhóm sản phẩm',
            'product_kind' => 'Loại mặt hàng',
            'system_family' => 'Dòng hệ thống',
            'component_role' => 'Vai trò thành phần',
            'form_factor' => 'Kiểu máy / kiểu lắp đặt',
            'sell_mode' => 'Hình thức bán',
        ][$axis] ?? $axis;
    }

    private static function axisHelp(string $axis): ?string
    {
        return [
            'product_family' => 'Chọn nhóm tổng quát của sản phẩm.',
            'product_kind' => 'Thiết bị chính, thành phần, bộ bán hoặc hệ thống.',
            'system_family' => 'Chọn khi sản phẩm thuộc một dòng hệ thống cụ thể.',
            'component_role' => 'Chọn vai trò như dàn lạnh, dàn nóng hoặc phụ kiện.',
            'form_factor' => 'Kiểu máy thực tế; để trống nếu không áp dụng.',
            'sell_mode' => 'Cách sản phẩm được bán: riêng lẻ, trọn bộ, cấu hình hoặc báo giá.',
        ][$axis] ?? null;
    }

    private static function localizedOptions(string $axis, array $options): array
    {
        $labels = [
            'product_family' => [
                'air_conditioning' => 'Điều hòa không khí',
                'air_purification' => 'Lọc không khí',
                'ventilation' => 'Thông gió',
                'accessory' => 'Phụ kiện',
                'consumable' => 'Vật tư tiêu hao',
                'installation' => 'Lắp đặt / dịch vụ',
            ],
            'product_kind' => [
                'equipment' => 'Thiết bị chính',
                'component' => 'Thành phần',
                'set' => 'Bộ sản phẩm',
                'system' => 'Hệ thống kỹ thuật',
                'service' => 'Dịch vụ',
            ],
            'system_family' => [
                'single_split' => 'Một dàn lạnh - một dàn nóng',
                'multi_split' => 'Multi / nhiều dàn lạnh',
                'vrf' => 'VRV / VRF',
                'packaged' => 'Máy nguyên cụm',
                'air_purifier' => 'Lọc không khí',
                'erv' => 'Thông gió ERV',
                'hrv' => 'Thông gió HRV',
                'fresh_air' => 'Cấp gió tươi',
                'ventilation' => 'Thông gió',
            ],
            'component_role' => [
                'indoor' => 'Dàn lạnh',
                'outdoor' => 'Dàn nóng',
                'panel' => 'Mặt nạ / panel',
                'wired_controller' => 'Điều khiển có dây',
                'wireless_controller' => 'Điều khiển không dây',
                'receiver' => 'Bộ nhận tín hiệu',
                'central_controller' => 'Điều khiển trung tâm',
                'bms_gateway' => 'Gateway BMS',
                'wifi_kit' => 'Bộ Wi-Fi',
                'branch_joint' => 'Bộ chia gas',
                'filter' => 'Màng lọc',
                'other_accessory' => 'Phụ kiện khác',
                'purifier' => 'Thiết bị lọc không khí',
                'ventilator' => 'Thiết bị thông gió',
                'installation' => 'Hạng mục lắp đặt',
            ],
            'form_factor' => [
                'wall_mounted' => 'Treo tường',
                'cassette' => 'Âm trần Cassette',
                'cassette_1_way' => 'Cassette 1 hướng thổi',
                'cassette_2_way' => 'Cassette 2 hướng thổi',
                'cassette_4_way' => 'Cassette 4 hướng thổi',
                'cassette_360' => 'Cassette 360°',
                'ducted' => 'Giấu trần nối ống gió',
                'ducted_low_static' => 'Giấu trần áp suất thấp',
                'ducted_medium_static' => 'Giấu trần áp suất trung bình',
                'ducted_high_static' => 'Giấu trần áp suất cao',
                'ceiling_suspended' => 'Áp trần',
                'floor_standing' => 'Tủ đứng',
                'floor_console' => 'Đặt sàn / console',
            ],
            'sell_mode' => [
                'individual' => 'Bán riêng lẻ',
                'included_only' => 'Chỉ bán kèm',
                'complete_set' => 'Bán trọn bộ',
                'configurable' => 'Bộ có thể cấu hình',
                'quote_only' => 'Liên hệ báo giá',
                'service' => 'Dịch vụ',
            ],
        ][$axis] ?? [];

        return collect($options)->mapWithKeys(fn (string $value): array => [$value => $labels[$value] ?? $value])->all();
    }

    private static function roleLabel(string $role): string
    {
        return [
            'indoor' => 'Dàn lạnh',
            'outdoor' => 'Dàn nóng',
            'panel' => 'Panel',
            'wired_controller' => 'Điều khiển có dây',
            'wireless_controller' => 'Điều khiển không dây',
            'receiver' => 'Bộ nhận',
            'central_controller' => 'Điều khiển trung tâm',
            'bms_gateway' => 'Gateway BMS',
            'wifi_kit' => 'Bộ Wi-Fi',
            'branch_joint' => 'Branch joint',
            'filter' => 'Lọc gió',
            'ventilator' => 'Thiết bị thông gió',
            'other_accessory' => 'Phụ kiện khác',
        ][$role] ?? $role;
    }

    private static function value(string $input): mixed
    {
        try {
            return json_decode($input, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            HvacTaxonomy::reject('value', 'Giá trị phải là JSON hợp lệ.');
        }
    }
}
