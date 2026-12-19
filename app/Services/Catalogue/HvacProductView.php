<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Services\Product\PromotionPriceResolver;
use Illuminate\Support\Facades\DB;

final class HvacProductView
{
    public function __construct(
        private readonly HvacCatalogue $catalogue,
        private readonly HvacOffers $offers,
        private readonly HvacVariants $variants,
        private readonly PromotionPriceResolver $prices,
    ) {}

    public function forProduct(Product $product): array
    {
        if (! HvacCatalogue::schemaReady()) {
            return [
                'taxonomy' => null,
                'attributes' => collect(),
                'configuration' => collect(),
                'relations' => collect(),
                'bundle' => null,
                'item_stock' => null,
                'warranties' => collect(),
                'variant' => null,
            ];
        }

        $taxonomy = $this->catalogue->verifiedTaxonomy($product);
        $system = $taxonomy?->product_kind === 'system'
            ? DB::table('hvac_systems')->where('product_id', $product->id)->first()
            : null;
        $members = $this->offers->configurationMembers($product)->values();
        $stock = DB::table('hvac_item_inventory')
            ->whereIn('product_id', $members->pluck('product.id')->unique())->pluck('available_quantity', 'product_id');
        $withStock = fn ($item) => $item + ['stock' => $stock->get($item['product']->id)];
        $availability = $this->offers->availability($product);
        $variant = $this->variants->forProduct($product);

        return [
            'taxonomy' => $taxonomy,
            'attributes' => $system ? $this->catalogue->attributes(systemId: $system->id) : $this->catalogue->attributes($product),
            'configuration' => $members->map($withStock),
            'relations' => $this->catalogue->compatibilities($product),
            'bundle' => $availability,
            'item_stock' => $taxonomy ? $this->offers->itemQuantity($product) : null,
            'warranties' => $this->catalogue->warranties($product),
            'variant' => $variant,
        ];
    }

    public function itemPrice(Product $product): ?float
    {
        return $this->prices->resolve($product)['final_price'];
    }

    public static function supportsLegacyCapacity(?object $taxonomy): bool
    {
        return $taxonomy === null || ($taxonomy->product_family === 'air_conditioning'
            && $taxonomy->product_kind === 'equipment');
    }
}
