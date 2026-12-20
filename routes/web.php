<?php

use App\Http\Controllers\PageController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Admin\ProductAiStatusController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\MiscController;
use App\Http\Controllers\BtuCalculatorController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\PriceListController;
use App\Http\Controllers\SiteCampaignEventController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::get('/', [PageController::class, 'home'])->name('home');

// CSRF Token Refresh (used by frontend csrfFetch() for 419 recovery)
Route::get('/csrf-token', function () {
    return response()->json(['token' => csrf_token()]);
})->name('csrf.token');

Route::post('/site-campaign-events', [SiteCampaignEventController::class, 'store'])
    ->middleware('throttle:120,1')
    ->name('site-campaign-events.store');

// Landing Page (SEO main keyword page)
Route::get('/dieu-hoa-tu-dung', [LandingController::class, 'index'])->name('landing');
Route::post('/dieu-hoa-tu-dung/bao-gia', [LandingController::class, 'storeLead'])->name('landing.lead');

// Dealer directory
Route::get('/dai-ly', [\App\Http\Controllers\DealerController::class,'index'])->name('dealers.index');
Route::get('/api/dealer-locations', [\App\Http\Controllers\DealerController::class,'locations'])->middleware('throttle:120,1')->name('dealers.locations');
Route::post('/dai-ly/gan-toi', [\App\Http\Controllers\DealerController::class,'nearby'])->middleware('throttle:60,1')->name('dealers.nearby');
Route::get('/dai-ly/khu-vuc/{provinceSlug}', [\App\Http\Controllers\DealerController::class,'region'])->name('dealers.region');
Route::get('/dai-ly/khu-vuc-cu/{provinceSlug}/{districtSlug?}', [\App\Http\Controllers\DealerController::class,'region'])->name('dealers.legacy-region');
Route::get('/dai-ly/{dealerSlug}', [\App\Http\Controllers\DealerController::class,'show'])->name('dealers.show');
Route::post('/dai-ly/{dealerSlug}/danh-gia', [\App\Http\Controllers\DealerController::class,'submitReview'])->name('dealers.review.store');
Route::get('/sitemap-dealers.xml', [\App\Http\Controllers\DealerController::class,'sitemap'])->name('sitemap.dealers');

// Products
Route::get('/san-pham', [ProductController::class, 'index'])->name('products.index');
Route::get('/danh-muc/{categorySlug}', [ProductController::class, 'category'])->name('category.show');
Route::get('/san-pham/{slug}', [ProductController::class, 'show'])->name('product.show');
Route::post('/san-pham/{slug}/danh-gia', [\App\Http\Controllers\ProductInteractionController::class, 'storeReview'])->name('product.review.store');
Route::post('/san-pham/{slug}/hoi-dap', [\App\Http\Controllers\ProductInteractionController::class, 'storeQuestion'])->name('product.question.store');

// Brands
Route::get('/thuong-hieu', [\App\Http\Controllers\BrandController::class, 'index'])->name('brands.index');
Route::get('/thuong-hieu/{slug}', [\App\Http\Controllers\BrandController::class, 'show'])->name('brands.show');

// Blog
Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

// Policy Pages
Route::get('/chinh-sach', [\App\Http\Controllers\PolicyPageController::class, 'index'])->name('policy-pages.index');
Route::get('/chinh-sach/{slug}', [\App\Http\Controllers\PolicyPageController::class, 'show'])->name('policy-pages.show');

// Static pages
Route::get('/lien-he', [PageController::class, 'contact'])->name('contact');
Route::get('/bao-gia', [QuoteController::class, 'index'])->name('quote.index');
Route::post('/bao-gia', [QuoteController::class, 'store'])->name('quote.store');
Route::post('/bao-gia/nhanh', [QuoteController::class, 'storeQuick'])->name('quote.quick');

