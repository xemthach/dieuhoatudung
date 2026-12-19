<?php

namespace App\Services\Faq;

use App\Models\Faq;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class DatabaseFaqSearch implements FaqSearchService
{
    public function search(array $criteria, array $settings): LengthAwarePaginator
    {
        if (! app(FaqSchema::class)->ready()) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, $settings['page_size'], $criteria['page'] ?? 1, [
                'path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(),
                'query' => array_diff_key($criteria, ['page' => true]),
            ]);
        }
        $query = Faq::query()->published();
        $text = Faq::normalizeSearchText((string) ($criteria['q'] ?? ''));
        if ($text !== '' && $settings['search_enabled']) {
            foreach (array_slice(explode(' ', $text), 0, 12) as $token) {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token).'%';
                $query->whereRaw("normalized_search_text LIKE ? ESCAPE '!'", [$pattern]);
            }
            $query->orderByRaw('CASE WHEN LOWER(question) = ? THEN 0 ELSE 1 END', [$text]);
        }
        if (! empty($criteria['topic'])) {
            $query->whereHas('topics', fn ($q) => $q->where('slug', $criteria['topic']));
        }
        $contexts = ['product' => 'products', 'blog' => 'posts', 'category' => 'productCategories', 'brand' => 'brands'];
        if (! empty($criteria['context']) && ! empty($criteria['context_id'])) {
            $relation = $contexts[$criteria['context']] ?? null;
            if ($relation) {
                $query->whereHas($relation, fn ($q) => $q->whereKey($criteria['context_id']));
            }
        }
        match ($criteria['sort'] ?? $settings['sort']) {
            'newest' => $query->orderByDesc('published_at'),
            'featured' => $query->orderByDesc('is_featured'),
            'editorial' => $query->orderByDesc('editorial_priority'),
            default => $query->orderByDesc('is_featured')->orderByDesc('editorial_priority'),
        };
        return $query->orderBy('sort_order')->orderBy('id')
            ->paginate($settings['page_size'], ['faqs.*'], 'page', $criteria['page'] ?? 1)
            ->appends(array_diff_key($criteria, ['page' => true]));
    }
}
