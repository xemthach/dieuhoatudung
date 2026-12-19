<?php

namespace App\Services\Faq;

use App\Models\Brand;
use App\Models\Faq;
use App\Models\Post;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Collection;

class FaqContextResolver
{
    public function __construct(private FaqSettings $settings) {}

    public function limit(string $module = 'global'): int
    {
        return (int) ($this->settings->forModule($module)['initial_limit'] ?? 6);
    }

    public function forProduct(Product $product): Collection
    {
        if (! app(FaqSchema::class)->ready()) {
            return collect();
        }
        $limit = $this->limit('product');
        $faqs = $this->fromRelation($product, $limit);
        $exclude = $faqs->modelKeys();

        if ($faqs->count() < $limit) {
            $category = $product->relationLoaded('category') ? $product->category : $product->category()->first();
            if ($category) {
                $faqs = $faqs->concat($this->fromRelation($category, $limit - $faqs->count(), $exclude));
                $exclude = $faqs->modelKeys();
            }
        }

        if ($faqs->count() < $limit) {
            $remaining = $limit - $faqs->count();
            $global = Faq::query()->published()
                ->where('is_global', true)
                ->when($exclude !== [], fn ($q) => $q->whereNotIn('faqs.id', $exclude))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit($remaining)
                ->get();
            $faqs = $faqs->concat($global);
        }

        return $faqs->values();
    }

    public function forCategory(ProductCategory $category): Collection
    {
        return $this->fromRelation($category, $this->limit('category'));
    }

    public function forPost(Post $post, ?string $topicSlug = null): Collection
    {
        if (! app(FaqSchema::class)->ready()) {
            return collect();
        }
        $limit = $this->limit('blog');
        $faqs = $this->fromRelation($post, $limit);
        if ($faqs->isNotEmpty()) {
            return $faqs;
        }
        if ($topicSlug) {
            return Faq::query()->published()
                ->whereHas('topics', fn ($q) => $q->where('slug', $topicSlug))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit($limit)
                ->get();
        }

        return collect();
    }

    public function forBrand(Brand $brand): Collection
    {
        return $this->fromRelation($brand, $this->limit('brand'));
    }

    public function global(string $module = 'global'): Collection
    {
        if (! app(FaqSchema::class)->ready()) {
            return collect();
        }
        return Faq::query()->published()
            ->where('is_global', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit($this->limit($module))
            ->get();
    }

    public function forGroup(string $group, string $module = 'global'): Collection
    {
        return Faq::query()->published()
            ->where('group', $group)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit($this->limit($module))
            ->get();
    }

    public function capInline(iterable $items, string $module = 'global'): Collection
    {
        return collect($items)->take($this->limit($module))->values();
    }

    private function fromRelation(object $model, int $limit, array $excludeIds = []): Collection
    {
        if ($limit < 1 || ! method_exists($model, 'faqs')) {
            return collect();
        }

        $query = $model->faqs()->published();
        if ($excludeIds !== []) {
            $query->whereNotIn('faqs.id', $excludeIds);
        }

        return $query
            ->orderBy('faqs.sort_order')
            ->orderBy('faqs.id')
            ->limit($limit)
            ->get();
    }
}
