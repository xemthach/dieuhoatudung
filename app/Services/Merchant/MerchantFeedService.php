<?php

namespace App\Services\Merchant;

use App\Models\Product;
use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacOffers;
use App\Services\Catalogue\HvacVariants;
use App\Services\Product\PromotionPriceResolver;
use Illuminate\Support\Collection;

/**
 * Google Merchant Center feed generator.
 * Generates RSS 2.0 / Atom feed in Google Shopping XML format.
 */
class MerchantFeedService
{
    public function __construct(private PromotionPriceResolver $priceResolver) {}

    /**
     * Generate the full Google Merchant XML feed.
     */
    public function generateXml(): string
    {
        $products = $this->getEligibleProducts();
        $siteName = setting('general.site_name', config('app.name', ''));
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">'."\n";
        $xml .= "<channel>\n";
        $xml .= '  <title>'.$this->escape($siteName)."</title>\n";
        $xml .= "  <link>{$siteUrl}</link>\n";
        $xml .= '  <description>'.$this->escape($siteName.' - Product Feed')."</description>\n";

        foreach ($products as $product) {
            $xml .= $this->buildItem($product, $siteUrl);
        }

        $xml .= "</channel>\n</rss>";

        return $xml;
    }

    /**
     * Get products eligible for the merchant feed.
     * Excludes: inactive, no price, placeholder images.
     */
    protected function getEligibleProducts(): Collection
    {
        return Product::with(['brand', 'category'])
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNotNull('regular_price')->where('regular_price', '>', 0)
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('sale_price')->where('sale_price', '>', 0);
                    });
            })
            ->whereNotNull('main_image')
            ->where('main_image', '!=', '')
            ->get()
            ->filter(fn (Product $product) => filled(media_url($product->main_image)))
            ->filter(function (Product $product): bool {
                $taxonomy = app(HvacCatalogue::class)->verifiedTaxonomy($product);
                $bundle = app(HvacOffers::class)->availability($product);

                $bundlePricing = $bundle === null ? null : app(HvacOffers::class)->pricing($product);
                $price = $bundlePricing['set_price'] ?? $this->priceResolver->resolve($product)['final_price'];

                return ! in_array($taxonomy?->sell_mode, ['included_only', 'configurable', 'quote_only', 'service'], true)
                    && ($bundle === null || ($bundle['complete'] && $bundle['stock'] !== null))
                    && $price !== null && $price > 0;
            })
            ->values();
    }

    /**
     * Build a single <item> element.
     */
    protected function buildItem(Product $product, string $siteUrl): string
    {
        $price = $this->priceResolver->resolve($product);
        $bundlePricing = app(HvacOffers::class)->pricing($product);
        if ($bundlePricing !== null) {
            if ($bundlePricing['pricing_mode'] === 'QUOTE_ONLY' || $bundlePricing['set_price'] === null) {
                return '';
            }

            $price['regular_price'] = $bundlePricing['regular_price'];
            $price['sale_price'] = $bundlePricing['sale_price'];
            $price['final_price'] = $bundlePricing['set_price'];
            $price['has_discount'] = $price['regular_price'] !== null
                && $price['sale_price'] !== null
                && $price['sale_price'] < $price['regular_price'];
        }
        $productUrl = route('product.show', $product->slug);
        $imageUrl = media_url($product->main_image);
        $condition = filled($product->condition) ? (string) $product->condition : null;
        $availability = $this->mapAvailability($product->stock_status?->value ?? $product->stock_status);
        $bundle = app(HvacOffers::class)->availability($product);
        if ($bundle !== null) {
            $availability = $bundle['stock'] > 0 ? 'in_stock' : 'out_of_stock';
        } elseif (app(HvacCatalogue::class)->verifiedTaxonomy($product)) {
            $quantity = app(HvacOffers::class)->itemQuantity($product);
            if ($quantity !== null) {
                $availability = $quantity > 0 ? 'in_stock' : 'out_of_stock';
            }
        }

        $xml = "  <item>\n";
        $xml .= "    <g:id>{$product->id}</g:id>\n";
        $xml .= '    <g:title>'.$this->escape($product->merchant_title ?? $product->name)."</g:title>\n";
        $xml .= '    <g:description>'.$this->escape($product->merchant_description ?? $product->short_description ?? $product->seo_description ?? $product->name)."</g:description>\n";
        $xml .= '    <g:link>'.$this->escape($productUrl)."</g:link>\n";
        $xml .= '    <g:image_link>'.$this->escape((string) $imageUrl)."</g:image_link>\n";

        // Additional images
        $gallery = $product->gallery_json ?? [];
        if (is_array($gallery)) {
            foreach (array_slice($gallery, 0, 10) as $img) {
                if ($url = media_url($img)) $xml .= '    <g:additional_image_link>'.$this->escape($url)."</g:additional_image_link>\n";
            }
        }

        if ($condition !== null) $xml .= '    <g:condition>'.$this->escape($condition)."</g:condition>\n";
        if ($availability !== null) $xml .= '    <g:availability>'.$this->escape($availability)."</g:availability>\n";
        if ($bundle !== null && $bundle['retailer_created']) {
            $xml .= "    <g:is_bundle>yes</g:is_bundle>\n";
        }
        if ($variant = app(HvacVariants::class)->forProduct($product)) {
            $xml .= '    <g:item_group_id>'.$this->escape($variant['code'])."</g:item_group_id>\n";
            $axis = $variant['axis'];
            $xml .= "    <g:{$axis}>".$this->escape($variant['label'])."</g:{$axis}>\n";
        }
        $merchantPrice = $price['regular_price'] ?? $price['final_price'];
        $xml .= '    <g:price>'.number_format($merchantPrice, 0, '.', '')." VND</g:price>\n";

        // Sale price
        if ($price['has_discount']) {
            $xml .= '    <g:sale_price>'.number_format($price['sale_price'], 0, '.', '')." VND</g:sale_price>\n";

            if ($price['promotion_start_at'] && $price['promotion_end_at']) {
                $xml .= '    <g:sale_price_effective_date>'
                    .$price['promotion_start_at']->toIso8601String()
                    .'/'
                    .$price['promotion_end_at']->toIso8601String()
                    ."</g:sale_price_effective_date>\n";
            }
        }

        // Brand
        if ($product->brand) {
            $xml .= '    <g:brand>'.$this->escape($product->brand->name)."</g:brand>\n";
        }

        // MPN (from model_code)
        if (! empty($product->model_code) && (bool) ($product->model_is_mpn ?? false)) {
            $xml .= '    <g:mpn>'.$this->escape($product->model_code)."</g:mpn>\n";
        }

        // GTIN
        if (! empty($product->gtin)) {
            $xml .= '    <g:gtin>'.$this->escape($product->gtin)."</g:gtin>\n";
        }

        // Identifier exists
        if ($product->identifier_exists !== null || ! empty($product->gtin)) {
            $identifierExists = (bool) $product->identifier_exists || ! empty($product->gtin);
            $xml .= '    <g:identifier_exists>'.($identifierExists ? 'true' : 'false')."</g:identifier_exists>\n";
        }

        // Google Product Category
        if (! empty($product->google_product_category)) {
            $xml .= '    <g:google_product_category>'.$this->escape($product->google_product_category)."</g:google_product_category>\n";
        }

        // Product type
        if (! empty($product->product_type)) {
            $xml .= '    <g:product_type>'.$this->escape($product->product_type)."</g:product_type>\n";
        } elseif ($product->category) {
            $xml .= '    <g:product_type>Điều Hòa > '.$this->escape($product->category->name)."</g:product_type>\n";
        }

        // Shipping weight
        if (! empty($product->shipping_weight)) {
            $xml .= '    <g:shipping_weight>'.$this->escape($product->shipping_weight)."</g:shipping_weight>\n";
        }

        // Custom labels
        for ($i = 0; $i <= 4; $i++) {
            $field = "custom_label_{$i}";
            if (! empty($product->$field)) {
                $xml .= "    <g:custom_label_{$i}>".$this->escape($product->$field)."</g:custom_label_{$i}>\n";
            }
        }

        $xml .= "  </item>\n";

        return $xml;
    }

    /**
     * Map stock status to Google Merchant availability.
     */
    protected function mapAvailability(?string $status): ?string
    {
        return match ($status) {
            'in_stock' => 'in_stock',
            'out_of_stock' => 'out_of_stock',
            'pre_order' => 'preorder',
            'contact' => 'in_stock',
            default => null,
        };
    }

    /**
     * Escape XML special characters.
     */
    protected function escape(string $text): string
    {
        return htmlspecialchars(strip_tags($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Get feed diagnostics.
     */
    public function getDiagnostics(): array
    {
        $total = Product::where('is_active', true)->count();
        $eligible = $this->getEligibleProducts()->count();
        $noPrice = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('regular_price')->orWhere('regular_price', 0);
            })
            ->where(function ($q) {
                $q->whereNull('sale_price')->orWhere('sale_price', 0);
            })
            ->count();
        $noImage = Product::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('main_image')->orWhere('main_image', '');
            })
            ->count();
        $noBrand = Product::where('is_active', true)->whereNull('brand_id')->count();
        $expiredSale = Product::where('is_active', true)
            ->whereNotNull('sale_price')
            ->whereNotNull('promotion_end_at')
            ->where('promotion_end_at', '<', now())
            ->count();
        $activeSale = Product::where('is_active', true)
            ->whereNotNull('sale_price')
            ->where(function ($query) {
                $query->whereNull('promotion_start_at')->orWhere('promotion_start_at', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('promotion_end_at')->orWhere('promotion_end_at', '>=', now());
            })
            ->count();
        $missingGoogleCategory = Product::where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('google_product_category')->orWhere('google_product_category', '');
            })
            ->count();

        return [
            'total_active' => $total,
            'eligible_for_feed' => $eligible,
            'excluded_no_price' => $noPrice,
            'excluded_no_image' => $noImage,
            'missing_brand' => $noBrand,
            'active_sale_prices' => $activeSale,
            'expired_sale_prices' => $expiredSale,
            'missing_google_product_category' => $missingGoogleCategory,
        ];
    }
}
