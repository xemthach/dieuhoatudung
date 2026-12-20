<?php

namespace Tests\Feature;

use App\Jobs\AiProductContentBatchJob;
use App\Jobs\AiProductContentSingleJob;
use App\Models\AiProductContentVersion;
use App\Models\AiProductDraft;
use App\Models\AiProductJob;
use App\Models\AiProvider;
use App\Models\Brand;
use App\Models\Faq;
use App\Models\Product;
use App\Services\AI\ProductBulkGenerationManifest;
use App\Services\AI\ProductBulkTargetResolver;
use App\Services\AI\AIProductIdempotencyService;
use App\Models\ProductCategory;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use App\Services\AI\AIManager;
use App\Services\Product\AIProductContentSanitizer;
use App\Services\Product\AIProductContentSystem;
use App\Services\Product\AIProductSeoScorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AIProductContentSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_job_duplicate_guard_records_reason_and_finishes_parent_job(): void
    {
        // Queue workers hydrate persisted decimal/JSON values from the DB.
        $product = $this->product()->refresh();
        $config = $this->config(['operation_generation' => 'duplicate-guard-regression']);
        $idempotency = app(AIProductIdempotencyService::class);

        $existingJob = AiProductJob::create([
            'type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'processing',
            'total' => 1, 'config_json' => $config,
        ]);
        $existingJob->items()->create([
            'product_id' => $product->id,
            'status' => 'processing',
            'idempotency_key' => $idempotency->key($product, $config),
        ]);

        $job = AiProductJob::create([
            'type' => 'single_product_preview', 'scope' => 'selected', 'status' => 'processing',
            'total' => 1, 'config_json' => $config,
        ]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);

        (new AiProductContentSingleJob($product->id, $job->id, $item->id))->handle(app(AIProductContentSystem::class));

        $item->refresh();
        $job->refresh();
        $this->assertSame('blocked', $item->status, json_encode($item->only(['last_error_code', 'last_error_message', 'status_reason'])));
        $this->assertSame('DUPLICATE_IN_PROGRESS', $item->status_reason);
        $this->assertSame('blocked', $job->status);
        $this->assertSame('BLOCKED', $job->canonical_status);
        $this->assertSame(1, $job->processed);
        $this->assertSame(1, $job->failed);
        $this->assertDatabaseHas('ai_technical_logs', [
            'module' => 'ai_product_content',
            'event' => 'item_blocked',
            'ai_job_id' => $item->id,
        ]);
    }

    public function test_idempotency_key_preserves_identity_when_mysql_reorders_json_object_keys(): void
    {
        $product = $this->product()->refresh();
        $config = $this->config(['operation_generation' => 'same-operation']);
        $reordered = $config;
        $reordered['outputs'] = array_reverse($config['outputs'], true);
        $service = app(AIProductIdempotencyService::class);
        $this->assertSame($service->key($product, $config), $service->key($product, $reordered));
    }

    public function test_queue_delivery_cannot_reopen_terminal_failed_item(): void
    {
        $product = $this->product();
        $job = AiProductJob::create([
            'type' => 'single_product_preview', 'scope' => 'selected', 'status' => 'processing',
            'canonical_status' => 'RUNNING', 'total' => 1, 'config_json' => $this->config(),
        ]);
        $item = $job->items()->create([
            'product_id' => $product->id,
            'status' => 'failed',
            'canonical_status' => 'FAILED',
        ]);
        $system = Mockery::mock(AIProductContentSystem::class);
        $system->shouldNotReceive('generate');

        (new AiProductContentSingleJob($product->id, $job->id, $item->id))->handle($system);

        $this->assertSame('failed', $item->refresh()->status);
        $this->assertSame('FAILED', $item->canonical_status);
        $this->assertSame('completed_with_errors', $job->refresh()->status);
        $this->assertSame('FAILED', $job->canonical_status);
    }

    public function test_parent_job_with_terminal_review_item_is_not_left_processing(): void
    {
        $product = $this->product();
        $job = AiProductJob::create([
            'type' => 'single_product_preview', 'scope' => 'selected', 'status' => 'processing',
            'canonical_status' => 'RUNNING', 'total' => 1, 'config_json' => $this->config(),
        ]);
        $job->items()->create([
            'product_id' => $product->id,
            'status' => 'needs_review',
            'canonical_status' => 'REVIEW_REQUIRED',
        ]);
        $queuedJob = new AiProductContentSingleJob($product->id, $job->id);
        $method = new \ReflectionMethod($queuedJob, 'refreshJobStats');
        $method->invoke($queuedJob, $job);

        $this->assertSame('needs_review', $job->refresh()->status);
        $this->assertSame('REVIEW_REQUIRED', $job->canonical_status);
        $this->assertSame(1, $job->processed);
        $this->assertSame(1, $job->needs_review);
        $this->assertNotNull($job->finished_at);
    }

    public function test_generate_one_product_with_full_data(): void
    {
        $product = $this->product(['btu' => 42000, 'specs_json' => [['key' => 'airflow', 'value' => '1800 m3/h']]]);
        $service = $this->serviceReturning($this->validPayload());

        $service->generate($product, $this->config(['apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertContains($product->ai_status, ['completed_verified', 'completed_with_warnings']);
        $this->assertGreaterThanOrEqual(70, $product->ai_score);
        $this->assertNotEmpty($product->long_description);
        $this->assertSame('Merchant title Gree Cassette 42000BTU', $product->merchant_title);
        $this->assertSame(3, $product->faqs()->count());
        $this->assertSame(3, $product->tags()->count());
    }

    public function test_auto_apply_trims_ai_meta_fields_to_database_safe_lengths(): void
    {
        $product = $this->product(['btu' => 42000, 'specs_json' => [['key' => 'airflow', 'value' => '1800 m3/h']]]);
        $payload = $this->validPayload();
        $payload['meta_description'] = str_repeat('Điều hòa âm trần Gree cassette 42000BTU cho văn phòng showroom cần khảo sát tải nhiệt thực tế. ', 8);
        $payload['og_description'] = str_repeat('Giải pháp điều hòa âm trần Gree cassette cho không gian thương mại. ', 8);
        $service = $this->serviceReturning($payload);

        $service->generate($product, $this->config(['apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertLessThanOrEqual(255, mb_strlen($product->seo_description));
        $this->assertLessThanOrEqual(255, mb_strlen($product->og_description));
        $this->assertNotSame('failed', $product->ai_status);
    }

    public function test_product_ai_e2e_via_provider_updates_content_layer_only(): void
    {
        Http::fake([
            'https://api.shopaikey.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => json_encode($this->validPayload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                ],
                'usage' => ['total_tokens' => 100],
            ]),
        ]);

        AiProvider::create([
            'provider' => 'custom',
            'name' => 'E2E provider',
            'api_key' => 'sk-test',
            'endpoint' => 'https://api.shopaikey.com',
            'model' => 'gpt-test',
            'priority' => 'primary',
            'status' => 'active',
            'supports_json_mode' => true,
        ]);

        $brand = Brand::factory()->create(['name' => 'GREE']);
        $category = ProductCategory::factory()->create(['name' => 'Điều hòa âm trần Cassette']);
        $product = $this->product([
            'brand_id' => $brand->id,
            'product_category_id' => $category->id,
            'model_code' => 'GCC42S6I',
            'sku' => 'GREE-GCC42S6I',
            'btu' => 42000,
            'specs_json' => [
                ['key' => 'pipe_liquid', 'label' => 'Ống đồng lỏng', 'value' => '6.35 mm'],
                ['key' => 'pipe_gas', 'label' => 'Ống đồng gas', 'value' => '15.9 mm'],
                ['key' => 'outdoor_noise_db', 'label' => 'Độ ồn dàn nóng', 'value' => '54 dB'],
            ],
        ]);
        $original = $product->only(['name', 'slug', 'sku', 'model_code', 'brand_id', 'product_category_id', 'btu', 'specs_json']);
        $job = AiProductJob::create([
            'type' => 'generate_ai_content',
            'scope' => 'selected',
            'status' => 'queued',
            'total' => 1,
            'config_json' => $this->config(['apply_mode' => 'auto_apply']),
        ]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);

        (new AiProductContentSingleJob($product->id, $job->id, $item->id))->handle(app(AIProductContentSystem::class));

        $product->refresh();
        $this->assertSame($original['name'], $product->name);
        $this->assertSame($original['slug'], $product->slug);
        $this->assertSame($original['sku'], $product->sku);
        $this->assertSame($original['model_code'], $product->model_code);
        $this->assertSame($original['brand_id'], $product->brand_id);
        $this->assertSame($original['product_category_id'], $product->product_category_id);
        $this->assertSame($original['btu'], $product->btu);
        $this->assertSame($original['specs_json'], $product->specs_json);
        $this->assertNotEmpty($product->long_description);
        $this->assertNotEmpty($product->seo_title);
        $this->assertContains($item->refresh()->status, ['completed_verified', 'completed_with_warnings', 'needs_review']);
        $this->assertSame([], $item->generated_payload_json['blocked_claims'] ?? []);
    }

    public function test_generate_one_product_missing_technical_specs_allows_shorter_content_with_warning(): void
    {
        $product = $this->product([
            'name' => 'Điều hòa âm trần Gree Cassette',
            'btu' => null,
            'capacity_kw' => null,
            'hp' => null,
            'model_code' => null,
            'specs_json' => null,
        ]);
        $payload = $this->payloadWithoutVerifiedSpecs(contentWords: 260, warnings: ['missing_technical_data']);

        $service = $this->serviceReturning($payload);
        $service->generate($product, $this->config(['apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertGreaterThan(0, $product->ai_warning_count);
        $this->assertNotSame('failed', $product->ai_status);
    }

    public function test_bulk_10_gree_cassette_products_creates_items_and_single_jobs(): void
    {
        Bus::fake();
        $brand = Brand::factory()->create(['name' => 'GREE']);
        $category = ProductCategory::factory()->create(['name' => 'Điều hòa âm trần Cassette']);
        $products = Product::factory()->count(10)->create(['brand_id' => $brand->id, 'product_category_id' => $category->id]);
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 10, 'config_json' => $this->config()]);

        app(ProductBulkGenerationManifest::class)->freeze($job, ProductBulkTargetResolver::SELECTED, $products->pluck('id')->all(), 0);
        (new AiProductContentBatchJob($job->id))->handle();

        $this->assertSame(10, $job->items()->count());
        $this->assertSame(10, Product::whereKey($products->pluck('id'))->where('ai_status', 'queued')->count());
        Bus::assertDispatched(AiProductContentSingleJob::class, 10);
    }

    public function test_bulk_generation_assigns_a_new_operation_identity_and_does_not_conflict_with_terminal_legacy_history(): void
    {
        Bus::fake();
        $products = Product::factory()->count(3)->create();
        $config = $this->config(); // Matches the normal Bulk Generate UI before it assigns an operation identity.
        $idempotency = app(AIProductIdempotencyService::class);

        $historicalJob = AiProductJob::create([
            'type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'cancelled',
            'canonical_status' => 'CANCELLED', 'total' => 3, 'config_json' => $config,
            'finished_at' => now(),
        ]);
        foreach ($products as $product) {
            $historicalJob->items()->create([
                'product_id' => $product->id,
                'status' => 'blocked', 'canonical_status' => 'BLOCKED',
                'status_reason' => 'DUPLICATE_IN_PROGRESS',
                'idempotency_key' => $idempotency->key($product, $config),
                'finished_at' => now(),
            ]);
        }

        $job = AiProductJob::create([
            'type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued',
            'canonical_status' => 'QUEUED', 'total' => 3, 'config_json' => $config,
        ]);
        app(ProductBulkGenerationManifest::class)->freeze(
            $job,
            ProductBulkTargetResolver::SELECTED,
            $products->pluck('id')->all(),
            0,
        );

        (new AiProductContentBatchJob($job->id))->handle();

        $job->refresh();
        $this->assertNotSame('legacy-generation', $job->config_json['operation_generation'] ?? 'legacy-generation');
        $this->assertSame(3, $job->items()->where('canonical_status', 'QUEUED')->count());
        $this->assertSame(0, $job->items()->where('canonical_status', 'BLOCKED')->count());
        $this->assertSame(3, $historicalJob->items()->where('canonical_status', 'BLOCKED')->count());
        Bus::assertDispatched(AiProductContentSingleJob::class, 3);
    }

    public function test_bulk_20_mix_category_products_creates_items(): void
    {
        Bus::fake();
        $cassette = ProductCategory::factory()->create(['name' => 'Cassette']);
        $duct = ProductCategory::factory()->create(['name' => 'Ống gió Duct']);
        $products = collect()
            ->merge(Product::factory()->count(10)->create(['product_category_id' => $cassette->id]))
            ->merge(Product::factory()->count(10)->create(['product_category_id' => $duct->id]));
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 20, 'config_json' => $this->config(['batch_size' => 20])]);

        app(ProductBulkGenerationManifest::class)->freeze($job, ProductBulkTargetResolver::SELECTED, $products->pluck('id')->all(), 0);
        (new AiProductContentBatchJob($job->id))->handle();

        $this->assertSame(20, $job->items()->count());
        Bus::assertDispatched(AiProductContentSingleJob::class, 20);
    }

    public function test_rewrite_weak_content_only_skips_strong_product(): void
    {
        $product = $this->productWithStrongContent();
        $aiManager = Mockery::mock(AIManager::class);
        $aiManager->shouldReceive('generate')->never();

        $service = new AIProductContentSystem($aiManager, app(AIProductSeoScorer::class), app(AIProductContentSanitizer::class));
        $result = $service->generate($product, $this->config(['mode' => 'rewrite_weak', 'apply_mode' => 'auto_apply']));

        $this->assertSame('completed_with_warnings', $result['status']);
        $this->assertGreaterThan(0, $product->refresh()->ai_warning_count);
    }

    public function test_generate_missing_only_does_not_overwrite_existing_seo(): void
    {
        $product = $this->product([
            'seo_title' => 'Existing SEO title with enough characters for product page',
            'seo_description' => str_repeat('Existing meta description ', 7),
        ]);
        $service = $this->serviceReturning($this->validPayload());

        $service->generate($product, $this->config(['mode' => 'missing_only', 'apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertSame('Existing SEO title with enough characters for product page', $product->seo_title);
        $this->assertStringStartsWith('Existing meta description', $product->seo_description);
        $this->assertNotEmpty($product->long_description);
    }

    public function test_force_overwrite_and_rollback_restores_previous_content(): void
    {
        $product = $this->product([
            'short_description' => 'Old excerpt',
            'long_description' => '<h2>Old</h2><p>Old content</p>',
            'seo_title' => 'Old SEO title',
        ]);
        $service = $this->serviceReturning($this->validPayload());

        $service->generate($product, $this->config(['mode' => 'force_overwrite', 'apply_mode' => 'auto_apply']));
        $this->assertSame(1, AiProductContentVersion::where('product_id', $product->id)->count());
        $this->assertNotSame('Old excerpt', $product->refresh()->short_description);

        $actor = User::factory()->create();
        Permission::firstOrCreate(['name' => 'bulk_ai_rollback', 'guard_name' => 'web']);
        $actor->givePermissionTo('bulk_ai_rollback');
        $service->rollback($product, $actor);

        $product->refresh();
        $this->assertSame('Old excerpt', $product->short_description);
        $this->assertSame('<h2>Old</h2><p>Old content</p>', $product->long_description);
    }

    public function test_rate_limit_simulation_releases_job_for_retry(): void
    {
        $product = $this->product();
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 1, 'config_json' => $this->config()]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);
        $aiManager = Mockery::mock(AIManager::class);
        $aiManager->shouldReceive('generate')->once()->andThrow(new \RuntimeException(json_encode(['is_rate_limit' => true, 'message' => '429'])));
        $this->app->instance(AIManager::class, $aiManager);

        (new AiProductContentSingleJob($product->id, $job->id, $item->id))->handle(app(AIProductContentSystem::class));

        $this->assertSame('queued', $item->refresh()->status);
        $this->assertSame('queued', $product->refresh()->ai_status);
    }

    public function test_invalid_ai_json_response_marks_item_failed(): void
    {
        $product = $this->product();
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 1, 'config_json' => $this->config()]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);
        $this->app->instance(AIManager::class, $this->aiManagerReturning([]));

        (new AiProductContentSingleJob($product->id, $job->id, $item->id))->handle(app(AIProductContentSystem::class));

        $this->assertSame('failed', $item->refresh()->status);
        $this->assertStringContainsString('thiếu content_html', $item->error_message);
        $this->assertSame('failed', $product->refresh()->ai_status);
    }

    public function test_xss_content_validation_strips_unsafe_html(): void
    {
        $sanitizer = app(AIProductContentSanitizer::class);
        $payload = $sanitizer->sanitizePayload($this->validPayload(content: '<h2 onclick="bad()">Title</h2><p><script>alert(1)</script><a href="javascript:alert(1)">link</a></p><h3>Ứng dụng</h3>'));

        $this->assertStringNotContainsString('script', $payload['content_html']);
        $this->assertStringNotContainsString('onclick', $payload['content_html']);
        $this->assertStringNotContainsString('javascript:', $payload['content_html']);
    }

    public function test_internal_code_language_is_rewritten_in_ai_payload(): void
    {
        $payload = app(AIProductContentSanitizer::class)->sanitizePayload($this->validPayload(
            content: '<h2>Công suất</h2><p>Công suất được tính bằng BadController và product.capacity_btu.</p><h3>Ứng dụng</h3>'
        ));

        $this->assertStringNotContainsString('BadController', $payload['content_html']);
        $this->assertStringNotContainsString('product.capacity_btu', $payload['content_html']);
        $this->assertStringContainsString('hệ thống xử lý nội dung', $payload['content_html']);
    }

    public function test_product_payload_does_not_count_successful_language_checks_as_warnings(): void
    {
        $payload = app(AIProductContentSanitizer::class)->sanitizePayload($this->validPayload());

        $this->assertNotContains('encoding_checked', $payload['warnings']);
        $this->assertNotContains('vietnamese_verified', $payload['warnings']);
        $this->assertContains('gree', $payload['tags']);
        $this->assertContains('42000btu', $payload['tags']);
    }

    public function test_product_payload_normalizes_technical_tags_without_rejecting_them(): void
    {
        $payload = $this->validPayload();
        $payload['tags'] = ['GREE', 'R410A', 'GCC42S6I/GMC42S6I', '42.000 BTU', 'Äiá»u hÃ²a Ã¢m tráº§n'];

        $payload = app(AIProductContentSanitizer::class)->sanitizePayload($payload);

        $this->assertContains('gree', $payload['tags']);
        $this->assertContains('r410a', $payload['tags']);
        $this->assertContains('gcc42s6i-gmc42s6i', $payload['tags']);
        $this->assertContains('42000btu', $payload['tags']);
    }

    public function test_unaccented_vietnamese_product_content_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tiếng Việt không dấu');

        app(AIProductContentSanitizer::class)->sanitizePayload($this->validPayload(
            content: '<h2>Điều hòa âm trần</h2><p>Dieu hoa am tran co cong suat phu hop.</p><h3>Ứng dụng</h3>'
        ));
    }

    public function test_mojibake_product_content_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('lỗi mã hóa');

        app(AIProductContentSanitizer::class)->sanitizePayload($this->validPayload(
            content: '<h2>Giáº£i pháp</h2><p>Điều hòa âm trần cho showroom.</p><h3>Ứng dụng</h3>'
        ));
    }

    public function test_wrapped_product_content_output_shape_is_accepted(): void
    {
        $product = $this->product();
        $payload = [
            'product_id' => $product->id,
            'content' => $this->validPayload(),
            'warnings' => ['encoding_checked', 'vietnamese_verified'],
        ];
        $service = $this->serviceReturning($payload);

        $result = $service->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertSame($product->id, $result['payload']['product_id']);
        $this->assertNotContains('encoding_checked', $result['payload']['warnings']);
        $this->assertNotContains('vietnamese_verified', $result['payload']['warnings']);
    }

    public function test_ai_declared_missing_warnings_are_reconciled_with_current_context(): void
    {
        $product = $this->product([
            'capacity_kw' => 12.3,
            'specs_json' => [[
                'key' => 'capacity_kw',
                'value' => '12.3',
                'source_section' => 'TECHNICAL_APPENDIX',
                'verification_status' => 'verified',
            ]],
            'regular_price' => null,
            'sale_price' => null,
        ]);
        $payload = $this->validPayload(warnings: ['missing_capacity_kw', 'missing_price']);
        $service = $this->serviceReturning($payload);

        $result = $service->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('missing_capacity_kw', $result['payload']['warnings']);
        $this->assertContains('missing_price', $result['payload']['warnings']);
    }

    public function test_fact_check_failure_in_draft_mode_marks_product_needs_review(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Khu vực 60m2 cần được xác minh lại trước khi chọn máy.</p>');
        $service = $this->serviceReturning($payload);

        $result = $service->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('needs_review', $product->refresh()->ai_status);
        $this->assertStringContainsString('fact-check', $product->ai_error_message);
    }

    public function test_critical_fact_check_failure_transitions_item_to_blocked(): void
    {
        $product = $this->product();
        $job = AiProductJob::create([
            'type' => 'generate_ai_content',
            'scope' => 'selected',
            'status' => 'queued',
            'total' => 1,
            'config_json' => $this->config(),
        ]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);
        $payload = $this->validPayload(content: $this->content(850));
        $payload['blocked_claims'] = ['FACT_CHECK_BLOCKED'];

        $result = $this->serviceReturning($payload)->generate($product, $job->config_json, $job, $item);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('blocked', $item->refresh()->status);
        $this->assertSame('BLOCKED', $item->canonical_status);
        $this->assertSame('fact_check_failed', $item->status_reason);
        $this->assertNotEmpty($item->validation_errors);
        $this->assertSame('FACT_CHECK_BLOCKED', $item->validation_errors[0]['claim']);
        $this->assertSame('critical', $item->validation_errors[0]['severity']);
    }

    public function test_ai_payload_with_capacity_btu_is_rejected_before_persistence(): void
    {
        $product = $this->product(['btu' => 42000]);
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 1, 'config_json' => $this->config(['apply_mode' => 'auto_apply'])]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);
        $payload = $this->validPayload();
        $payload['capacity_btu'] = 99999;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('forbidden Product Data field');
        $this->serviceReturning($payload)->generate($product, $job->config_json, $job, $item);

        $product->refresh();
        $this->assertSame(42000, $product->btu);
    }

    public function test_editorial_guard_ignore_mode_keeps_diagnostic_but_not_review_warning(): void
    {
        app(\App\Services\Settings\SettingService::class)->set('CONTENT_TOO_SHORT', 'IGNORE', 'ai_guard_policy');
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850));
        $payload['warnings'][] = 'content_too_short:459/800';

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('content_too_short:459/800', $result['payload']['warnings']);
        $this->assertContains('IGNORE', array_column($result['payload']['guard_diagnostics'], 'effect'));
    }

    public function test_fact_policy_off_prevents_legacy_product_marketing_rewriter_from_overriding_admin(): void
    {
        app(\App\Services\Settings\SettingService::class)->set('ai_fact_check.policies', ['modules'=>['product'=>['chinh_hang'=>['mode'=>'OFF','fallback'=>'REVIEW_REQUIRED']]]]);
        $product=$this->product();
        $payload=$this->validPayload(content: $this->content(850).'<p>Sản phẩm chính hãng.</p>');
        $result=$this->serviceReturning($payload)->generate($product,$this->config(['apply_mode'=>'needs_review']));
        $this->assertStringContainsString('chính hãng',$result['payload']['content_html']);
        $this->assertNotContains('chinh_hang',$result['payload']['blocked_claims']);
        $this->assertNull($product->fresh()->long_description);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('editorialSettings')]
    public function test_requested_faq_count_and_missing_headings_follow_the_editorial_setting(string $mode): void
    {
        $product = $this->product();
        $settings = app(\App\Services\Settings\SettingService::class);
        foreach (['MISSING_H2_H3', 'MISSING_FAQ'] as $key) {
            $settings->set($key, $mode, 'ai_guard_policy');
        }
        $payload = $this->validPayload(content: str_replace(['<h2>', '</h2>', '<h3>', '</h3>'], ['<p>', '</p>', '<p>', '</p>'], $this->content(850)));
        $payload['faq'] = array_slice($payload['faq'], 0, 1);
        $result = $this->serviceReturning($payload)->generate($product, $this->config());
        foreach (['missing_h2_h3', 'missing_faq'] as $issue) {
            $this->assertSame($mode === 'WARN', in_array($issue, $result['payload']['warnings'], true));
            $this->assertSame($mode === 'BLOCK', in_array($issue, $result['payload']['blocked_claims'], true));
        }
        $this->assertNull($product->fresh()->long_description);
    }

    public static function editorialSettings(): array
    {
        return [['IGNORE'], ['WARN'], ['BLOCK']];
    }

    public function test_editorial_guard_block_mode_preserves_evidence_and_blocks_review(): void
    {
        app(\App\Services\Settings\SettingService::class)->set('CONTENT_TOO_SHORT', 'BLOCK', 'ai_guard_policy');
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850));
        $payload['warnings'][] = 'content_too_short:459/800';

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertSame('blocked', $result['status']);
        $this->assertContains('content_too_short:459/800', $result['payload']['blocked_claims']);
    }

    public function test_legacy_draft_without_technical_context_snapshot_is_blocked(): void
    {
        $product = $this->product(['btu' => 42650]);
        $job = AiProductJob::create([
            'type' => 'generate_ai_content',
            'scope' => 'selected',
            'status' => 'queued',
            'total' => 1,
            'config_json' => $this->config(['apply_mode' => 'draft_only']),
        ]);
        $item = $job->items()->create([
            'product_id' => $product->id,
            'status' => 'needs_review',
            'generated_payload_json' => $this->validPayload(),
            'token_usage_json' => [],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('STALE_TECHNICAL_CONTEXT');
        app(AIProductContentSystem::class)->applyLatestDraft($product, null);

        $this->assertSame('blocked', $item->refresh()->status);
        $this->assertSame('stale_technical_context', $item->failed_reason);
    }

    public function test_verified_noise_claim_from_specs_json_passes_fact_check(): void
    {
        $product = $this->product([
            'noise_level' => null,
            'specs_json' => [
                ['key' => 'outdoor_noise_db', 'label' => 'Độ ồn dàn nóng', 'value' => '54'],
            ],
        ]);
        $payload = $this->validPayload(content: $this->content(850).'<p>Độ ồn dàn nóng 54 dB cần được đối chiếu theo catalogue.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('unverified_numeric_claim:54 dB', $result['payload']['blocked_claims']);
    }

    public function test_verified_pipe_size_claims_from_specs_json_pass_fact_check(): void
    {
        $product = $this->product([
            'specs_json' => [
                ['key' => 'pipe_liquid', 'label' => 'Ống đồng lỏng', 'value' => '6.35 mm'],
                ['key' => 'pipe_gas', 'label' => 'Ống đồng gas', 'value' => '15.9 mm'],
            ],
        ]);
        $payload = $this->validPayload(content: $this->content(850).'<p>Ống đồng lỏng 6.35 mm và ống đồng gas 15.9 mm cần đối chiếu theo catalogue.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('unverified_numeric_claim:6.35 mm', $result['payload']['blocked_claims']);
        $this->assertNotContains('unverified_numeric_claim:15.9 mm', $result['payload']['blocked_claims']);
    }

    public function test_verified_refrigerant_charge_kg_claim_from_specs_json_passes_fact_check(): void
    {
        $product = $this->product([
            'specs_json' => [
                ['key' => 'refrigerant_charge_kg', 'label' => 'Lượng gas nạp sẵn', 'value' => '0.7'],
            ],
        ]);
        $payload = $this->validPayload(content: $this->content(850).'<p>Lượng gas nạp sẵn 0.7 kg cần đối chiếu theo catalogue.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('unverified_numeric_claim:0.7 kg', $result['payload']['blocked_claims']);
    }

    public function test_unverified_noise_claim_is_removed_before_draft_persistence(): void
    {
        $product = $this->product(['noise_level' => null, 'specs_json' => null]);
        $payload = $this->validPayload(content: $this->content(850).'<p>Độ ồn dàn nóng 54 dB cần được xác minh lại.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertContains(
            'unverified_claim_removed:54 db',
            $result['payload']['warnings'],
            json_encode($result['payload']['warnings'], JSON_UNESCAPED_UNICODE),
        );
        $this->assertStringNotContainsString('54 dB', $result['payload']['content_html']);
    }

    public function test_vat_claim_without_config_is_removed_before_fact_check(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Giá bán đã bao gồm VAT và cần xác nhận khi đặt hàng.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('vat', $result['payload']['blocked_claims']);
        $this->assertContains('unverified_claim_removed:vat', $result['payload']['warnings']);
        $this->assertStringNotContainsString('VAT', $result['payload']['content_html']);
    }

    public function test_vat_claim_is_kept_when_product_price_includes_vat(): void
    {
        $product = $this->product(['price_includes_vat' => true]);
        $payload = $this->validPayload(content: $this->content(850).'<p>Gia ban da bao gom VAT va can xac nhan khi dat hang.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('vat', $result['payload']['blocked_claims']);
        $this->assertNotContains('unverified_claim_removed:vat', $result['payload']['warnings']);
        $this->assertStringContainsString('VAT', $result['payload']['content_html']);
    }

    public function test_free_install_claim_without_policy_is_removed_before_fact_check(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Dịch vụ miễn phí lắp đặt cần được xác nhận theo chính sách bán hàng.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('mien_phi', $result['payload']['blocked_claims']);
        $this->assertContains('unverified_claim_removed:mien_phi', $result['payload']['warnings']);
        $this->assertStringNotContainsString('miễn phí', $result['payload']['content_html']);
    }

    public function test_best_claim_without_policy_is_removed_before_fact_check(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Đây là lựa chọn tốt nhất cho công trình thương mại.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertNotContains('tot_nhat', $result['payload']['blocked_claims']);
        $this->assertContains('unverified_claim_removed:tot_nhat', $result['payload']['warnings']);
        $this->assertStringNotContainsString('tốt nhất', $result['payload']['content_html']);
    }

    public function test_one_hundred_percent_official_claim_without_source_is_blocked(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Sản phẩm chính hãng 100% cần có giấy tờ xác minh trước khi công bố.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'needs_review']));

        $this->assertContains('percent_100', $result['payload']['blocked_claims']);
    }

    public function test_valid_content_seo_and_merchant_payload_auto_applies_successfully(): void
    {
        $product = $this->product();

        $this->serviceReturning($this->validPayload())->generate($product, $this->config(['apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertNotEmpty($product->short_description);
        $this->assertNotEmpty($product->long_description);
        $this->assertNotEmpty($product->seo_title);
        $this->assertNotEmpty($product->seo_description);
        $this->assertNotEmpty($product->merchant_title);
        $this->assertNotEmpty($product->merchant_description);
    }

    public function test_ai_never_changes_model_sku_specs_brand_or_category(): void
    {
        $brand = Brand::factory()->create(['name' => 'Original Brand']);
        $category = ProductCategory::factory()->create(['name' => 'Original Category']);
        $product = $this->product([
            'brand_id' => $brand->id,
            'product_category_id' => $category->id,
            'model_code' => 'ORIGINAL-MODEL',
            'sku' => 'ORIGINAL-SKU',
            'specs_json' => [['key' => 'pipe_liquid', 'value' => '6.35']],
        ]);
        $payload = $this->validPayload();
        $payload['model_code'] = 'AI-MODEL';
        $payload['sku'] = 'AI-SKU';
        $payload['brand_id'] = Brand::factory()->create()->id;
        $payload['product_category_id'] = ProductCategory::factory()->create()->id;
        $payload['technical_specs_json'] = [['key' => 'noise', 'value' => '10 dB']];
        $payload['specs_json'] = [['key' => 'noise', 'value' => '10 dB']];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('forbidden Product Data field');
        $this->serviceReturning($payload)->generate($product, $this->config(['apply_mode' => 'auto_apply']));

        $product->refresh();
        $this->assertSame('ORIGINAL-MODEL', $product->model_code);
        $this->assertSame('ORIGINAL-SKU', $product->sku);
        $this->assertSame($brand->id, $product->brand_id);
        $this->assertSame($category->id, $product->product_category_id);
        $this->assertSame([['key' => 'pipe_liquid', 'value' => '6.35']], $product->specs_json);
    }

    public function test_bulk_ai_product_updates_content_layer_only(): void
    {
        $products = Product::factory()->count(2)->create([
            'model_code' => 'BULK-MODEL',
            'sku' => null,
            'btu' => 42000,
            'specs_json' => [['key' => 'pipe_liquid', 'value' => '6.35']],
        ]);
        $payload = $this->validPayload();
        $service = $this->serviceReturning($payload);

        foreach ($products as $product) {
            $service->generate($product, $this->config(['apply_mode' => 'auto_apply']));
        }

        foreach ($products as $product) {
            $product->refresh();
            $this->assertSame('BULK-MODEL', $product->model_code);
            $this->assertSame(42000, $product->btu);
            $this->assertSame([['key' => 'pipe_liquid', 'value' => '6.35']], $product->specs_json);
            $this->assertNotEmpty($product->long_description);
        }
    }

    public function test_generate_persists_field_level_draft_even_when_fact_check_warns(): void
    {
        $product = $this->product();
        $payload = $this->validPayload(content: $this->content(850).'<p>Khu vuc 60m2 can duoc xac minh lai.</p>');
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 1, 'config_json' => $this->config()]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);

        $this->serviceReturning($payload)->generate($product, $job->config_json, $job, $item);

        $draft = AiProductDraft::first();
        $this->assertNotNull($draft);
        $this->assertSame($product->id, $draft->product_id);
        $this->assertArrayHasKey('content_html', $draft->field_status_json);
        $this->assertSame($draft->id, $item->refresh()->draft_id);
    }

    public function test_content_length_failure_preserves_sanitized_output_and_validation_evidence(): void
    {
        $product = $this->product();
        $job = AiProductJob::create([
            'type' => 'generate_ai_content',
            'scope' => 'selected',
            'status' => 'queued',
            'total' => 1,
            'config_json' => $this->config(),
        ]);
        $item = $job->items()->create(['product_id' => $product->id, 'status' => 'queued']);
        $payload = $this->validPayload(content: '<h2>Thông tin</h2><h3>Phạm vi</h3><p>Ngắn.</p>');

        $result = $this->serviceReturning($payload)->generate($product, $job->config_json, $job, $item);

        $item->refresh();
        $this->assertSame('needs_review', $result['status']);
        $this->assertNotNull($item->draft_id);
        $this->assertIsArray($item->generated_payload_json);
        $this->assertSame('needs_review', $item->draft->status);
        $this->assertTrue(collect($item->warnings_json)->contains(
            fn (string $warning): bool => str_starts_with($warning, 'content_too_short:')
        ));
        $this->assertStringContainsString('Ngắn.', strip_tags($item->generated_payload_json['content_html']));
    }

    public function test_short_content_gets_one_content_only_recovery_attempt(): void
    {
        $product = $this->product();
        $short = $this->validPayload(content: '<h2>Ngắn</h2><h3>Phạm vi</h3><p>Nội dung.</p>');
        $valid = $this->validPayload(content: $this->content(850));
        $manager = Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(
            ['json' => $short, 'content' => json_encode($short), 'tokens_used' => 100, 'latency_ms' => 10, 'provider' => 'custom', 'model' => 'gpt-test'],
        );
        $system = new AIProductContentSystem($manager, app(AIProductSeoScorer::class), app(AIProductContentSanitizer::class));

        $result = $system->generate($product, $this->config(['retry_short_content' => true]));

        $this->assertSame('needs_review', $result['status']);
        $this->assertTrue(collect($result['payload']['warnings'])->contains(
            fn (string $warning): bool => str_starts_with($warning, 'content_too_short:')
        ));
    }

    public function test_draft_score_and_warnings_use_generated_payload_not_stale_product(): void
    {
        $product = $this->product();
        $result = $this->serviceReturning($this->validPayload())->generate($product, $this->config());

        $this->assertGreaterThan($result['score_before']['score'], $result['score_after']['score']);
        $this->assertNotContains('missing_content', $result['payload']['warnings']);
        $this->assertNotContains('missing_seo', $result['payload']['warnings']);
        $this->assertNotContains('missing_faq', $result['payload']['warnings']);
    }

    public function test_strict_draft_only_keeps_product_row_unchanged_while_persisting_draft(): void
    {
        $product = $this->product(['ai_status' => 'not_generated']);
        $before = $product->fresh()->getAttributes();

        $result = $this->serviceReturning($this->validPayload())->generate(
            $product,
            $this->config([
                'draft_only_strict' => true,
                'apply_mode' => 'auto_apply',
                'outputs' => ['content' => true],
            ])
        );

        $this->assertContains($result['status'], ['needs_review', 'completed_with_warnings', 'completed_verified']);
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertDatabaseHas('ai_product_drafts', ['product_id' => $product->id]);
    }

    public function test_retry_failed_item_with_existing_draft_patches_fields_without_full_generate(): void
    {
        $product = $this->product();
        $job = AiProductJob::create(['type' => 'generate_ai_content', 'scope' => 'selected', 'status' => 'queued', 'total' => 1, 'config_json' => $this->config()]);
        $item = $job->items()->create([
            'product_id' => $product->id,
            'status' => 'failed',
            'retry_count' => 1,
            'generated_payload_json' => array_merge($this->validPayload(), [
                'blocked_claims' => ['unverified_numeric_claim:60m2'],
                'warnings' => [],
            ]),
        ]);
        $draft = AiProductDraft::create([
            'job_id' => $job->id,
            'product_id' => $product->id,
            'normalized_output_json' => $item->generated_payload_json,
            'field_status_json' => ['content_html' => 'needs_patch'],
            'validation_errors_json' => [[
                'field' => 'content_html',
                'severity' => 'warning',
                'claim' => '60m2',
                'reason' => 'fact_check',
                'suggested_action' => 'remove',
                'replacement' => '',
            ]],
            'status' => 'failed',
        ]);
        $item->update(['draft_id' => $draft->id]);
        $aiManager = Mockery::mock(AIManager::class);
        $aiManager->shouldNotReceive('generate');
        $system = new AIProductContentSystem($aiManager, app(AIProductSeoScorer::class), app(AIProductContentSanitizer::class));

        $result = $system->retryDraftPatch($product, $item, $job);

        $this->assertSame('needs_review', $result['status']);
        $this->assertSame('needs_review', $item->refresh()->status);
        $this->assertSame([], $item->generated_payload_json['blocked_claims']);
        $this->assertSame(['content_html'], $item->token_usage_json['patched_fields']);
    }

    private function serviceReturning(array $payload): AIProductContentSystem
    {
        return new AIProductContentSystem($this->aiManagerReturning($payload), app(AIProductSeoScorer::class), app(AIProductContentSanitizer::class));
    }

    private function aiManagerReturning(array $payload): AIManager
    {
        $aiManager = Mockery::mock(AIManager::class);
        $aiManager->shouldReceive('generate')->andReturn([
            'json' => $payload,
            'content' => json_encode($payload),
            'tokens_used' => 123,
            'latency_ms' => 20,
            'provider' => 'custom',
            'model' => 'gpt-test',
        ]);

        return $aiManager;
    }

    private function product(array $overrides = []): Product
    {
        return Product::factory()->create(array_merge([
            'name' => 'Điều hòa âm trần Gree Cassette 42000BTU',
            'model_code' => 'GCC42S6I',
            'sku' => 'GREE-GCC42S6I',
            'btu' => 42000,
            'capacity_kw' => 12.3,
            'refrigerant_gas' => 'R32',
            'voltage' => '1 pha',
            'short_description' => null,
            'long_description' => null,
            'seo_title' => null,
            'seo_description' => null,
        ], $overrides));
    }

    private function productWithStrongContent(): Product
    {
        $product = $this->product([
            'short_description' => 'Sản phẩm Gree Cassette GCC42S6I phù hợp văn phòng, showroom và không gian thương mại.',
            'long_description' => $this->content(900),
            'seo_title' => 'Điều hòa âm trần Gree GCC42S6I 42000BTU cho công trình',
            'seo_description' => mb_substr(str_repeat('Điều hòa âm trần Gree GCC42S6I 42000BTU cho văn phòng, showroom, tiết kiệm điện và vận hành ổn định. ', 3), 0, 150),
            'og_title' => 'Điều hòa âm trần Gree GCC42S6I',
            'og_description' => 'Gree cassette 42000BTU cho công trình thương mại.',
            'merchant_title' => 'Gree GCC42S6I 42000BTU',
            'merchant_description' => 'Điều hòa âm trần Gree cassette cho công trình.',
            'google_product_category' => '604',
            'product_type' => 'Điều hòa > Cassette > Gree',
        ]);
        $product->tags()->create(['name' => 'Gree Cassette']);
        $faq = Faq::create(['question' => 'Có phù hợp showroom không?', 'answer' => 'Có.', 'group' => 'product', 'is_active' => true]);
        $product->faqs()->attach($faq->id, ['sort_order' => 1]);

        return $product->refresh()->load(['tags', 'faqs']);
    }

    private function config(array $overrides = []): array
    {
        return array_merge([
            'action' => 'generate_ai_content',
            'mode' => 'missing_only',
            'depth' => 'seo',
            'tone' => 'hvac_expert',
            'batch_size' => 10,
            'apply_mode' => 'needs_review',
            'outputs' => [
                'content' => true,
                'seo' => true,
                'merchant' => true,
                'tags' => true,
                'faq' => true,
                'internal_links' => true,
                'og' => true,
            ],
        ], $overrides);
    }

    private function validPayload(int $contentWords = 850, array $warnings = [], ?string $content = null): array
    {
        return [
            'excerpt' => 'Điều hòa âm trần Gree Cassette GCC42S6I 42000BTU phù hợp không gian thương mại cần phân phối gió đều.',
            'content_html' => $content ?? $this->content($contentWords),
            'seo_title' => 'Điều hòa âm trần Gree GCC42S6I 42000BTU cho công trình',
            'meta_description' => mb_substr(str_repeat('Điều hòa âm trần Gree GCC42S6I 42000BTU cho văn phòng, showroom, tiết kiệm điện và vận hành ổn định. ', 3), 0, 150),
            'og_title' => 'Điều hòa âm trần Gree GCC42S6I 42000BTU',
            'og_description' => 'Giải pháp cassette Gree 42000BTU cho không gian thương mại.',
            'merchant_title' => 'Merchant title Gree Cassette 42000BTU',
            'merchant_description' => 'Merchant description cho điều hòa âm trần Gree cassette GCC42S6I 42000BTU.',
            'tags' => ['Gree', 'cassette', '42000BTU'],
            'faq' => [
                ['question' => 'Máy phù hợp diện tích nào?', 'answer' => 'Cần khảo sát tải nhiệt, nhưng nhóm 42.000 BTU thường dùng cho khu vực thương mại vừa.'],
                ['question' => 'Có nên dùng cho showroom không?', 'answer' => 'Có, nếu trần giả đủ điều kiện lắp đặt và cần gió phân phối đều.'],
                ['question' => 'Cần lưu ý gì khi lắp?', 'answer' => 'Cần kiểm tra thoát nước ngưng, chiều cao trần và vị trí dàn nóng.'],
            ],
            'internal_links' => [
                ['type' => 'product', 'anchor' => 'Xem điều hòa cassette', 'url' => '/dieu-hoa-cassette'],
            ],
            'warnings' => $warnings,
        ];
    }

    private function payloadWithoutVerifiedSpecs(int $contentWords = 260, array $warnings = []): array
    {
        $payload = $this->validPayload($contentWords, $warnings, $this->contentWithoutVerifiedSpecs($contentWords));
        $payload['excerpt'] = 'Điều hòa âm trần Gree Cassette phù hợp không gian thương mại cần khảo sát tải nhiệt trước khi chọn công suất.';
        $payload['seo_title'] = 'Điều hòa âm trần Gree Cassette cho công trình';
        $payload['meta_description'] = 'Điều hòa âm trần Gree Cassette cho văn phòng, showroom và không gian thương mại cần khảo sát tải nhiệt thực tế.';
        $payload['og_title'] = 'Điều hòa âm trần Gree Cassette';
        $payload['og_description'] = 'Giải pháp cassette Gree cho không gian thương mại.';
        $payload['merchant_title'] = 'Gree Cassette';
        $payload['merchant_description'] = 'Điều hòa âm trần Gree cassette cho công trình thương mại.';
        $payload['tags'] = ['Gree', 'cassette'];
        $payload['faq'] = [
            ['question' => 'Có nên dùng cho showroom không?', 'answer' => 'Có thể cân nhắc nếu trần giả đủ điều kiện lắp đặt và đã khảo sát tải nhiệt.'],
            ['question' => 'Cần dữ liệu gì trước khi chọn máy?', 'answer' => 'Cần diện tích, chiều cao trần, hướng nắng, số người và thiết bị tỏa nhiệt.'],
            ['question' => 'Khi thiếu thông số kỹ thuật nên làm gì?', 'answer' => 'Nên kiểm tra catalogue hoặc liên hệ kỹ thuật trước khi chốt phương án.'],
        ];

        return $payload;
    }

    private function content(int $words): string
    {
        $sentence = 'Gree Cassette GCC42S6I 42000BTU dùng cho văn phòng showroom trần giả phân phối gió đều tiết kiệm điện và cần khảo sát tải nhiệt thực tế. ';

        return '<h2>Giới thiệu sản phẩm</h2><p>'.str_repeat($sentence, (int) ceil($words / 20)).'</p>'
            .'<h2>Điểm nổi bật kỹ thuật</h2><h3>Phân phối gió cassette</h3><ul><li>Thiết kế âm trần phù hợp không gian thương mại.</li><li>Cần kiểm tra đường thoát nước ngưng.</li></ul>'
            .'<h2>Khi nào nên dùng</h2><p>'.str_repeat($sentence, 4).'</p>'
            .'<h2>Lưu ý lắp đặt/vận hành</h2><h3>Khảo sát thực tế</h3><p>'.str_repeat($sentence, 4).'</p>';
    }

    private function contentWithoutVerifiedSpecs(int $words): string
    {
        $sentence = 'Gree Cassette dùng cho văn phòng showroom trần giả cần khảo sát tải nhiệt thực tế trước khi chọn cấu hình. ';

        return '<h2>Giới thiệu sản phẩm</h2><p>'.str_repeat($sentence, (int) ceil($words / 14)).'</p>'
            .'<h2>Điểm nổi bật kỹ thuật</h2><h3>Thiết kế âm trần</h3><ul><li>Phù hợp không gian có trần giả.</li><li>Cần kiểm tra đường thoát nước ngưng.</li></ul>'
            .'<h2>Khi nào nên dùng</h2><p>'.str_repeat($sentence, 4).'</p>'
            .'<h2>Lưu ý lắp đặt/vận hành</h2><h3>Khảo sát thực tế</h3><p>'.str_repeat($sentence, 4).'</p>';
    }
}
