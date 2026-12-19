<?php

namespace App\Services\Schema;

use App\Models\Product;
use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacOffers;
use App\Services\Catalogue\HvacVariants;
use App\Services\Product\PromotionPriceResolver;

/**
 * Schema.org JSON-LD generator service.
 * Generates structured data for Organization, WebSite, Product, Article, FAQ, BreadcrumbList.
 */
class SchemaService
{
    /**
     * Organization + WebSite schema for homepage.
     */
    public function organizationAndWebsite(): array
    {
        $siteName = setting('general.site_name', config('app.name', ''));
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));
        $orgName = setting('schema_organization.organization_name', $siteName);
        $phone = setting('schema_organization.organization_phone', setting('contact.hotline', ''));
        $email = setting('schema_organization.organization_email', setting('contact.email', ''));
        $address = setting('schema_organization.organization_address', setting('general.company_address', ''));
        $logoPath = setting('branding.logo_image') ? media_url(setting('branding.logo_image')) : url('/images/logo.png');

        // Social links
        $sameAs = [];
        $sameAsRaw = setting('schema_organization.organization_same_as', '');
        if ($sameAsRaw) {
            $sameAs = array_filter(array_map('trim', explode("\n", $sameAsRaw)));
        }
        if (empty($sameAs)) {
            foreach (['facebook_link', 'youtube_link', 'tiktok_link'] as $key) {
                $url = setting("contact.{$key}", '');
                if ($url && $url !== '#') $sameAs[] = $url;
            }
        }

        $schemas = [];

        // Organization
        $org = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            '@id' => $siteUrl . '/#organization',
            'name' => $orgName,
            'url' => $siteUrl,
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $logoPath,
            ],
        ];
        if ($phone) $org['telephone'] = $phone;
        if ($email) $org['email'] = $email;
        if ($address) {
            $org['address'] = [
                '@type' => 'PostalAddress',
                'streetAddress' => $address,
                'addressLocality' => 'Hồ Chí Minh',
                'addressCountry' => 'VN',
            ];
        }
        if (!empty($sameAs)) $org['sameAs'] = $sameAs;
        $schemas[] = $org;

        // WebSite with SearchAction
        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => $siteUrl . '/#website',
            'name' => $siteName,
            'url' => $siteUrl,
            'publisher' => ['@id' => $siteUrl . '/#organization'],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => route('search.index') . '?q={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];

        return $schemas;
    }

    /**
     * LocalBusiness schema for contact page.
     */
    public function localBusiness(): array
    {
        $siteName = setting('general.site_name', config('app.name', ''));
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));

        return [
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            '@id' => $siteUrl . '/#business',
            'name' => setting('general.company_name', $siteName),
            'url' => $siteUrl,
            'telephone' => setting('contact.hotline', ''),
            'email' => setting('contact.email', ''),
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => setting('contact.contact_address', setting('general.company_address', '')),
                'addressLocality' => 'Hồ Chí Minh',
                'addressCountry' => 'VN',
            ],
            'openingHours' => setting('general.working_hours', ''),
            'image' => setting('branding.logo_image') ? media_url(setting('branding.logo_image')) : url('/images/logo.png'),
        ];
    }

    /**
     * Product schema — fixed version (no @@, no price=0 issue).
     */
    public function product(object $product, ?array $ratingStats = null): array
    {
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));
        $productUrl = route('product.show', $product->slug);

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'url' => $productUrl,
        ];

        $description = trim(strip_tags((string) ($product->short_description ?? $product->seo_description ?? '')));
        if ($description !== '') $schema['description'] = $description;
        if (!empty($product->sku)) $schema['sku'] = $product->sku;
        if (!empty($product->brand?->name)) $schema['brand'] = ['@type' => 'Brand', 'name' => $product->brand->name];
        $bundle = $product instanceof Product ? app(HvacOffers::class)->availability($product) : null;
        $taxonomy = $product instanceof Product ? app(HvacCatalogue::class)->verifiedTaxonomy($product) : null;
        if ($product instanceof Product && $taxonomy) {
            foreach (app(HvacCatalogue::class)->compatibilities($product)->where('from_subject', true) as $relation) {
                $key = match ($relation['relation']) {
                    'FILTER_FOR' => 'isConsumableFor',
                    'PANEL_FOR', 'RECEIVER_FOR', 'OPTIONAL_FOR' => 'isAccessoryOrSparePartFor',
                    default => null,
                };
                if ($key) {
                    $schema[$key][] = ['@type' => 'Product', 'url' => route('product.show', $relation['product']->slug)];
                }
            }
            if ($variant = app(HvacVariants::class)->forProduct($product)) {
                $schema[$variant['axis']] = $variant['label'];
                $schema['inProductGroupWithID'] = $variant['code'];
                $schema['isVariantOf'] = [
                    '@type' => 'ProductGroup',
                    'productGroupID' => $variant['code'],
                    'name' => $variant['name'],
                    'variesBy' => 'https://schema.org/'.$variant['axis'],
                    'hasVariant' => array_values(array_map(fn ($member) => [
                        '@type' => 'Product',
                        'sku' => $member['product']->sku,
                        'name' => $member['product']->name,
                        'url' => route('product.show', $member['product']->slug),
                        $variant['axis'] => $member['label'],
                    ], $variant['members'])),
                ];
            }
        }

        // MPN from model_code
        if (!empty($product->model_code) && (bool) ($product->model_is_mpn ?? false)) {
            $schema['mpn'] = $product->model_code;
        }

        // Image
        if (!empty($product->main_image) && ($image = media_url($product->main_image))) {
            $schema['image'] = $image;
        }

        // Additional images
        $gallery = $product->gallery_json ?? [];
        if (is_array($gallery) && count($gallery) > 0) {
            $schema['image'] = array_merge(
                [$schema['image'] ?? ''],
                array_filter(array_map(fn($img) => media_url($img), $gallery))
            );
            $schema['image'] = array_filter($schema['image']);
            if (count($schema['image']) === 1) $schema['image'] = reset($schema['image']);
            if (empty($schema['image'])) unset($schema['image']);
        }

        // Offer — ONLY if price exists (fixes price=0 issue)
        $resolvedPrice = app(PromotionPriceResolver::class)->resolve($product);
        $bundlePricing = $product instanceof Product ? app(HvacOffers::class)->pricing($product) : null;
        $price = $bundlePricing['set_price'] ?? $resolvedPrice['final_price'];
        if (($bundlePricing['pricing_mode'] ?? null) === 'QUOTE_ONLY') {
            $price = null;
        }
        if ($price && $price > 0 && ($bundle === null || $bundle['complete'])
            && ! in_array($taxonomy?->sell_mode, ['included_only', 'configurable', 'quote_only', 'service'], true)) {
            $offer = [
                '@type' => 'Offer',
                'priceCurrency' => 'VND',
                'price' => (string) $price,
                'url' => $productUrl,
                'itemCondition' => 'https://schema.org/NewCondition',
                'seller' => ['@id' => $siteUrl . '/#organization'],
            ];

            // Availability
            $stockMap = [
                'in_stock' => 'https://schema.org/InStock',
                'out_of_stock' => 'https://schema.org/OutOfStock',
                'pre_order' => 'https://schema.org/PreOrder',
                'contact' => 'https://schema.org/InStock',
            ];
            $stockValue = $product->stock_status?->value ?? $product->stock_status ?? 'in_stock';
            if ($bundle !== null) {
                $stockValue = $bundle['stock'] === null ? '' : ($bundle['stock'] > 0 ? 'in_stock' : 'out_of_stock');
            } elseif ($taxonomy && ($quantity = app(HvacOffers::class)->itemQuantity($product)) !== null) {
                $stockValue = $quantity > 0 ? 'in_stock' : 'out_of_stock';
            }
            if (isset($stockMap[$stockValue])) $offer['availability'] = $stockMap[$stockValue];

            $schema['offers'] = $offer;
        }

        // AggregateRating
        if ($ratingStats && ($ratingStats['total'] ?? 0) > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => (string) $ratingStats['average'],
                'reviewCount' => (string) $ratingStats['total'],
                'bestRating' => '5',
                'worstRating' => '1',
            ];
        }

        return $schema;
    }

    /**
     * BreadcrumbList schema.
     */
    public function breadcrumbs(array $items): array
    {
        $listItems = [];
        foreach ($items as $i => $item) {
            $entry = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $item['label'] ?? $item['name'] ?? '',
            ];
            if (!empty($item['url'])) {
                $entry['item'] = $item['url'];
            }
            $listItems[] = $entry;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $listItems,
        ];
    }

    /**
     * FAQPage schema.
     */
    public function faqPage(iterable $faqs): array
    {
        $entities = [];
        foreach ($faqs as $faq) {
            $question = $faq->question ?? $faq->title ?? '';
            $answer = $faq->answer ?? $faq->content ?? '';
            if (!$question || !$answer) continue;

            $entities[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => strip_tags($answer),
                ],
            ];
        }

        if (empty($entities)) return [];

        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $entities,
        ];
    }

    /**
     * CollectionPage schema for category/listing pages.
     */
    public function collectionPage(object $category, $products = null): array
    {
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $category->name,
            'description' => $category->seo_description ?? $category->intro ?? '',
            'url' => route('category.show', $category->slug),
            'isPartOf' => ['@id' => $siteUrl . '/#website'],
        ];

        if (!empty($category->image)) {
            $schema['image'] = media_url($category->image);
        }

        // Include breadcrumb
        $schema['breadcrumb'] = $this->breadcrumbs([
            ['label' => 'Trang chủ', 'url' => route('home')],
            ['label' => 'Sản phẩm', 'url' => route('products.index')],
            ['label' => $category->name],
        ]);

        // Include ItemList of products
        if ($products && $products->count() > 0) {
            $listItems = [];
            foreach ($products as $i => $product) {
                $listItems[] = [
                    '@type' => 'ListItem',
                    'position' => $i + 1,
                    'url' => route('product.show', $product->slug),
                    'name' => $product->name,
                ];
            }
            $schema['mainEntity'] = [
                '@type' => 'ItemList',
                'numberOfItems' => $products->total(),
                'itemListElement' => $listItems,
            ];
        }

        return $schema;
    }

    /**
     * Brand page schema — Organization + BreadcrumbList.
     */
    public function brandPage(object $brand, $products = null): array
    {
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Brand',
            'name' => $brand->name,
            'url' => route('brands.show', $brand->slug),
        ];

        if (!empty($brand->description)) {
            $schema['description'] = $brand->description;
        }

        if (!empty($brand->logo)) {
            $schema['logo'] = media_url($brand->logo);
        }

        return $schema;
    }

    /**
     * ItemList schema for product listing pages (index, search, etc).
     */
    public function itemListPage(string $name, string $url, $products): array
    {
        $siteUrl = setting('seo.canonical_base_url', config('app.url'));

        $listItems = [];
        foreach ($products as $i => $product) {
            $listItems[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'url' => route('product.show', $product->slug),
                'name' => $product->name,
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => $name,
            'url' => $url,
            'numberOfItems' => method_exists($products, 'total') ? $products->total() : count($products),
            'itemListElement' => $listItems,
        ];
    }

    /**
     * Render a schema array as JSON-LD script tag.
     */
    public static function toScript(array $schema): string
    {
        if (empty($schema)) return '';
        return '<script type="application/ld+json">' . json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) . '</script>';
    }
}
