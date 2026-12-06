<?php

namespace Tests\Feature;

use App\Enums\AIContentJobStatus;
use App\Filament\Pages\ContentMediaLibrary;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Models\AiContentJob;
use App\Models\AiProductDraft;
use App\Models\AiProductJob;
use App\Models\AiProvider;
use App\Models\AiRequestLog;
use App\Models\MediaFile;
use App\Models\Post;
use App\Models\Product;
use App\Models\User;
use App\Services\AI\AIContentGovernance;
use App\Services\AI\AIManager;
use App\Services\AI\AIProviderPool;
use App\Services\AI\ArticleComposer;
use App\Services\AI\ArticleEvidenceValidator;
use App\Services\AI\ContentDraftEditor;
use App\Services\AI\ContentMediaResolver;
use App\Services\AI\ContentTask;
use App\Services\AI\HVACSeoContentEngine;
use App\Services\AI\ProviderCapabilities;
use App\Services\Content\RichHtmlSanitizer;
use App\Services\Product\AIProductDraftApplyService;
use App\Services\Settings\SettingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ContentStudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_capability_routing_and_manual_selection_never_route_images_to_text_model(): void
    {
        $text = $this->provider(['text', 'structured']);
        $image = $this->provider(['image_generation']);
        $pool = app(AIProviderPool::class);
        $this->assertSame($image->id, $pool->selectProvider('image', ['required_capabilities' => ['image_generation']])->id);
        $this->assertNull($pool->selectProvider('image', ['required_capabilities' => ['image_generation'], 'routing_mode' => 'manual', 'provider_id' => $text->id]));
        $this->assertNull($pool->selectProvider('vision', ['required_capabilities' => ['vision']]));
        $this->assertNull($pool->selectProvider('text', ['required_capabilities' => ['text'], 'max_cost_usd' => 0]));
    }

    public function test_exact_product_image_rejects_changed_brand_model_sku_and_unit_role(): void
    {
        Storage::fake('public');
        $product = Product::factory()->create();
        $image = $this->media($product);
        $resolver = app(ContentMediaResolver::class);
        $candidates = $resolver->candidates([$product]);
        $this->assertCount(1, $candidates);
        $this->assertNotNull($resolver->select(['product_id' => $product->id, 'image_role' => 'indoor'], $candidates));
        $this->assertNull($resolver->select(['product_id' => $product->id, 'image_role' => 'outdoor'], $candidates));
        foreach (['model_code' => 'DIFFERENT', 'sku' => 'WRONG', 'brand_id' => 999] as $key => $value) {
            $original = $image->content_evidence_json;
            $image->update(['content_evidence_json' => array_merge($original, [$key => $value])]);
            $this->assertSame([], $resolver->candidates([$product]));
            $image->update(['content_evidence_json' => $original]);
        }
        $image->update(['content_evidence_json' => array_merge($image->content_evidence_json, ['permission' => 'unknown'])]);
        $this->assertSame([], $resolver->candidates([$product]));
    }

    public function test_article_has_outline_grounded_sections_exact_media_and_safe_cms_html(): void
    {
        Storage::fake('public');
        $product = Product::factory()->create();
        $image = $this->media($product);
        $before = $product->fresh()->getRawOriginal();
        $manager = Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->withArgs(fn ($payload, $options) => $options['task_type'] === 'content_outline')
            ->andReturn(['json' => ['title' => 'Giới thiệu điều hòa', 'sections' => [
                ['id' => 'design', 'heading' => 'Thiết kế', 'product_id' => $product->id, 'image_role' => 'indoor', 'image_needed' => true, 'purpose' => 'Thiết kế thiết bị'],
            ]], 'provider' => 'mock', 'model' => 'text', 'tokens_used' => 10]);
        $manager->shouldReceive('generate')->once()->withArgs(fn ($payload, $options) => $options['task_type'] === 'content_writing')
            ->andReturn(['json' => ['excerpt' => 'Giới thiệu sản phẩm', 'seo_title' => 'Tư vấn điều hòa', 'meta_description' => 'Tư vấn theo công trình.',
                'sections' => [['id' => 'design', 'product_id' => $product->id, 'html' => '<p>Thiết kế phù hợp nhu cầu sử dụng.</p><img src="https://wrong.example/model.png" onerror="alert(1)">']]],
                'provider' => 'mock', 'model' => 'text', 'tokens_used' => 20]);
        $result = app(ArticleComposer::class)->generate($manager, ['products' => [(string) $product->id], 'image_mode' => 'auto'], 'Giới thiệu', 'studio-fixture');
        $this->assertSame($image->id, $result['studio']['sections'][0]['image']['media_id']);
        $this->assertStringContainsString('<figure><img', $result['content']);
        $this->assertStringContainsString('loading="lazy"', $result['content']);
        $this->assertStringNotContainsString('wrong.example', $result['content']);
        $this->assertSame($before, $product->fresh()->getRawOriginal());
        $this->assertSame(30, $result['tokens_used']);

        $post = Post::factory()->create();
        $job = AiContentJob::create(['topic' => 'Studio', 'status' => AIContentJobStatus::Completed,
            'input_payload' => ['target_post_id' => $post->id], 'output_meta' => ['studio' => $result['studio']], 'output_draft' => $result['content']]);
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $editor = app(ContentDraftEditor::class);
        $sections = $editor->sections($result['studio']);
        $sections[0]['caption'] = 'Ảnh sản phẩm đã kiểm chứng';
        $sections[0]['html'] = '<p>Nội dung đã biên tập.</p>';
        $editor->saveBlog($job, $user, $sections, hash('sha256', $job->output_draft));
        $this->assertStringContainsString('Nội dung đã biên tập', $job->fresh()->output_draft);
        $this->assertStringContainsString('Ảnh sản phẩm đã kiểm chứng', $job->fresh()->output_draft);
        $this->assertSame($post->content, $post->fresh()->content);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $sections[0]['caption'] = 'Caption lưu qua form thực tế';
        Livewire::actingAs($user)->test(EditPost::class, ['record' => $post->id])
            ->callAction('edit_studio_sections', ['expected_hash' => hash('sha256', $job->fresh()->output_draft), 'sections' => $sections])
            ->assertHasNoActionErrors();
        $this->assertStringContainsString('Caption lưu qua form thực tế', $job->fresh()->output_draft);
    }

    public function test_image_generation_validates_bytes_records_provenance_and_reuses_result(): void
    {
        Storage::fake('public');
        $this->provider(['image_generation'], ['image_price_usd' => 0.02, 'output_permission' => 'licensed', 'output_rights_source' => 'Approved terms']);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN0AAAAASUVORK5CYII=');
        Http::fake(['*' => Http::response(['data' => [['b64_json' => base64_encode($bytes)]]])]);
        $manager = app(AIManager::class);
        $options = ['max_cost_usd' => 0.03, 'context_id' => 'image-fixture'];
        $first = $manager->generateImage('Neutral HVAC illustration', $options);
        $second = $manager->generateImage('Neutral HVAC illustration', $options);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('generated_illustration', $first->content_evidence_json['classification']);
        Storage::disk('public')->assertExists($first->path);
        Http::assertSentCount(1);
    }

    public function test_gateway_reuses_completed_step_and_rejects_different_payload_for_same_operation(): void
    {
        $provider = $this->provider(['text', 'structured']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"answer":"ok"}']]], 'usage' => ['total_tokens' => 5]])]);
        $manager = app(AIManager::class);
        $options = ['context_id' => 'outline-idempotent', 'reuse_completed' => true,
            'require_json' => true, 'required_capabilities' => ['text', 'structured']];
        $first = $manager->generate(['prompt' => 'Plan'], $options);
        $this->assertEquals($first, $manager->generate(['prompt' => 'Plan'], $options));
        Http::assertSentCount(1);
        $this->expectExceptionMessage('CONTENT_OPERATION_PAYLOAD_CHANGED');
        $manager->generate(['prompt' => 'Different'], $options);
    }

    public function test_editor_rejects_stale_draft_and_unauthorized_actor(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $job = AiContentJob::create(['topic' => 'Draft', 'status' => AIContentJobStatus::Completed,
            'output_draft' => '<p>Original</p>']);
        $editor = app(ContentDraftEditor::class);
        try {
            $editor->saveBlog($job, $user, [], hash('sha256', $job->output_draft));
            $this->fail('Must require role permission');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->expectExceptionMessage('CONTENT_DRAFT_STALE');
        $editor->saveBlog($job, $user, [], hash('sha256', 'old'));
    }

    public function test_studio_honours_the_same_editorial_policy_as_normal_blog_generation(): void
    {
        $provider = $this->provider(['text', 'structured', 'long_form']);
        $provider->update(['model' => 'fake-content-studio']);
        $settings = app(SettingService::class);
        $settings->set('MISSING_FAQ', 'IGNORE', 'ai_guard_policy');
        $job = AiContentJob::create(['topic' => 'Hướng dẫn HVAC', 'status' => AIContentJobStatus::Queued,
            'input_payload' => ['studio_task' => ['type' => 'blog']]]);
        $engine = app(HVACSeoContentEngine::class);
        $result = $engine->generate(app(AIManager::class), $job, 'studio-ignore');
        $this->assertNotContains('missing_faq', $result['warnings']);
        $settings->set('MISSING_FAQ', 'BLOCK', 'ai_guard_policy');
        $this->expectExceptionMessage('missing_faq');
        $engine->generate(app(AIManager::class), $job, 'studio-block');
    }

    public function test_invalid_image_bytes_and_missing_rights_cannot_create_media(): void
    {
        Storage::fake('public');
        $provider = $this->provider(['image_generation'], ['image_price_usd' => 0.02]);
        Http::fake(['*' => Http::response(['data' => [['b64_json' => base64_encode('<script>bad</script>')]]])]);
        try {
            app(AIManager::class)->generateImage('Illustration', ['max_cost_usd' => 0.03]);
            $this->fail('Image rights must be confirmed before requesting');
        } catch (\RuntimeException $error) {
            $this->assertSame('IMAGE_OUTPUT_RIGHTS_UNCONFIRMED', $error->getMessage());
        }
        Http::assertNothingSent();
        $provider->update(['routing_config_json' => ['image_price_usd' => 0.02, 'output_permission' => 'licensed', 'output_rights_source' => 'Approved terms']]);
        try {
            app(AIManager::class)->generateImage('Illustration', ['max_cost_usd' => 0.01]);
            $this->fail('Budget must apply before requesting');
        } catch (\RuntimeException $error) {
            $this->assertSame('IMAGE_CAPABILITY_UNAVAILABLE', $error->getMessage());
        }
        Http::assertNothingSent();
        try {
            app(AIManager::class)->generateImage('Illustration', ['max_cost_usd' => 0.03]);
            $this->fail('Non-image bytes must be rejected');
        } catch (\RuntimeException $error) {
            $this->assertSame('IMAGE_PAYLOAD_INVALID', $error->getMessage());
        }
        $this->assertSame(0, MediaFile::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_preferred_fallback_model_and_invalid_pricing_are_handled_without_capability_downgrade(): void
    {
        $primary = $this->provider(['text', 'structured']);
        $preferred = $this->provider(['text', 'structured'], ['input_per_million' => -1, 'output_per_million' => 2]);
        $preferred->update(['priority' => 'fallback']);
        $context = ['required_capabilities' => ['text', 'structured'], 'routing_mode' => 'preferred', 'provider_id' => $preferred->id];
        $this->assertSame($preferred->id, app(AIProviderPool::class)->selectProvider('text', $context)->id);
        $this->assertNull(app(ProviderCapabilities::class)->estimate($preferred, []));
        $primary->update(['status' => 'inactive']);
        $this->assertNull(app(AIProviderPool::class)->selectProvider('text', $context + ['max_cost_usd' => 1]));
        $this->assertNull(app(AIProviderPool::class)->selectProvider('vision', ['required_capabilities' => ['vision']]));
    }

    public function test_stale_product_and_media_cannot_be_applied_to_blog(): void
    {
        Storage::fake('public');
        $product = Product::factory()->create();
        $media = $this->media($product);
        $studio = $this->studio($product, $media);
        $editor = app(ContentDraftEditor::class);
        $editor->assertReadyForApply($studio, $studio['rendered_html']);
        $product->update(['sku' => 'CHANGED-AFTER-GENERATION']);
        try {
            $editor->assertReadyForApply($studio, $studio['rendered_html']);
            $this->fail('A changed identity must invalidate content evidence');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('CONTENT_PRODUCT_EVIDENCE_STALE', $error->getMessage());
        }
        $product->refresh();
        $studio['evidence_hashes'][$product->id] = app(ArticleComposer::class)->evidenceHash($product);
        Storage::disk('public')->put($media->path, 'changed bytes');
        $this->expectExceptionMessage('CONTENT_IMAGE_PRODUCT_MISMATCH_OR_RIGHTS_MISSING');
        $editor->assertReadyForApply($studio, $studio['rendered_html']);
    }

    public function test_only_published_existing_internal_links_survive_serialization(): void
    {
        $product = Product::factory()->create(['is_active' => true]);
        $post = Post::factory()->create(['status' => 'published', 'published_at' => now()->subMinute()]);
        $draft = Post::factory()->create(['status' => 'draft']);
        $composer = app(ArticleComposer::class);
        $body = $composer->sanitizeText('<a href="'.route('product.show', $product->slug).'">Product</a>'
            .'<a href="'.route('blog.show', $post->slug).'">Published</a>'
            .'<a href="'.route('blog.show', $draft->slug).'">Draft</a>'
            .'<a href="https://external.invalid/">External</a><img src="/untrusted.png">');
        $this->assertSame(2, substr_count($body, '<a '));
        $this->assertStringNotContainsString('external.invalid', $body);
        $this->assertStringNotContainsString('<img', $body);
        $this->assertStringNotContainsString($draft->slug, $body);
    }

    public function test_unverified_claim_is_omitted_and_verified_contradiction_stays_blocked(): void
    {
        $product = Product::factory()->create(['technical_capacity_btu' => null, 'btu' => null]);
        $context = app(AIContentGovernance::class)->buildProductContext($product);
        $result = app(ArticleEvidenceValidator::class)->validate('<p>Công suất 24.000 BTU.</p><p>Khảo sát công trình trước khi lựa chọn.</p>', $context);
        $this->assertStringNotContainsString('24.000', $result['text']);
        $this->assertStringContainsString('Khảo sát công trình', $result['text']);
        $product->update(['technical_capacity_btu' => 24000, 'technical_capacity_status' => 'verified_candidate']);
        $context = app(AIContentGovernance::class)->buildProductContext($product->fresh());
        $this->expectExceptionMessage('CONTENT_FACT_CHECK_BLOCKED');
        app(ArticleEvidenceValidator::class)->validate('<p>Công suất kỹ thuật 30.000 BTU.</p>', $context);
    }

    private function studio(Product $product, MediaFile $media): array
    {
        $image = app(ContentMediaResolver::class)->candidates([$product], [$media->id])[0];
        $sections = [['id' => 'design', 'heading' => 'Thiết kế', 'html' => '<p>Khảo sát công trình.</p>',
            'product_id' => $product->id, 'image' => $image]];

        return ['task' => ContentTask::normalize(['products' => [$product->id]]),
            'evidence_hashes' => [$product->id => app(ArticleComposer::class)->evidenceHash($product)],
            'outline' => ['sections' => [['id' => 'design', 'image_role' => 'indoor']]], 'sections' => $sections,
            'rendered_html' => app(ArticleComposer::class)->serialize($sections), 'steps' => []];
    }

    public function test_product_review_and_explicit_approval_cannot_expand_requested_output_fields(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $product = Product::factory()->create();
        $job = AiProductJob::create(['type' => 'product_content', 'scope' => 'selected',
            'config_json' => ['outputs' => ['content' => true, 'seo' => false, 'faq' => false]]]);
        $draft = AiProductDraft::create(['product_id' => $product->id, 'job_id' => $job->id,
            'status' => 'needs_review', 'normalized_output_json' => ['content_html' => '<h2>Nội dung</h2><p>Tư vấn sử dụng.</p>',
                'seo_title' => 'Do not overwrite manual SEO', 'faq' => [], 'blocked_claims' => []], 'warnings_json' => []]);
        $service = app(AIProductDraftApplyService::class);
        $this->assertSame(['content_html'], array_keys($service->reviewChanges($draft)));
        $approved = $service->approve($draft, $actor->id, $actor, 'Selected scope', ['content_html', 'seo_title', 'faq']);
        $this->assertSame(['content_html'], $approved->approved_fields_json);
    }

    public function test_comparison_keeps_each_product_fact_and_image_separate(): void
    {
        Storage::fake('public');
        $products = Product::factory()->count(2)->create(['technical_capacity_status' => 'verified_candidate']);
        $products[0]->update(['technical_capacity_btu' => 24000]);
        $products[1]->update(['technical_capacity_btu' => 36000]);
        $images = $products->map(fn ($product) => $this->media($product));
        $outline = $products->map(fn ($product) => ['id' => 'p'.$product->id, 'heading' => 'Thiết kế thiết bị',
            'product_id' => $product->id, 'image_role' => 'indoor', 'image_needed' => true, 'purpose' => 'Giới thiệu sản phẩm'])->all();
        $manager = Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->withArgs(fn ($payload, $options) => $options['task_type'] === 'content_outline')
            ->andReturn(['json' => ['title' => 'So sánh thiết bị điều hòa', 'sections' => $outline]]);
        $manager->shouldReceive('generate')->once()->withArgs(fn ($payload, $options) => $options['task_type'] === 'content_writing')
            ->andReturn(['json' => ['excerpt' => 'So sánh thiết bị.', 'seo_title' => 'Tư vấn thiết bị', 'meta_description' => 'Lựa chọn theo công trình.',
                'sections' => $products->map(fn ($product) => ['id' => 'p'.$product->id, 'product_id' => $product->id,
                    'html' => '<p>Công suất kỹ thuật '.number_format($product->technical_capacity_btu, 0, ',', '.').' BTU.</p>'])->all()]]);
        $result = app(ArticleComposer::class)->generate($manager,
            ['type' => 'comparison', 'products' => $products->modelKeys(), 'image_mode' => 'auto'], 'So sánh', 'comparison');
        foreach ($result['studio']['sections'] as $i => $section) {
            $this->assertSame($products[$i]->id, $section['product_id']);
            $this->assertSame($images[$i]->id, $section['image']['media_id']);
            $this->assertStringContainsString(number_format($products[$i]->technical_capacity_btu, 0, ',', '.'), $section['html']);
        }
    }

    public function test_section_rewrite_keeps_image_and_bills_only_the_single_text_step(): void
    {
        Storage::fake('public');
        $provider = $this->provider(['text', 'structured', 'rewrite']);
        $provider->update(['model' => 'fake-content-studio']);
        $product = Product::factory()->create();
        $studio = $this->studio($product, $this->media($product));
        $studio['sections'][] = ['id' => 'unchanged', 'heading' => 'Khảo sát', 'html' => '<p>Không sửa phần này.</p>', 'product_id' => $product->id, 'image' => null, 'image_status' => 'none'];
        $studio['outline']['sections'][] = ['id' => 'unchanged', 'image_role' => 'indoor'];
        $studio['rendered_html'] = app(ArticleComposer::class)->serialize($studio['sections']);
        $job = AiContentJob::create(['topic' => 'Test', 'status' => AIContentJobStatus::Completed,
            'output_draft' => $studio['rendered_html'], 'output_meta' => ['studio' => $studio]]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $editor = app(ContentDraftEditor::class);
        $lock = Cache::lock('studio-draft-ai_content_jobs-'.$job->id, 180);
        $lock->get();
        try {
            $editor->rewriteDraft($job, $actor, 'design', 'Viết lại', hash('sha256', $job->output_draft), 'only-one-section');
            $this->fail('Concurrent request should stop before provider');
        } catch (\RuntimeException $error) {
            $this->assertSame('CONTENT_DRAFT_OPERATION_IN_PROGRESS', $error->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame(0, AiRequestLog::count());
        $editor->rewriteDraft($job, $actor, 'design', 'Viết lại', hash('sha256', $job->output_draft), 'only-one-section');
        $edited = $job->fresh()->output_meta['studio'];
        $this->assertEquals($studio['sections'][1], $edited['sections'][1]);
        $this->assertSame($studio['sections'][0]['image']['media_id'], $edited['sections'][0]['image']['media_id']);
        $this->assertStringContainsString('đã được viết lại', $edited['sections'][0]['html']);
        $this->assertSame(1, AiRequestLog::count());
        $this->assertSame('section_rewrite', $edited['steps'][0]['operation']);
    }

    public function test_media_library_registration_requires_an_actual_product_attachment_and_rights(): void
    {
        Storage::fake('public');
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $product = Product::factory()->create();
        $media = $this->media($product);
        $media->update(['content_evidence_json' => null]);
        Livewire::actingAs($actor)->test(ContentMediaLibrary::class)
            ->set('productId', $product->id)->set('path', $media->path)->set('permission', 'licensed')
            ->set('source', 'Terms approved by owner')->set('alt', 'Ảnh sản phẩm')->set('unitRole', 'indoor')
            ->call('register')->assertHasNoErrors()->call('register')->assertHasNoErrors();
        $this->assertSame(1, MediaFile::count());
        $this->assertSame($actor->id, $media->fresh()->content_evidence_json['reviewed_by']);
        $this->assertCount(1, app(ContentMediaResolver::class)->candidates([$product]));
    }

    public function test_additive_migration_can_resume_and_refuses_to_drop_evidence(): void
    {
        $migration = require database_path('migrations/2026_12_06_000001_add_ai_content_capabilities_and_media_evidence.php');
        $migration->up();
        $this->provider(['text']);
        try {
            $migration->down();
            $this->fail('Evidence-bearing columns must not be dropped');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('preserve columns', $error->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('ai_providers', 'capabilities_json'));
        $this->assertTrue(Schema::hasColumn('media_files', 'content_evidence_json'));
    }

    public function test_rich_content_canonicalizes_unquoted_and_encoded_unsafe_urls(): void
    {
        $result = app(RichHtmlSanitizer::class)->sanitize(
            '<a href=javascript:alert(1) onclick=alert(2)>Bad</a><a href="jav&#x61;script:alert(1)">Bad encoded</a>'
            .'<img src="data:image/svg+xml,bad" onerror="alert(1)"><img src="/verified.png" srcset="/other.png 2x" alt="Safe">');
        $this->assertStringNotContainsString('javascript', strtolower($result));
        $this->assertStringNotContainsString('onerror', strtolower($result));
        $this->assertStringNotContainsString('srcset', strtolower($result));
        $this->assertStringContainsString('<img src="/verified.png" alt="Safe" loading="lazy">', $result);
    }

    private function provider(array $capabilities, array $routing = []): AiProvider
    {
        return AiProvider::create(['provider' => 'custom', 'name' => 'Test', 'model' => 'image-or-text-test',
            'api_key' => 'test', 'endpoint' => 'https://provider.example/v1', 'status' => 'active',
            'priority' => 'primary', 'weight' => 1, 'capabilities_json' => $capabilities, 'routing_config_json' => $routing]);
    }

    private function media(Product $product): MediaFile
    {
        $path = 'studio/'.$product->id.'.png';
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN0AAAAASUVORK5CYII=');
        Storage::disk('public')->put($path, $bytes);
        $product->update(['main_image' => $path]);

        return MediaFile::create(['disk' => 'public', 'path' => $path, 'mime_type' => 'image/png', 'size' => strlen($bytes),
            'source_type' => Product::class, 'source_id' => $product->id, 'original_name' => 'Product',
            'content_evidence_json' => ['permission' => 'owned', 'classification' => 'product_photo',
                'identity_status' => 'verified', 'model_code' => $product->model_code, 'sku' => $product->sku,
                'brand_id' => $product->brand_id, 'unit_role' => 'indoor', 'sha256' => hash('sha256', $bytes)]]);
    }
}
