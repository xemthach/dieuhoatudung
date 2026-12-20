<?php

namespace App\Services\Catalogue;

use App\Models\Product;

final class HvacLegacyMapping
{
    private const FACTORS = [
        'dieu-hoa-treo-tuong' => 'wall_mounted',
        'dieu-hoa-am-tran-cassette' => 'cassette',
        'dieu-hoa-giau-tran-noi-ong-gio' => 'ducted',
        'dieu-hoa-ap-tran' => 'ceiling_suspended',
        'dieu-hoa-dat-san-ap-tran' => null,
        'dieu-hoa-tu-dung' => 'floor_standing',
    ];

    public function run(HvacCatalogue $catalogue, bool $apply): array
    {
        $counts = array_fill_keys(array_keys(self::FACTORS), 0);
        foreach (Product::query()->with('category')->whereNotIn('id', fn ($query) => $query
            ->select('product_id')->from('hvac_product_taxonomies'))->lazyById() as $product) {
            $slug = $product->category?->slug;
            if (! $slug || ! array_key_exists($slug, self::FACTORS)) {
                continue;
            }
            $counts[$slug]++;
            if ($apply) {
                $catalogue->classify($product, [
                    'product_family' => 'air_conditioning', 'product_kind' => 'equipment',
                    'form_factor' => self::FACTORS[$slug], 'sell_mode' => 'quote_only',
                ], legacyBasis: 'category:'.$slug);
            }
        }

        return $counts;
    }
}