// Satellite SEO pages
Route::get('/kien-thuc/{slug}', [MiscController::class, 'knowledge'])->name('knowledge.show');
Route::get('/so-sanh/{slug}', [MiscController::class, 'comparison'])->name('comparison.show');
Route::get('/huong-dan-chon-mua/{slug}', [MiscController::class, 'buyingGuide'])->name('buying-guide.show');
Route::get('/lap-dat-bao-tri/{slug}', [MiscController::class, 'maintenance'])->name('maintenance.show');
Route::get('/du-an', [\App\Http\Controllers\CaseStudyController::class, 'index'])->name('case-studies.index');
Route::get('/du-an/{slug}', [\App\Http\Controllers\CaseStudyController::class, 'show'])->name('case-studies.show');
Route::get('/bang-gia', [PriceListController::class, 'index'])->name('price-list');
Route::get('/faq', [MiscController::class, 'faq'])->middleware('throttle:60,1')->name('faq.dieu-hoa');
Route::post('/faq/{faq}/feedback', [\App\Http\Controllers\FaqFeedbackController::class, 'store'])
    ->middleware('throttle:10,1')->name('faq.feedback');

/*
|--------------------------------------------------------------------------
| Tools / Calculator Routes
|--------------------------------------------------------------------------
*/

Route::get('/cong-cu/chon-cong-suat-dieu-hoa', [BtuCalculatorController::class, 'index'])
    ->name('btu-calculator.index');
Route::post('/cong-cu/chon-cong-suat-dieu-hoa', [BtuCalculatorController::class, 'calculate'])
    ->name('btu-calculator.calculate');

// Preserve indexed URLs while generic pages use category-neutral canonical routes.
Route::get('/bang-gia/dieu-hoa-tu-dung', fn (\Illuminate\Http\Request $request) => redirect()->route('price-list', $request->query(), 301));
Route::get('/faq/dieu-hoa-tu-dung', fn (\Illuminate\Http\Request $request) => redirect()->route('faq.dieu-hoa', $request->query(), 301));
Route::get('/cong-cu/chon-cong-suat-dieu-hoa-tu-dung', fn (\Illuminate\Http\Request $request) => redirect()->route('btu-calculator.index', $request->query(), 301));
// Old submitted forms remain valid; this endpoint does not define a canonical page.
Route::post('/cong-cu/chon-cong-suat-dieu-hoa-tu-dung', [BtuCalculatorController::class, 'calculate']);

// Compare
Route::get('/so-sanh-san-pham', [\App\Http\Controllers\CompareController::class, 'index'])->name('compare.index');
Route::post('/so-sanh-san-pham/add', [\App\Http\Controllers\CompareController::class, 'add'])->name('compare.add');
Route::post('/so-sanh-san-pham/remove', [\App\Http\Controllers\CompareController::class, 'remove'])->name('compare.remove');
Route::post('/so-sanh-san-pham/clear', [\App\Http\Controllers\CompareController::class, 'clear'])->name('compare.clear');

// GET fallbacks — redirect to compare index instead of showing raw 405 error
Route::get('/so-sanh-san-pham/add', fn() => redirect()->route('compare.index'));
Route::get('/so-sanh-san-pham/remove', fn() => redirect()->route('compare.index'));
Route::get('/so-sanh-san-pham/clear', fn() => redirect()->route('compare.index'));

Route::get('/so-sanh-san-pham/export/pdf', [\App\Http\Controllers\CompareController::class, 'exportPdf'])->name('compare.export.pdf');
Route::get('/so-sanh-san-pham/export/excel', [\App\Http\Controllers\CompareController::class, 'exportExcel'])->name('compare.export.excel');
Route::get('/so-sanh-san-pham/export/csv', [\App\Http\Controllers\CompareController::class, 'exportCsv'])->name('compare.export.csv');

// Search
Route::get('/api/search/suggest', [\App\Http\Controllers\SearchController::class, 'suggest'])
    ->middleware('throttle:30,1')
    ->name('search.suggest');
Route::get('/tim-kiem', [\App\Http\Controllers\SearchController::class, 'index'])
    ->middleware('throttle:60,1')
    ->name('search.index');

/*
|--------------------------------------------------------------------------
| SEO Routes (Phase 9)
|--------------------------------------------------------------------------
*/

// Sitemap Index
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');

