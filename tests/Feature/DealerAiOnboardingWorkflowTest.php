<?php

namespace Tests\Feature;

use App\Filament\Resources\Dealers\Pages\EditDealer;
use App\Jobs\GenerateBlogDraftJob;
use App\Jobs\GenerateDealerDraftJob;
use App\Models\AdministrativeUnit;
use App\Models\AiProvider;
use App\Models\Dealer;
use App\Models\User;
use App\Services\AI\AiGuardPolicy;
use App\Services\AI\AIManager;
use App\Services\AI\DealerAiWorkflowService;
use App\Services\AI\DealerFactCheckBlockedException;
use App\Services\AI\HVACSeoContentEngine;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Settings\SettingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DealerAiOnboardingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['queue.default' => 'sync']);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

        return $user;
    }

    private function dealer(): Dealer
    {
        $province = AdministrativeUnit::create(['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'province', 'code' => '01', 'name' => 'Hà Nội', 'full_name' => 'Hà Nội', 'slug' => 'ha-noi']);
        $ward = AdministrativeUnit::create(['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'ward', 'code' => '00001', 'name' => 'Ba Đình', 'full_name' => 'Phường Ba Đình', 'slug' => 'ba-dinh', 'parent_id' => $province->id]);

        return Dealer::create(['code' => 'DL-AI', 'name' => 'Điện Lạnh Minh Phát', 'address_line' => '1 Phố HVAC', 'province_id' => $province->id, 'ward_id' => $ward->id, 'is_active' => true]);
    }

    public function test_unsaved_dealer_cannot_queue_a_job(): void
    {
        Bus::fake();
        try {
            app(DealerAiWorkflowService::class)->create(new Dealer(['name' => 'Unsaved']), $this->admin(), ['description']);
            $this->fail('An unsaved Dealer must not queue AI work.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('Lưu bản nháp', $error->getMessage());
        }
        $this->assertDatabaseCount('ai_content_jobs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_settings_defaults_and_mandatory_review_contract(): void
    {
        $settings = app(DealerOnboardingSettings::class);
        $this->assertSame('default_v1', $settings->get('ai_default_prompt'));
        $this->assertSame('professional', $settings->get('ai_default_tone'));
        $this->assertSame('standard', $settings->get('ai_default_length'));
        $this->assertTrue($settings->get('ai_generate_seo_enabled'));
        $this->assertTrue($settings->get('ai_draft_review_required'));
        $this->assertSame('default', $settings->describe('ai_draft_review_required')['source']);
        app(SettingService::class)->set('dealer_onboarding.ai_draft_review_required', false);
        $forced = $settings->describe('ai_draft_review_required');
        $this->assertFalse($forced['configured']);
        $this->assertTrue($forced['effective']);
        $this->assertSame('mandatory_contract', $forced['source']);
    }

    public function test_create_honors_seo_toggle_and_optional_options_array(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        app(SettingService::class)->set('dealer_onboarding.ai_generate_seo_enabled', false);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create(
            $dealer, $admin, ['short_description', 'description', 'seo_title'], 'professional', 'friendly', 'service_v1', false,
            ['routing_mode' => 'auto'],
            ['length' => 'concise', 'keywords' => 'điều hòa', 'focus' => 'dịch vụ lắp đặt', 'review_notes' => 'Kiểm tra địa chỉ']
        );
        $this->assertSame(['short_description', 'description'], data_get($job->input_payload, 'requested_fields'));
        $this->assertSame('concise', data_get($job->input_payload, 'length'));
        $this->assertSame('friendly', data_get($job->input_payload, 'tone'));
        $this->assertSame('Kiểm tra địa chỉ', data_get($job->input_payload, 'review_notes'));
        $this->assertSame('not_requested', data_get($job->input_payload, 'research_status'));
        $this->assertTrue(data_get($job->input_payload, 'review_required'));
    }

    public function test_research_is_explicitly_not_configured_without_adapter(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description'], 'professional', 'professional', 'default_v1', true);
        $this->assertSame('NOT_CONFIGURED_OPTIONAL', data_get($job->input_payload, 'research_status'));
        Http::assertNothingSent();
    }

    public function test_prompt_profile_bodies_are_used_when_provider_exists(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $captured = null;
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturnUsing(function (array $payload, array $options) use (&$captured) {
            $captured = [$payload, $options];

            return ['json' => [
                'short_description' => 'Điện Lạnh Minh Phát tư vấn điều hòa tại 1 Phố HVAC.',
                'description' => "Điện Lạnh Minh Phát hỗ trợ tư vấn điều hòa theo nhu cầu công trình.\nĐịa chỉ: 1 Phố HVAC. Liên hệ để khảo sát thực tế.",
            ], 'provider' => 'custom', 'model' => 'mock', 'tokens_used' => 12];
        });
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['short_description', 'description'], 'professional', 'natural', 'local_seo_v1', false, [], ['length' => 'detailed', 'focus' => 'địa phương']);
        app(DealerAiWorkflowService::class)->generate($job, $manager);
        $this->assertStringContainsString('địa phương', $captured[0]['system']);
        $this->assertStringContainsString('length=detailed', $captured[0]['prompt']);
        $this->assertStringContainsString('Tự nhiên', config('ai-dealer.tones.natural'));
        $this->assertSame(4500, $captured[1]['max_tokens']);
        $this->assertNotEmpty(data_get($job->fresh()->output_meta, 'snippets.short_description'));
        Http::assertNothingSent();
    }

    public function test_warn_chinh_hang_does_not_fail_generate(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact('global', 'chinh_hang', 'WARN', 'REVIEW_REQUIRED', 'Editorial review', $policy->factSnapshot()['version'], $admin);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->andReturn(['json' => ['description' => 'Sản phẩm chính hãng.'], 'provider' => 'mock', 'model' => 'mock']);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        $draft = app(DealerAiWorkflowService::class)->generate($job, $manager);
        $this->assertSame('completed_with_warnings', $draft->status->value);
        $this->assertStringContainsString('chính hãng', data_get($draft->output_meta, 'generated.description'));
    }

    public function test_unverified_numeric_identity_still_blocks(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->andReturn(['json' => ['description' => 'Đại lý có 18 chi nhánh.'], 'provider' => 'mock', 'model' => 'mock']);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        $this->expectExceptionMessage('DEALER_UNVERIFIED_NUMERIC_CLAIM');
        app(DealerAiWorkflowService::class)->generate($job, $manager);
    }

    public function test_duplicate_short_and_full_copy_is_rejected(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $copy = 'Điện Lạnh Minh Phát cung cấp dịch vụ điều hòa tại 1 Phố HVAC.';
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->andReturn(['json' => ['short_description' => $copy, 'description' => $copy], 'provider' => 'mock']);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['short_description', 'description']);
        $this->expectExceptionMessage('DEALER_AI_DUPLICATE_LENGTH');
        app(DealerAiWorkflowService::class)->generate($job, $manager);
    }

    public function test_apply_still_requires_review_and_field_subset_regenerate_keeps_allowlist(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        $workflow = app(DealerAiWorkflowService::class);
        $job = $workflow->create($dealer, $admin, ['seo_title']);
        $this->assertSame(['seo_title'], data_get($job->input_payload, 'requested_fields'));
        $this->expectExceptionMessage('DEALER_AI_APPROVAL_REQUIRED');
        $workflow->apply($job->fresh(), $admin, ['seo_title']);
    }

    public function test_filament_generate_uses_select_all_defaults_without_http(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(EditDealer::class, ['record' => $dealer->id])
            ->callAction('dealer_ai_generate', [
                'fields' => ['short_description', 'description', 'seo_title', 'seo_description'],
                'mode' => 'professional', 'tone' => 'professional', 'template' => 'default_v1',
                'length' => 'standard', 'routing_mode' => 'auto', 'review_notes' => 'Ghi chú',
            ])->assertHasNoActionErrors();
        $job = app(DealerAiWorkflowService::class)->latest($dealer);
        $this->assertSame('completed_with_warnings', $job->status->value);
        $this->assertSame('Ghi chú', data_get($job->output_meta, 'review_notes'));
        Http::assertNothingSent();
    }

    public function test_worker_job_still_runs_on_generate_dealer_draft_job(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        (new GenerateDealerDraftJob($job->id))->handle(app(DealerAiWorkflowService::class), app(AIManager::class));
        $this->assertSame('completed_with_warnings', $job->fresh()->status->value);
        $this->assertSame('internal_template', data_get($job->fresh()->output_meta, 'source_type'));
        Http::assertNothingSent();
    }

    public function test_auto_rewrite_removes_unsupported_claim_and_revalidates_selected_field(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact('dealer', 'chinh_hang', 'AUTO_REWRITE', 'BLOCK', 'Test explicit rewrite policy', $policy->factSnapshot()['version'], $admin);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(['json' => [
            'description' => 'Sản phẩm chính hãng. Điện Lạnh Minh Phát hỗ trợ tư vấn theo nhu cầu thực tế.',
        ], 'provider' => 'mock', 'model' => 'mock']);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);

        $draft = app(DealerAiWorkflowService::class)->generate($job, $manager)->fresh();

        $this->assertSame('completed_with_warnings', $draft->status->value);
        $this->assertStringNotContainsString('chính hãng', data_get($draft->output_meta, 'generated.description'));
        $this->assertStringContainsString('hỗ trợ tư vấn', data_get($draft->output_meta, 'generated.description'));
        $this->assertNotEmpty(data_get($draft->output_meta, 'fact_check.rewrites'));
        $this->assertSame([], data_get($draft->validation_errors, '0.fields', []));
    }

    public function test_apply_revalidates_against_current_policy_after_review(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact('dealer', 'chinh_hang', 'WARN', 'BLOCK', 'Allow review fixture', $policy->factSnapshot()['version'], $admin);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(['json' => [
            'description' => 'Sản phẩm chính hãng tại Điện Lạnh Minh Phát.',
        ], 'provider' => 'mock', 'model' => 'mock']);
        Bus::fake();
        $workflow = app(DealerAiWorkflowService::class);
        $job = $workflow->create($dealer, $admin, ['description']);
        $workflow->generate($job, $manager);
        $workflow->approve($job->fresh(), $admin);

        $policy->saveFact('dealer', 'chinh_hang', 'BLOCK', 'BLOCK', 'Evidence policy changed before apply', $policy->factSnapshot()['version'], $admin);

        try {
            $workflow->apply($job->fresh(), $admin, ['description']);
            $this->fail('Apply must revalidate against the current fact policy.');
        } catch (DealerFactCheckBlockedException $error) {
            $this->assertSame('policy_blocked', $error->errorCode());
            $this->assertContains('description', $error->affectedFields);
        }

        $this->assertNull($dealer->fresh()->description);
        $this->assertSame('reviewed', $job->fresh()->status->value);
    }

    public function test_dealer_policy_block_is_terminal_and_records_affected_field_without_unknown_exception(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(['json' => [
            'short_description' => 'Điện Lạnh Minh Phát tư vấn điều hòa tại 1 Phố HVAC.',
            'description' => 'Điện Lạnh Minh Phát hỗ trợ tư vấn điều hòa theo nhu cầu thực tế của công trình.',
            'seo_title' => 'Điện Lạnh Minh Phát tại Hà Nội',
            'seo_description' => 'Sản phẩm chính hãng tại 1 Phố HVAC.',
        ], 'provider' => 'mock', 'model' => 'mock']);
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, [
            'short_description', 'description', 'seo_title', 'seo_description',
        ]);

        (new GenerateDealerDraftJob($job->id))->handle(app(DealerAiWorkflowService::class), $manager);
        $blocked = $job->fresh();

        $this->assertSame('blocked', $blocked->status->value);
        $this->assertSame('policy_blocked', $blocked->failed_reason);
        $this->assertSame('policy_blocked', $blocked->last_error_code);
        $this->assertNull($blocked->output_draft);
        $this->assertNotEmpty($blocked->validation_errors);
        $affectedFields = collect($blocked->validation_errors)->pluck('fields')->flatten()->unique()->values()->all();
        $this->assertSame(['seo_description'], $affectedFields);
        $this->assertNotContains('unknown_exception', [$blocked->failed_reason, $blocked->last_error_code]);
        $this->assertSame('Bị chặn', app(\App\Services\AI\AiContentStatusPresenter::class)->present($blocked->status)['label']);
        $this->assertStringContainsString('claim chưa có bằng chứng', app(\App\Services\AI\AiContentStatusPresenter::class)->safeReason($blocked->failed_reason));
    }

    public function test_policy_block_does_not_call_provider_again_for_same_job_or_via_blog_delegation(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1, 'supports_json_mode' => true]);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(['json' => [
            'description' => 'Sản phẩm chính hãng.',
        ], 'provider' => 'mock', 'model' => 'mock']);
        $blogEngine = \Mockery::mock(HVACSeoContentEngine::class);
        $blogEngine->shouldNotReceive('generate');
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);

        (new GenerateDealerDraftJob($job->id))->handle(app(DealerAiWorkflowService::class), $manager);
        (new GenerateDealerDraftJob($job->id))->handle(app(DealerAiWorkflowService::class), $manager);
        (new GenerateBlogDraftJob($job->id))->handle($manager, $blogEngine);

        $blocked = $job->fresh();
        $this->assertSame('blocked', $blocked->status->value);
        $this->assertSame('policy_blocked', $blocked->last_error_code);
        $this->assertSame(1, \App\Models\AiTechnicalLog::where('ai_job_id', $job->id)->where('event', 'policy_blocked')->count());
    }
}
