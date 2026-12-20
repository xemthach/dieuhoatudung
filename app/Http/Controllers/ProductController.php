<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Brand;
use App\Services\Faq\FaqContextResolver;
use App\Services\Product\ProductFilterService;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
     * Trang danh sách / landing sản phẩm điều hòa.
     */
    public function index(Request $request, ProductFilterService $filterService)
    {
        $perPage = (int) setting('display.products_per_page', 12);
        
        $query = Product::with(['brand', 'category'])
            ->where('is_active', true);
            
        $capacityCounts = $filterService->capacityCounts($query);
        $query = $filterService->apply($query, $request);
        
        $products = $query->paginate($perPage)->withQueryString();

        $categories = ProductCategory::where('is_active', true)
            ->withCount(['products' => function ($q) {
                $q->where('is_active', true);
            }])
            ->orderBy('sort_order')
            ->get();

        $brands = Brand::where('is_active', true)
            ->withCount(['products' => function ($q) {
                $q->where('is_active', true);
            }])
            ->orderBy('name')
            ->get();

        $filters = $filterService->sanitize($request);
        $hasActiveFilters = $filters !== [];

        return view('products.index', compact('products', 'categories', 'brands', 'hasActiveFilters', 'filters', 'capacityCounts'));
    }

    /**
     * Trang danh mục sản phẩm theo category slug.
     */
    public function category(string $categorySlug, Request $request, ProductFilterService $filterService)
    {
        $category = ProductCategory::where('slug', $categorySlug)
            ->where('is_active', true)
            ->firstOrFail();

        $perPage = (int) setting('display.products_per_page', 12);

        $query = Product::with(['brand', 'category'])
            ->where('product_category_id', $category->id)
            ->where('is_active', true);

        $capacityCounts = $filterService->capacityCounts($query);
        $query = $filterService->apply($query, $request);
        
        $products = $query->paginate($perPage)->withQueryString();

        $categories = ProductCategory::where('is_active', true)
            ->withCount(['products' => function ($q) {
                $q->where('is_active', true);
            }])
            ->orderBy('sort_order')
            ->get();

        $brands = Brand::where('is_active', true)
            ->withCount(['products' => function ($q) {
                $q->where('is_active', true);
            }])
            ->orderBy('name')
            ->get();

        $filters = $filterService->sanitize($request);
        $hasActiveFilters = $filters !== [];

        $faqs = app(FaqContextResolver::class)->forCategory($category);

        return view('products.category', compact('category', 'products', 'categories', 'brands', 'hasActiveFilters', 'filters', 'capacityCounts', 'faqs'));
    }

    /**
     * Trang chi tiết sản phẩm.
     */
    public function show(string $slug)
    {
        $product = Product::with([
            'brand',
            'category',
            'tags',
            'publicDocuments',
            'activeTestimonials',
            'relatedProducts' => fn ($query) => $query->where('is_active', true)->with('brand'),
        ])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $relatedProducts = $product->relatedProducts->take(4);
        $catalogueStatements = app(\App\Services\Catalogue\CatalogueDossierPublicService::class)->rows($product);
        $hvac = app(\App\Services\Catalogue\HvacProductView::class)->forProduct($product);

        // Nếu không có related products thì lấy cùng category
        if ($relatedProducts->isEmpty()) {
            $relatedProducts = Product::with('brand')
                ->where('product_category_id', $product->product_category_id)
                ->where('id', '!=', $product->id)
                ->where('is_active', true)
                ->take(4)
                ->get();
        }

        // Reviews
        $enableReviews = setting('product_detail.enable_reviews', true);
        $reviews = collect();
        $ratingStats = null;

        if ($enableReviews) {
            $reviews = $product->approvedReviews()->take(5)->get();

            // Rating statistics — optimized: single query with groupBy
            $ratingCounts = $product->approvedReviews()
                ->reorder() // strip default orderBy('created_at') — incompatible with GROUP BY
                ->selectRaw('rating, COUNT(*) as count')
                ->groupBy('rating')
                ->pluck('count', 'rating');

            $totalReviews = $ratingCounts->sum();
            $avgRating = $totalReviews > 0
                ? round($ratingCounts->sum(fn($count, $rating) => $count * $rating) / $totalReviews, 1)
                : 0;

            $ratingBreakdown = [];
            if ($totalReviews > 0) {
                for ($i = 5; $i >= 1; $i--) {
                    $count = $ratingCounts->get($i, 0);
                    $ratingBreakdown[$i] = [
                        'count' => $count,
                        'percent' => round(($count / $totalReviews) * 100),
                    ];
                }
            }

            $ratingStats = [
                'average' => $avgRating,
                'total' => $totalReviews,
                'breakdown' => $ratingBreakdown,
            ];
        }

        // Questions
        $enableQuestions = setting('product_detail.enable_questions', true);
        $questions = collect();

        if ($enableQuestions) {
            $questionsQuery = $product->publicQuestions();

            if (setting('product_detail.question_show_only_answered', false)) {
                $questionsQuery->whereNotNull('answer');
            }

            $questions = $questionsQuery->take(5)->get();
        }

        // Settings for frontend
        $reviewSettings = [
            'enabled' => $enableReviews,
            'require_phone' => setting('product_detail.review_require_phone', false),
            'allow_images' => setting('product_detail.review_allow_images', true),
            'max_images' => (int) setting('product_detail.review_max_images', 3),
            'show_verified_badge' => setting('product_detail.review_show_verified_badge', true),
        ];

        $questionSettings = [
            'enabled' => $enableQuestions,
            'require_phone' => setting('product_detail.question_require_phone', false),
        ];

        $descriptionSettings = [
            'collapsible' => setting('product_detail.enable_collapsible_description', true),
            'collapsed_height' => (int) setting('product_detail.description_collapsed_height', 420),
            'show_button' => setting('product_detail.show_read_more_button', true),
        ];

        // Related Blog Posts (product → blog internal linking)
        $relatedPosts = $product->posts()
            ->where('status', \App\Enums\PostStatus::Published)
            ->whereNotNull('published_at')
            ->orderByDesc('published_at')
            ->take(3)
            ->get();

        $faqs = app(FaqContextResolver::class)->forProduct($product);

        return view('products.show', compact(
            'product',
            'relatedProducts',
            'relatedPosts',
            'reviews',
            'ratingStats',
            'questions',
            'reviewSettings',
            'questionSettings',
            'descriptionSettings',
            'catalogueStatements',
            'hvac',
            'faqs',
        ));
    }
}