// Sub-sitemaps
Route::get('/sitemap-products.xml', [SitemapController::class, 'products'])->name('sitemap.products');
Route::get('/sitemap-categories.xml', [SitemapController::class, 'categories'])->name('sitemap.categories');
Route::get('/sitemap-posts.xml', [SitemapController::class, 'posts'])->name('sitemap.posts');
Route::get('/sitemap-brands.xml', [SitemapController::class, 'brands'])->name('sitemap.brands');
Route::get('/sitemap-case-studies.xml', [SitemapController::class, 'caseStudies'])->name('sitemap.case-studies');
Route::get('/sitemap-static.xml', [SitemapController::class, 'staticPages'])->name('sitemap.static');

// Robots.txt
Route::get('/robots.txt', [RobotsController::class, 'index'])->name('robots');

// Google Merchant Feed
Route::get('/feeds/google-merchant.xml', function () {
    $feed = app(\App\Services\Merchant\MerchantFeedService::class)->generateXml();
    return response($feed, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
})->name('merchant.feed');

/*
|--------------------------------------------------------------------------
| Admin Data Export Download (auth-protected)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth'])->prefix('admin')->group(function () {
    Route::get('/export/{dataExportJob}/download', [App\Http\Controllers\Admin\DataExportController::class, 'download'])
        ->name('admin.export.download');

    Route::get('/ai-content-jobs/{aiContentJob}/status', function (\App\Models\AiContentJob $aiContentJob) {
        abort_unless(auth()->user()?->can('ai_content_job.view'), 403);
        $view = app(\App\Services\AI\AiContentStatusPresenter::class)->present($aiContentJob->status);

        return response()->json([
            'status' => $aiContentJob->status?->value ?? (string) $aiContentJob->status,
            'display' => $view,
            'progress_percent' => null,
            'processed' => in_array($aiContentJob->status?->value, ['completed', 'completed_verified', 'completed_with_warnings', 'needs_review', 'failed', 'blocked', 'cancelled'], true) ? 1 : 0,
            'total' => 1,
            'success' => in_array($aiContentJob->status?->value, ['completed', 'completed_verified', 'completed_with_warnings'], true) ? 1 : 0,
            'failed' => in_array($aiContentJob->status?->value, ['failed', 'blocked'], true) ? 1 : 0,
            'safe_reason' => app(\App\Services\AI\AiContentStatusPresenter::class)->safeReason($aiContentJob->failed_reason),
            'updated_at' => $aiContentJob->updated_at?->toIso8601String(),
        ]);
    })->name('admin.ai-content-jobs.status');

    Route::get('/ai-product-jobs/{aiProductJob}/status', function (\App\Models\AiProductJob $aiProductJob) {
        $actor = auth()->user();
        abort_unless($actor?->can('bulk_ai_view'), 403);
        abort_unless(app(\App\Services\AI\BulkRuntimeAuthorizationService::class)->canViewJob($actor, $aiProductJob), 404);
        $total = max(1, (int) $aiProductJob->total);
        $view = app(\App\Services\AI\AiContentStatusPresenter::class)->present($aiProductJob->status);
        $reason = $aiProductJob->failed_reason ?: $aiProductJob->items()->whereNotNull('failed_reason')->latest('id')->value('failed_reason');

        return response()->json([
            'status' => $aiProductJob->status,
            'display' => $view,
            'progress_percent' => (int) $aiProductJob->total > 1
                ? (int) round(((int) $aiProductJob->processed / $total) * 100)
                : null,
            'processed' => (int) $aiProductJob->processed,
            'total' => (int) $aiProductJob->total,
            'success' => (int) $aiProductJob->success,
            'failed' => (int) $aiProductJob->failed,
            'safe_reason' => app(\App\Services\AI\AiContentStatusPresenter::class)->safeReason($reason),
            'updated_at' => $aiProductJob->updated_at?->toIso8601String(),
        ]);
    })->name('admin.ai-product-jobs.status');

    Route::get('/products/ai-status', [ProductAiStatusController::class, 'index'])
        ->name('admin.products.ai-status');
    Route::post('/products/{product}/ai-retry', [ProductAiStatusController::class, 'retry'])
        ->name('admin.products.ai-retry');
});
