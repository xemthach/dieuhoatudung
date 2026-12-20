<?php

namespace Tests\Feature;

use App\Filament\Pages\FactCheckPolicies;
use App\Jobs\GenerateBlogDraftJob;
use App\Models\AdministrativeUnit;
use App\Models\AiContentJob;
use App\Models\AiProvider;
use App\Models\Dealer;
use App\Models\Product;
use App\Models\User;
use App\Services\AI\AIContentGovernance;
use App\Services\AI\AiGuardPolicy;
use App\Services\AI\AIManager;
use App\Services\AI\AISeoContentGenerator;
use App\Services\AI\DealerAiWorkflowService;
use App\Services\AI\FactCheckBlockedException;
use App\Services\AI\HVACSeoContentEngine;
use App\Services\Settings\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FactCheckPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));

        return $actor;
    }

    public function test_worker_booted_before_registry_was_added_loads_definitions_and_saved_policy(): void
    {
        $this->save('BLOCK');
        config(['ai_fact_policies' => null]);
        $policy = new AiGuardPolicy(app(SettingService::class));
        $this->assertSame('WARN', $policy->fact('vat', 'blog')['mode']);
        $this->assertSame('BLOCK', $policy->fact('btu_per_m2', 'blog')['mode']);
        $this->assertTrue($policy->fact('verified_product_capacity', 'product')['mandatory']);
        $payload = ['content' => '<p>Áp dụng 600 BTU/m2.</p>'];
        $audit = app(AIContentGovernance::class)->validatePayload($payload, [
            'policy_module' => 'blog', 'fact_policy_snapshot' => $policy->factSnapshot(),
            'allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => [],
        ], ['content']);
        $this->assertNotEmpty($audit['blocked_claims']);
    }

    public function test_unknown_rule_still_fails_with_specific_rule_and_module(): void
    {
        $this->expectExceptionMessage('Unknown fact rule/module: missing_rule/blog');
        app(AiGuardPolicy::class)->fact('missing_rule', 'blog');
    }

    private function save(string $mode, string $scope = 'global'): void
    {
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact($scope, 'btu_per_m2', $mode, 'REVIEW_REQUIRED', 'Controlled policy test', $policy->factSnapshot()['version'], $this->actor());
    }

    public function test_formula_modes_change_real_validator_results_and_rewrite_only_unsupported_claim(): void
    {
        $governance = app(AIContentGovernance::class);
        foreach (['BLOCK', 'WARN', 'OFF', 'REVIEW_REQUIRED', 'AUTO_REWRITE'] as $mode) {
            $this->save($mode);
            $payload = ['content' => '<p>Công thức là 600 BTU/m2.</p><p>Cần khảo sát tải nhiệt thực tế.</p>'];
            $audit = $governance->validatePayload($payload, ['policy_module' => 'blog', 'allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => []], ['content']);
            if ($mode === 'BLOCK') {
                $this->assertNotEmpty($audit['blocked_claims']);
            } else {
                $this->assertSame([], $audit['blocked_claims']);
            }
            if ($mode === 'OFF') {
                $this->assertFalse(collect($audit['policy_decisions'])->contains('rule', 'btu_per_m2'));
            }
            if ($mode === 'AUTO_REWRITE') {
                $this->assertStringNotContainsString('600', $payload['content']);
                $this->assertStringContainsString('khảo sát', $payload['content']);
            }
            if ($mode === 'WARN' || $mode === 'REVIEW_REQUIRED') {
                $this->assertNotEmpty($audit['warnings']);
            }
        }
    }

    public function test_module_override_inheritance_snapshot_and_concurrent_admin_changes(): void
    {
        $policy = app(AiGuardPolicy::class);
        $this->save('BLOCK');
        $snapshot = $policy->factSnapshot();
        $this->save('WARN', 'blog');
        $this->assertSame('WARN', $policy->fact('btu_per_m2', 'blog')['mode']);
        $this->assertSame('BLOCK', $policy->fact('btu_per_m2', 'product')['mode']);
        $this->assertSame('BLOCK', $policy->fact('btu_per_m2', 'blog', $snapshot)['mode']);
        $this->save('INHERIT', 'blog');
        $this->assertSame('BLOCK', $policy->fact('btu_per_m2', 'blog')['mode']);
        $this->expectExceptionMessage('Policy changed by another operator');
        $policy->saveFact('global', 'btu_per_m2', 'OFF', 'WARN', 'Stale change', $snapshot['version'], $this->actor());
    }

    public function test_non_admin_cannot_change_policy_and_mandatory_invariants_have_no_off_switch(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $policy = app(AiGuardPolicy::class);
        $this->assertTrue($policy->fact('verified_product_capacity', 'product')['mandatory']);
        $this->expectException(HttpException::class);
        $policy->saveFact('global', 'btu_per_m2', 'OFF', 'WARN', 'Unauthorized', $policy->factSnapshot()['version'], $actor);
    }

    public function test_admin_save_reload_and_audit_use_existing_settings(): void
    {
        $actor = $this->actor();
        Livewire::actingAs($actor)->test(FactCheckPolicies::class)
            ->set('modes.btu_per_m2', 'WARN')->set('reason', 'Review educational article')
            ->call('saveRule', 'btu_per_m2')->assertHasNoErrors()->call('reloadPolicy')->assertSet('modes.btu_per_m2', 'WARN');
        $this->assertDatabaseHas('ai_technical_logs', ['module' => 'ai_fact_policy', 'event' => 'policy_changed']);
        $this->assertSame('WARN', app(AiGuardPolicy::class)->fact('btu_per_m2', 'blog')['mode']);
    }

    public function test_global_view_reports_global_default_without_blog_module_default(): void
    {
        $policy = app(AiGuardPolicy::class);
        $this->assertSame('WARN', $policy->fact('warranty', 'global')['mode']);
        $this->assertSame('BLOCK', $policy->fact('warranty', 'dealer')['mode']);
        $this->assertSame('MODULE_DEFAULT', $policy->fact('warranty', 'dealer')['source']);
    }

    public function test_batch_save_persists_multiple_modes_atomically_and_noop_keeps_version(): void
    {
        $actor = $this->actor();
        $policy = app(AiGuardPolicy::class);
        $before = $policy->factSnapshot()['version'];
        Livewire::actingAs($actor)->test(FactCheckPolicies::class)
            ->set('modes.btu_per_m2', 'REVIEW_REQUIRED')
            ->set('modes.price', 'OFF')
            ->set('reason', 'Cập nhật chính sách')
            ->call('saveChanges')->assertHasNoErrors();
        $after = $policy->factSnapshot();
        $this->assertNotSame($before, $after['version']);
        $this->assertSame('REVIEW_REQUIRED', $policy->fact('btu_per_m2', 'blog')['mode']);
        $this->assertSame('OFF', $policy->fact('price', 'product')['mode']);
        $this->assertDatabaseHas('site_settings', ['group' => 'ai_fact_check', 'key' => 'policies']);
        $policy->saveFact('global', 'price', 'OFF', 'REVIEW_REQUIRED', 'No change', $after['version'], $actor);
        $this->assertSame($after['version'], $policy->factSnapshot()['version']);
    }

    public function test_new_snapshot_reads_committed_setting_even_with_process_local_cache(): void
    {
        $settings = app(SettingService::class);
        $settings->set('ai_fact_check.policies', ['global' => ['btu_per_m2' => ['mode' => 'BLOCK', 'fallback' => 'REVIEW_REQUIRED']]]);
        $policy = app(AiGuardPolicy::class);
        $previous = $policy->factSnapshot();
        $settings->get('ai_fact_check.policies'); // prime this process's cache
        \App\Models\SiteSetting::where('group', 'ai_fact_check')->where('key', 'policies')->update([
            'value' => json_encode(['global' => ['btu_per_m2' => ['mode' => 'WARN', 'fallback' => 'REVIEW_REQUIRED']]]),
        ]);
        $next = $policy->factSnapshot();
        $this->assertSame('BLOCK', $policy->fact('btu_per_m2', 'blog', $previous)['mode']);
        $this->assertSame('WARN', $policy->fact('btu_per_m2', 'blog', $next)['mode']);
        $this->assertNotSame($previous['version'], $next['version']);
    }

    public function test_blog_job_warn_persists_draft_and_block_keeps_quarantined_draft(): void
    {
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1]);
        foreach (['WARN', 'REVIEW_REQUIRED', 'BLOCK'] as $mode) {
            $this->save($mode);
            $job = AiContentJob::create(['topic' => 'Bảng chọn công suất điều hòa theo diện tích phòng', 'status' => 'queued']);
            $manager = \Mockery::mock(AIManager::class);
            $manager->shouldReceive('generate')->once()->andReturn(['json' => [
                'title' => 'Bảng chọn điều hòa', 'excerpt' => 'Khảo sát công trình.', 'content' => '<p>Công thức là 600 BTU/m2.</p><p>Khảo sát tải nhiệt thực tế.</p>',
                'seo_title' => 'Chọn điều hòa', 'meta_description' => 'Tư vấn tải nhiệt.', 'faq' => [], 'tags' => [], 'internal_links' => [],
            ]]);
            try {
                (new GenerateBlogDraftJob($job->id))->handle($manager, app(HVACSeoContentEngine::class));
            } catch (FactCheckBlockedException $error) {
                $this->assertSame('BLOCK', $mode);
            }
            $job->refresh();
            $this->assertNotEmpty($job->output_draft);
            $this->assertSame($mode === 'BLOCK' ? 'blocked' : 'completed_with_warnings', $job->status->value);
            $this->assertNotEmpty(data_get($job->output_meta, 'ai_governance.fact_check.policy_version'));
            if ($mode === 'BLOCK') {
                $this->assertTrue($job->output_meta['quarantined']);
            }
        }
    }

    public function test_malformed_settings_are_visible_and_do_not_disable_integrity(): void
    {
        foreach ([null, false, 0, 'false'] as $value) {
            app(SettingService::class)->set('ai_fact_check.policies', $value);
            $this->assertSame('WARN', app(AiGuardPolicy::class)->fact('btu_per_m2', 'blog')['mode']);
        }
        app(SettingService::class)->set('ai_fact_check.policies', ['global' => ['verified_product_capacity' => ['mode' => 'OFF']]]);
        $product = Product::factory()->create(['technical_capacity_btu' => 24000, 'technical_capacity_status' => 'verified_candidate']);
        $governance = app(AIContentGovernance::class);
        $audit = $governance->validateText('Công suất kỹ thuật 30.000 BTU.', $governance->buildProductContext($product));
        $this->assertNotEmpty($audit['blocked_claims']);
        $this->assertSame('SYSTEM', app(AiGuardPolicy::class)->fact('verified_product_capacity', 'product')['source']);
    }

    public function test_dealer_and_seo_consume_module_override_and_keep_unrelated_guards(): void
    {
        $actor = $this->actor();
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact('global', 'chinh_hang', 'BLOCK', 'REVIEW_REQUIRED', 'Review source', $policy->factSnapshot()['version'], $actor);
        $policy->saveFact('dealer', 'chinh_hang', 'WARN', 'REVIEW_REQUIRED', 'Allow editorial review', $policy->factSnapshot()['version'], $actor);
        $governance = app(AIContentGovernance::class);
        foreach (['dealer', 'seo'] as $module) {
            $payload = ['description' => 'Đây là sản phẩm chính hãng.'];
            $audit = $governance->validatePayload($payload, ['policy_module' => $module, 'allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => []], ['description']);
            $this->assertSame($module === 'seo', $audit['blocked_claims'] !== []);
        }
        $this->assertSame('BLOCK', $policy->evaluate('AUTHORIZATION_REQUIRED')['effect']);
    }

    public function test_provider_rule_list_is_review_metadata_not_proof_that_all_rules_fired(): void
    {
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->once()->andReturn(['json' => [
            'title' => 'Bảng chọn công suất theo diện tích', 'excerpt' => 'Khảo sát công trình.', 'content' => '<p>Cần khảo sát chiều cao trần và nhu cầu sử dụng trước khi chọn máy.</p>',
            'seo_title' => 'Tư vấn điều hòa', 'meta_description' => 'Khảo sát công trình.', 'blocked_claims' => ['btu_per_m2', 'price', 'warranty', 'chinh_hang'],
        ]]);
        $job = AiContentJob::create(['topic' => 'Bảng chọn công suất điều hòa theo diện tích phòng', 'status' => 'queued']);
        $result = app(HVACSeoContentEngine::class)->generate($manager, $job, 'provider-report');
        $this->assertSame([], $result['blocked_claims']);
        $this->assertSame(['btu_per_m2', 'price', 'warranty', 'chinh_hang'], $result['fact_check']['provider_declared_claims']);
        $this->assertSame([], $result['fact_check']['policy_decisions']);
    }

    public function test_actual_dealer_and_seo_services_obey_saved_claim_policy(): void
    {
        $actor = $this->actor();
        $policy = app(AiGuardPolicy::class);
        $policy->saveFact('global', 'chinh_hang', 'WARN', 'REVIEW_REQUIRED', 'Editorial review', $policy->factSnapshot()['version'], $actor);
        AiProvider::create(['provider' => 'custom', 'name' => 'Fixture', 'model' => 'mock', 'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1]);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldReceive('generate')->andReturn(['json' => ['description' => 'Sản phẩm chính hãng.', 'brand_introduction' => 'Sản phẩm chính hãng.'], 'provider' => 'mock', 'model' => 'mock']);
        $this->app->instance(AIManager::class, $manager);
        $result = app(AISeoContentGenerator::class)->generate('brand', ['name' => 'Fixture'], ['brand_introduction']);
        $this->assertStringContainsString('chính hãng', $result['brand_introduction']);
        $province = AdministrativeUnit::create(['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'province', 'code' => 'p', 'name' => 'Tỉnh', 'full_name' => 'Tỉnh', 'slug' => 'tinh']);
        $ward = AdministrativeUnit::create(['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'ward', 'code' => 'w', 'name' => 'Xã', 'full_name' => 'Xã', 'slug' => 'xa', 'parent_id' => $province->id]);
        $dealer = Dealer::create(['name' => 'Đại lý', 'address_line' => 'Đường mẫu', 'province_id' => $province->id, 'ward_id' => $ward->id]);
        Bus::fake();
        $workflow = app(DealerAiWorkflowService::class);
        $job = $workflow->create($dealer, $actor, ['description']);
        $draft = $workflow->generate($job, $manager);
        $this->assertSame('completed_with_warnings', $draft->status->value);
        $this->assertSame('dealer',data_get($draft->output_meta,'fact_check.policy_decisions.0.module'));
        $policy->saveFact('seo','chinh_hang','BLOCK','REVIEW_REQUIRED','Require source',$policy->factSnapshot()['version'],$actor);
        $this->expectExceptionMessage('SEO_FACT_CHECK_BLOCKED');
        app(AISeoContentGenerator::class)->generate('brand',['name' => 'Fixture'],['brand_introduction']);
    }
}
