<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Services\Product\PromotionPriceResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Schema;
use stdClass;

final class HvacOffers
{
    public function __construct(
        private readonly HvacCatalogue $catalogue,
        private readonly PromotionPriceResolver $prices,
    ) {}

    public function bundle(Product $offer): ?stdClass
    {
        if (! HvacCatalogue::schemaReady()) {
            return null;
        }

        return DB::table('hvac_bundles')->where('product_id', $offer->id)->first();
    }

    public function putBundle(Product $offer, Product $main, string $code, array $items, bool $retailerCreated, ?int $systemId = null, string $pricingMode = 'FIXED_SET_PRICE'): void
    {
        $current = $this->bundle($offer);
        $uniqueCode = Rule::unique('hvac_bundles', 'code');
        if ($current) {
            $uniqueCode->ignore($current->id);
        }
        $validated = validator(compact('code', 'items', 'pricingMode'), [
            'code' => ['required', 'alpha_dash:ascii', 'max:120', $uniqueCode],
            'pricingMode' => ['required', Rule::in(['FIXED_SET_PRICE', 'SUM_COMPONENT_PRICES', 'PROMOTIONAL_SET_PRICE', 'QUOTE_ONLY'])],
            'items' => ['required', 'array', 'list', 'min:2', 'max:40'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.requiredness' => ['required', Rule::in(['INCLUDED', 'REQUIRED_SEPARATE', 'OPTIONAL'])],
        ])->validate();
        $taxonomy = $this->catalogue->verifiedTaxonomy($offer);
        if ($taxonomy?->product_kind !== 'set' || $taxonomy->sell_mode !== 'complete_set'
            || ! $this->catalogue->verifiedTaxonomy($main)) {
            HvacTaxonomy::reject('bundle', 'Cần SKU riêng đã xác minh cho bộ bán và mặt hàng chính.');
        }
        $system = $systemId === null ? null : DB::table('hvac_systems')->find($systemId);
        if ($systemId !== null && (! $system || ! $this->catalogue->systemMembers($systemId)->contains(fn ($item) => $item['product']->is($main)))) {
            HvacTaxonomy::reject('system_id', 'Mặt hàng chính chưa được xác minh trong tổ hợp này.');
        }
        $rows = collect($validated['items'])->keyBy('product_id');
        $included = $rows->where('requiredness', 'INCLUDED');
        if ((! $offer->is($main) && $rows->has($offer->id)) || ! $included->has($main->id) || $included->count() < 2) {
            HvacTaxonomy::reject('items', 'Cần ít nhất hai mặt hàng giao kèm, trong đó có mặt hàng chính.');
        }
        $allow = $this->bundleMembers($main, $systemId, $included->keys()->all());
        if ($rows->keys()->diff($allow->keys())->isNotEmpty()) {
            HvacTaxonomy::reject('items', 'Có thành phần chưa được xác minh trong cấu hình này.');
        }

        DB::transaction(function () use ($offer, $main, $code, $rows, $retailerCreated, $systemId, $pricingMode): void {
            Product::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            DB::table('hvac_bundles')->updateOrInsert(['product_id' => $offer->id], [
                'main_product_id' => $main->id, 'system_id' => $systemId, 'code' => $code,
                'market_region' => HvacEvidence::SITE_MARKET, 'retailer_created' => $retailerCreated,
                'pricing_mode' => $pricingMode,
                'verification_status' => 'VERIFIED',
                'created_at' => $this->bundle($offer)?->created_at ?? now(), 'updated_at' => now(),
            ]);
            $bundleId = $this->bundle($offer)->id;
            DB::table('hvac_bundle_items')->where('bundle_id', $bundleId)->whereNotIn('product_id', $rows->keys())->delete();
            DB::table('hvac_bundle_items')->upsert($rows->map(fn ($row) => $row + [
                'bundle_id' => $bundleId, 'created_at' => now(), 'updated_at' => now(),
            ])->values()->all(), ['bundle_id', 'product_id'], ['quantity', 'requiredness', 'updated_at']);
        });
    }

    public function putDraftBundle(Product $offer, Product $main, string $code, array $items, bool $retailerCreated, ?int $systemId = null, string $pricingMode = 'FIXED_SET_PRICE'): void
    {
        if (! HvacCatalogue::schemaReady()) {
            HvacTaxonomy::reject('bundle', 'Catalogue HVAC chưa sẵn sàng.');
        }
        $validated = validator(compact('code', 'items', 'pricingMode'), [
            'code' => ['required', 'alpha_dash:ascii', 'max:120'],
            'pricingMode' => ['required', Rule::in(['FIXED_SET_PRICE', 'SUM_COMPONENT_PRICES', 'PROMOTIONAL_SET_PRICE', 'QUOTE_ONLY'])],
            'items' => ['required', 'array', 'list', 'min:2', 'max:40'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.requiredness' => ['required', Rule::in(['INCLUDED', 'REQUIRED_SEPARATE', 'OPTIONAL'])],
        ])->validate();
        $rows = collect($validated['items'])->keyBy('product_id');
        if (! $rows->has($main->id) || $rows->where('requiredness', 'INCLUDED')->count() < 2) {
            HvacTaxonomy::reject('items', 'Cần ít nhất dàn máy chính và một thành phần trong bộ.');
        }
        DB::transaction(function () use ($offer, $main, $code, $rows, $retailerCreated, $systemId, $pricingMode): void {
            Product::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $current = $this->bundle($offer);
            DB::table('hvac_bundles')->updateOrInsert(['product_id' => $offer->id], [
                'main_product_id' => $main->id,
                'system_id' => $systemId,
                'code' => $code,
                'market_region' => HvacEvidence::SITE_MARKET,
                'retailer_created' => $retailerCreated,
                'pricing_mode' => $pricingMode,
                'verification_status' => 'CANDIDATE',
                'created_at' => $current?->created_at ?? now(),
                'updated_at' => now(),
            ]);
            $bundleId = $this->bundle($offer)->id;
            DB::table('hvac_bundle_items')->where('bundle_id', $bundleId)->whereNotIn('product_id', $rows->keys())->delete();
            DB::table('hvac_bundle_items')->upsert($rows->map(fn ($row) => $row + [
                'bundle_id' => $bundleId, 'created_at' => now(), 'updated_at' => now(),
            ])->values()->all(), ['bundle_id', 'product_id'], ['quantity', 'requiredness', 'updated_at']);
        });
    }

    public function availability(Product $offer): ?array
    {
        $bundle = $this->bundle($offer);
        $taxonomy = $this->catalogue->verifiedTaxonomy($offer);
        if ($bundle === null && $taxonomy?->product_kind !== 'set') {
            return null;
        }
        $main = $bundle ? Product::query()->where('is_active', true)->find($bundle->main_product_id) : null;
        $verificationStatus = (string) ($bundle->verification_status ?? 'VERIFIED');
        if ($bundle && $verificationStatus !== 'VERIFIED') {
            $rows = DB::table('hvac_bundle_items')->where('bundle_id', $bundle->id)->orderBy('id')->get();
            $products = Product::query()->where('is_active', true)->whereKey($rows->pluck('product_id')->all())->get()->keyBy('id');
            $items = $rows->map(function (stdClass $row) use ($products): ?array {
                $item = $products->get($row->product_id);
                if (! $item) {
                    return null;
                }
                $taxonomy = $this->catalogue->taxonomy($item);
                return [
                    'product' => $item,
                    'quantity' => (int) $row->quantity,
                    'requiredness' => $row->requiredness,
                    'component_role' => $taxonomy?->component_role,
                    'form_factor' => $taxonomy?->form_factor,
                    'stock' => $this->itemQuantity($item),
                    'price' => $this->prices->resolve($item)['final_price'],
                    'evidence' => null,
                ];
            })->filter()->values();
            return [
                'complete' => false,
                'items' => $items,
                'stock' => null,
                'retailer_created' => (bool) $bundle->retailer_created,
                'pricing_mode' => (string) ($bundle->pricing_mode ?? 'FIXED_SET_PRICE'),
                'set_price' => null,
                'price_includes_vat' => (bool) $this->prices->resolve($offer)['price_includes_vat'],
                'verification_status' => $verificationStatus,
            ];
        }
        if (! $main || ! $this->catalogue->verifiedTaxonomy($main) || $taxonomy?->product_kind !== 'set') {
            return [
                'complete' => false,
                'items' => collect(),
                'stock' => null,
                'retailer_created' => false,
                'pricing_mode' => (string) ($bundle->pricing_mode ?? 'FIXED_SET_PRICE'),
                'set_price' => null,
                'price_includes_vat' => (bool) $this->prices->resolve($offer)['price_includes_vat'],
            ];
        }

        $rows = DB::table('hvac_bundle_items')->where('bundle_id', $bundle->id)->orderBy('id')->get();
        $systemId = $bundle->system_id ? (int) $bundle->system_id : null;
        $included = $rows->where('requiredness', 'INCLUDED')->keyBy('product_id');
        $allowed = $this->bundleMembers($main, $systemId, $included->keys()->all());
        $stock = DB::table('hvac_item_inventory')->whereIn('product_id', $allowed->keys())->pluck('available_quantity', 'product_id');
        $items = $rows->map(function (stdClass $row) use ($allowed, $stock): ?array {
            $member = $allowed->get($row->product_id);
            if (! $member) {
                return null;
            }

            $memberTaxonomy = $this->catalogue->verifiedTaxonomy($member['product']);

            return array_replace($member, [
                'must_include' => $member['requiredness'] !== 'OPTIONAL',
                'required_quantity' => $member['quantity'],
                'quantity' => (int) $row->quantity, 'requiredness' => $row->requiredness,
                'component_role' => $memberTaxonomy?->component_role,
                'form_factor' => $memberTaxonomy?->form_factor,
                'stock' => $stock->get($row->product_id) === null ? null : (int) $stock->get($row->product_id),
                'price' => $this->prices->resolve($member['product'])['final_price'],
            ]);
        })->filter()->values();
        $mandatory = $allowed->filter(fn ($member) => $member['requiredness'] !== 'OPTIONAL');
        $complete = $included->count() >= 2 && $included->has($main->id)
            && $rows->count() === $items->count()
            && ($systemId === null || $this->isCompleteSystem($systemId))
            && $mandatory->every(fn ($member, $id) => (int) ($included->get($id)?->quantity ?? 0) >= $member['quantity']);
        $units = $items->where('requiredness', 'INCLUDED')->map(fn ($item) => $item['stock'] === null
            ? null : intdiv($item['stock'], $item['quantity']));
        $available = $units->containsStrict(0) ? 0 : ($units->containsStrict(null) ? null : $units->min());

        $pricingMode = (string) ($bundle->pricing_mode ?? 'FIXED_SET_PRICE');
        $priceIncludesVat = (bool) $this->prices->resolve($offer)['price_includes_vat'];
        $availability = [
            'complete' => $complete,
            'items' => $items,
            'stock' => $complete ? $available : null,
            'retailer_created' => (bool) $bundle->retailer_created,
            'pricing_mode' => $pricingMode,
            'set_price' => null,
            'price_includes_vat' => $priceIncludesVat,
            'verification_status' => $verificationStatus,
        ];
        $availability['set_price'] = $complete ? $this->bundlePrice($offer, $availability) : null;

        return $availability;
    }

    public function setInventory(Product $product, int $available): void
    {
        if ($available < 0 || $available > 4294967295) {
            HvacTaxonomy::reject('available_quantity', 'Tồn khả dụng phải là số nguyên không âm.');
        }
        DB::table('hvac_item_inventory')->upsert([[
            'product_id' => $product->id, 'available_quantity' => $available, 'created_at' => now(), 'updated_at' => now(),
        ]], ['product_id'], ['available_quantity', 'updated_at']);
    }

    public function itemQuantity(Product $product): ?int
    {
        $quantity = DB::table('hvac_item_inventory')->where('product_id', $product->id)->value('available_quantity');

        return $quantity === null ? null : (int) $quantity;
    }

    public function selectedConfiguration(Product $root, array $selected): array
    {
        $ids = validator(['ids' => $selected], [
            'ids' => ['array', 'list', 'max:20'], 'ids.*' => ['integer', 'min:1', 'distinct'],
        ])->validate()['ids'];
        $ids = array_map('intval', $ids);
        $allow = $this->configurationMembers($root, $ids);
        if (array_diff($ids, $allow->keys()->all()) !== []) {
            HvacTaxonomy::reject('configuration_items', 'Có thành phần chưa được xác minh cho sản phẩm đã chọn.');
        }

        return $allow->reject(fn ($item) => $item['requiredness'] === 'OPTIONAL' && ! in_array($item['product']->id, $ids, true))
            ->map(fn ($item) => [
                'product_id' => $item['product']->id, 'sku' => $item['product']->sku, 'model_code' => $item['product']->model_code,
                'quantity' => $item['quantity'], 'requiredness' => $item['requiredness'],
                'evidence' => $item['evidence']['reference'] ?? null,
            ])->values()->all();
    }

    /** @return array{pricing_mode: string, set_price: ?float, price_includes_vat: bool, regular_price: ?float, sale_price: ?float}|null */
    public function pricing(Product $offer): ?array
    {
        $bundle = $this->availability($offer);
        if ($bundle === null) {
            return null;
        }

        $resolved = $this->prices->resolve($offer);
        $amount = $bundle['complete'] ? $this->bundlePrice($offer, $bundle) : null;

        return [
            'pricing_mode' => $bundle['pricing_mode'],
            'set_price' => $amount,
            'price_includes_vat' => $resolved['price_includes_vat'],
            'regular_price' => $bundle['complete'] && $bundle['pricing_mode'] === 'SUM_COMPONENT_PRICES'
                ? $amount
                : $resolved['regular_price'],
            'sale_price' => $bundle['complete'] && $bundle['pricing_mode'] === 'SUM_COMPONENT_PRICES'
                ? null
                : $resolved['sale_price'],
        ];
    }

    public function quoteSnapshot(Product $product, array $selected): ?array
    {
        $bundle = $this->availability($product);
        if ($bundle !== null) {
            if ($selected !== []) {
                HvacTaxonomy::reject('configuration_items', 'Thành phần của bộ bán đã được xác định theo SKU.');
            }
            if (! $bundle['complete']) {
                return ['type' => 'bundle_pending', 'stock' => null, 'set_price' => null, 'items' => []];
            }

            $price = $this->bundlePrice($product, $bundle);
            $resolvedOfferPrice = $this->prices->resolve($product);

            return [
                'type' => 'bundle',
                'stock' => $bundle['stock'],
                'pricing_mode' => $bundle['pricing_mode'],
                'set_price' => $price,
                'price_includes_vat' => $resolvedOfferPrice['price_includes_vat'],
                'items' => $bundle['items']->where('requiredness', 'INCLUDED')->map(fn ($item) => [
                    'product_id' => $item['product']->id,
                    'sku' => $item['product']->sku,
                    'model_code' => $item['product']->model_code,
                    'quantity' => $item['quantity'],
                    'requiredness' => $item['requiredness'],
                    'evidence' => $item['evidence']['reference'] ?? null,
                ])->values()->all(),
            ];
        }

        $items = $this->selectedConfiguration($product, $selected);

        return $items === [] ? null : ['type' => 'configuration', 'items' => $items];
    }

    private function bundlePrice(Product $offer, array $bundle): ?float
    {
        return match ($bundle['pricing_mode']) {
            'QUOTE_ONLY' => null,
            'SUM_COMPONENT_PRICES' => (float) $bundle['items']
                ->where('requiredness', 'INCLUDED')
                ->sum(fn (array $item): float => ($item['price'] ?? 0) * (int) $item['quantity']),
            'FIXED_SET_PRICE', 'PROMOTIONAL_SET_PRICE' => $this->prices->resolve($offer)['final_price'],
            default => null,
        };
    }

    public function configurationMembers(Product $root, array $selected = []): Collection
    {
        if (! HvacCatalogue::schemaReady()) {
            return collect();
        }

        $members = collect();
        $pending = [$root];
        $systemId = DB::table('hvac_systems')->where('product_id', $root->id)->value('id');
        if ($systemId && $this->catalogue->verifiedTaxonomy($root)?->product_kind === 'system') {
            $members = $this->catalogue->systemMembers((int) $systemId)->keyBy(fn ($item) => $item['product']->id);
            if (! $this->isCompleteSystem((int) $systemId)) {
                return collect();
            }
            foreach ($members as $member) {
                if ($member['requiredness'] !== 'OPTIONAL' || in_array($member['product']->id, $selected, true)) {
                    $pending[] = $member['product'];
                }
            }
        }
        $visited = [];
        while ($pending !== []) {
            $product = array_shift($pending);
            if (isset($visited[$product->id])) {
                continue;
            }
            $visited[$product->id] = true;
            foreach ($this->catalogue->compatibilities($product) as $edge) {
                $other = $edge['product'];
                if ($other->is($root) || ! self::appliesToConfiguration($edge)
                    || ($edge['condition_id'] && ! in_array($edge['condition_id'], $selected, true))) {
                    continue;
                }
                $requiredness = $edge['requiredness'] === 'CONDITIONAL' ? 'REQUIRED_SEPARATE' : $edge['requiredness'];
                if (! $members->has($other->id) || $members[$other->id]['requiredness'] === 'OPTIONAL') {
                    $members->put($other->id, ['product' => $other, 'quantity' => 1, 'requiredness' => $requiredness, 'evidence' => $edge['evidence']]);
                }
                if ($requiredness !== 'OPTIONAL' || in_array($other->id, $selected, true)) {
                    $pending[] = $other;
                }
            }
        }

        return $members;
    }

    private function bundleMembers(Product $main, ?int $systemId, array $included): Collection
    {
        $members = $this->configurationMembers($main, $included);
        if ($systemId !== null) {
            $members = $members->replace($this->catalogue->systemMembers($systemId)->keyBy(fn ($item) => $item['product']->id));
        }

        return $members->put($main->id, ['product' => $main, 'quantity' => 1, 'requiredness' => 'INCLUDED', 'evidence' => null]);
    }

    private function isCompleteSystem(int $systemId): bool
    {
        $declaredRequired = DB::table('hvac_system_members')->where('system_id', $systemId)
            ->whereIn('requiredness', ['INCLUDED', 'REQUIRED_SEPARATE'])->count();
        $publishedRequired = $this->catalogue->systemMembers($systemId)
            ->whereIn('requiredness', ['INCLUDED', 'REQUIRED_SEPARATE'])->count();

        return $publishedRequired > 0 && $declaredRequired === $publishedRequired;
    }

    private static function appliesToConfiguration(array $edge): bool
    {
        return match ($edge['relation']) {
            'REQUIRES', 'CONTROLLED_BY' => $edge['from_subject'],
            'OPTIONAL_FOR', 'INCLUDED_WITH', 'RECEIVER_FOR', 'PANEL_FOR', 'FILTER_FOR' => ! $edge['from_subject'],
            default => false,
        };
    }
}
