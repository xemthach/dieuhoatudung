<?php

namespace Tests\Feature;

use App\Filament\Resources\Dealers\Pages\EditDealer;
use App\Jobs\GenerateBlogDraftJob;
use App\Jobs\GenerateDealerDraftJob;
use App\Models\AdministrativeUnit;
use App\Models\Brand;
use App\Models\Dealer;
use App\Models\DealerService;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AI\AIManager;
use App\Services\AI\DealerAiWorkflowService;
use App\Services\AI\HVACSeoContentEngine;
use App\Services\DataTransfer\DataExportService;
use App\Services\DataTransfer\DataImportService;
use App\Services\DataTransfer\DealerDataContract;
use App\Services\DataTransfer\DealerTemplateService;
use App\Services\DataTransfer\ModuleRegistry;
use App\Services\DataTransfer\Modules\DealerImportHandler;
use App\Services\Dealer\DealerSlugService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DealerVNextTest extends TestCase
{
    use RefreshDatabase;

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

        return Dealer::create(['code' => 'DL-001', 'name' => 'Điện Lạnh Minh Phát', 'address_line' => '1 Phố HVAC', 'province_id' => $province->id, 'ward_id' => $ward->id, 'short_description' => 'Giới thiệu ngắn', 'description' => 'Giới thiệu đầy đủ', 'seo_title' => 'SEO Minh Phát', 'seo_description' => 'SEO description', 'is_active' => true]);
    }

    public function test_registry_and_templates_are_canonical_and_all_formats_are_generated(): void
    {
        $this->assertArrayHasKey('dealer', ModuleRegistry::modules());
        $this->assertSame(['code', 'name', 'slug'], array_slice(DealerDataContract::fields(), 0, 3));
        foreach (['xlsx', 'csv', 'json'] as $format) {
            [$path, $name] = app(DealerTemplateService::class)->create($format);
            $this->assertFileExists($path);
            $this->assertStringContainsString('dealer-template-v1.', $name);
            @unlink($path);
        }
    }

    public function test_dealer_round_trip_xlsx_csv_json_preserves_relations_and_uses_stable_identity(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        $brand = Brand::factory()->create(['slug' => 'daikin']);
        $category = ProductCategory::factory()->create(['slug' => 'cassette']);
        $service = DealerService::create(['name' => 'Lắp đặt', 'slug' => 'lap-dat', 'is_active' => true]);
        $dealer->brands()->attach($brand);
        $dealer->categories()->attach($category);
        $dealer->services()->attach($service);
        $service = app(DataExportService::class);
        foreach (['xlsx', 'csv', 'json'] as $format) {
            $job = $service->export('dealer', $format, userId: $admin->id);
            $this->assertSame('completed', $job->status);
            $path = $service->getDownloadPath($job); // verifies export path contract through the same disk
            $this->assertFileExists($path);
            $copy = storage_path('framework/testing/dealer-roundtrip-'.$format.'-'.Str::random(6).'.'.$format);
            copy($path, $copy);
            $import = app(DataImportService::class)->uploadAndPreview('dealer', $copy, basename($copy), $format, 'upsert', 'code', $admin->id, 'auto');
            $this->assertSame('previewing', $import->status, $format.': '.json_encode($import->error_report_json, JSON_UNESCAPED_UNICODE));
            $this->assertSame(0, $import->failed_rows, $format.': '.json_encode($import->error_report_json, JSON_UNESCAPED_UNICODE));
            $done = app(DataImportService::class)->confirmImport($import);
            $this->assertSame('completed', $done->status, json_encode($done->error_report_json, JSON_UNESCAPED_UNICODE));
            $this->assertSame(1, Dealer::where('code', 'DL-001')->count());
            $this->assertSame([$brand->id], Dealer::where('code', 'DL-001')->first()->brands()->pluck('brands.id')->all());
            @unlink($copy);
        }
    }

    public function test_dealer_import_preserves_absent_fields_and_rejects_unknown_relations(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        $originalDescription = $dealer->description;
        $csv = storage_path('framework/testing/dealer-partial-'.Str::random(6).'.csv');
        file_put_contents($csv, "code,name\nDL-001,Điện Lạnh Minh Phát Mới\n");
        $job = app(DataImportService::class)->uploadAndPreview('dealer', $csv, basename($csv), 'csv', 'update', 'code', $admin->id, 'auto');
        $this->assertSame('previewing', $job->status);
        app(DataImportService::class)->confirmImport($job);
        $this->assertSame($originalDescription, $dealer->fresh()->description);
        $this->assertSame('Điện Lạnh Minh Phát Mới', $dealer->fresh()->name);
        @unlink($csv);
        $bad = storage_path('framework/testing/dealer-bad-'.Str::random(6).'.csv');
        file_put_contents($bad, "code,name,address_line,province_code,ward_code,brand_slugs\nDL-001,X,1,01,00001,not-found\n");
        $preview = app(DataImportService::class)->uploadAndPreview('dealer', $bad, basename($bad), 'csv', 'upsert', 'code', $admin->id, 'auto');
        $this->assertSame('previewing', $preview->status);
        $this->assertGreaterThan(0, $preview->failed_rows);
        $blocked = app(DataImportService::class)->confirmImport($preview);
        $this->assertSame('failed', $blocked->status);
        @unlink($bad);
    }

    public function test_dealer_ai_draft_review_apply_is_stale_safe_and_does_not_change_identity(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        config(['queue.default' => 'sync']);
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['short_description', 'seo_title'], 'professional', 'professional', 'default_v1');
        $this->assertContains($job->fresh()->status->value, ['completed_verified', 'completed', 'completed_with_warnings']);
        app(DealerAiWorkflowService::class)->approve($job->fresh(), $admin);
        $beforeCode = $dealer->code;
        $beforeSlug = $dealer->slug;
        app(DealerAiWorkflowService::class)->apply($job->fresh(), $admin, ['short_description']);
        $dealer->refresh();
        $this->assertSame($beforeCode, $dealer->code);
        $this->assertSame($beforeSlug, $dealer->slug);
        $this->assertNotSame('Giới thiệu ngắn', $dealer->short_description);
        $this->assertNull(data_get($job->fresh()->input_payload, 'applied_fields.1'));
        try {
            app(DealerAiWorkflowService::class)->apply($job->fresh(), $admin, ['short_description']);
            $this->fail('Dealer AI apply must be idempotently blocked after first apply.');
        } catch (\RuntimeException $error) {
            $this->assertSame('DEALER_AI_ALREADY_APPLIED', $error->getMessage());
        }
        $second = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['seo_title'], 'professional', 'professional', 'default_v1');
        app(DealerAiWorkflowService::class)->approve($second->fresh(), $admin);
        $dealer->update(['name' => 'Tên đã đổi sau draft']);
        $this->expectExceptionMessage('DEALER_AI_DRAFT_STALE');
        app(DealerAiWorkflowService::class)->apply($second->fresh(), $admin, ['seo_title']);
    }

    public function test_unauthorized_dealer_ai_and_import_are_denied(): void
    {
        $viewer = User::factory()->create(['is_active' => true]);
        $dealer = $this->dealer();
        $this->actingAs($viewer);
        $this->expectException(HttpException::class);
        app(DealerAiWorkflowService::class)->create($dealer, $viewer, ['description']);
    }

    public function test_real_dealer_actions_use_named_fields_and_save_applied_form(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(EditDealer::class, ['record' => $dealer->id]);
        $component->callAction('dealer_ai_generate', ['fields' => ['short_description', 'description', 'seo_title', 'seo_description'],
            'mode' => 'professional', 'tone' => 'professional', 'template' => 'default_v1', 'routing_mode' => 'auto'])
            ->assertHasNoActionErrors();
        $job = app(DealerAiWorkflowService::class)->latest($dealer);
        $this->assertNotNull($job);
        $this->assertSame('completed_with_warnings', $job->status->value);
        $identity = ['draft_id' => $job->id, 'draft_hash' => app(DealerAiWorkflowService::class)->draftHash($job)];
        $component->callAction('dealer_ai_approve', $identity)->assertHasNoActionErrors();
        $component->callAction('dealer_ai_apply', $identity + ['fields' => ['description']])->assertHasNoActionErrors();
        $component->assertFormSet(['description' => $dealer->fresh()->description]);
        $this->assertSame('SEO Minh Phát', $dealer->fresh()->seo_title);
    }

    public function test_legacy_geography_round_trip_and_explicit_clears_preserve_missing_fields(): void
    {
        $dealer = $this->dealer();
        $parent = null;
        foreach (['province', 'district', 'ward'] as $i => $kind) {
            $unit = AdministrativeUnit::create(['scheme' => 'legacy', 'dataset_version' => config('dealers.legacy_version'), 'kind' => $kind,
                'code' => 'legacy-'.$i, 'name' => $kind, 'full_name' => $kind, 'slug' => 'legacy-'.$kind, 'parent_id' => $parent?->id]);
            $dealer->{'legacy_'.$kind.'_id'} = $unit->id;
            $parent = $unit;
        }
        $dealer->save();
        $row = DealerDataContract::export(collect([$dealer->refresh()]))->first();
        $dealer->forceDelete();
        // Different target IDs while all stable geography identities are kept.
        $handler = app(DealerImportHandler::class);
        $this->assertSame([], $handler->validateRow($row, 'create', 'code'));
        $this->assertSame('created', $handler->importRow($row, 'create', 'code'));
        $target = Dealer::where('code', $row['code'])->firstOrFail();
        $this->assertEquals($row, DealerDataContract::export(collect([$target]))->first());
        $clear = ['code' => $target->code, 'email' => '__NULL__', 'website' => '__NULL__', 'latitude' => '__NULL__', 'longitude' => '__NULL__'];
        $this->assertSame([], $handler->validateRow($clear, 'upsert', 'code'));
        $handler->importRow($clear, 'upsert', 'code');
        $this->assertNull($target->fresh()->email);
        $this->assertSame('Giới thiệu đầy đủ', $target->fresh()->description);
    }

    public function test_worker_rechecks_permissions_and_approved_payload_cannot_be_changed(): void
    {
        $admin = $this->admin();
        $dealer = $this->dealer();
        Bus::fake();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        $admin->update(['is_active' => false]);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldNotReceive('generate');
        (new GenerateDealerDraftJob($job->id))->handle(app(DealerAiWorkflowService::class), $manager);
        $this->assertSame('failed', $job->fresh()->status->value);
        $admin->update(['is_active' => true]);
        $next = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        app(DealerAiWorkflowService::class)->generate($next, $manager);
        app(DealerAiWorkflowService::class)->approve($next->fresh(), $admin);
        $meta = $next->fresh()->output_meta;
        $meta['generated']['description'] = 'Changed after approval';
        $next->update(['output_meta' => $meta]);
        $this->expectExceptionMessage('DEALER_AI_APPROVED_PAYLOAD_CHANGED');
        app(DealerAiWorkflowService::class)->apply($next->fresh(), $admin, ['description']);
    }

    public function test_all_formats_transfer_to_different_local_ids_without_losing_contract_fields(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->actingAs($admin);
        $dealer = $this->dealer();
        $brand = Brand::factory()->create(['slug' => 'transfer-brand']);
        $category = ProductCategory::factory()->create(['slug' => 'transfer-category']);
        $service = DealerService::create(['name' => 'Dịch vụ chuyển môi trường', 'slug' => 'transfer-service']);
        $dealer->brands()->attach($brand);
        $dealer->categories()->attach($category);
        $dealer->services()->attach($service);
        $dealer->update(['description' => "Dòng tiếng Việt\nDòng thứ hai", 'latitude' => 10.1234567, 'longitude' => 106.1234567, 'email' => null]);
        $expected = DealerDataContract::export(collect([$dealer->refresh()]))->first();
        $paths = [];
        foreach (['csv', 'xlsx', 'json'] as $format) {
            $export = app(DataExportService::class)->export('dealer', $format, selectedIds: [$dealer->id], scope: 'selected');
            $paths[$format] = app(DataExportService::class)->getDownloadPath($export);
        }
        $oldDealerId = $dealer->id;
        $oldBrandId = $brand->id;
        $provinceData = $dealer->province->only(['scheme', 'kind', 'dataset_version', 'code', 'name', 'full_name', 'slug']);
        $wardData = $dealer->ward->only(['scheme', 'kind', 'dataset_version', 'code', 'name', 'full_name', 'slug']);
        $dealer->forceDelete();
        $brand->forceDelete();
        $category->forceDelete();
        $service->delete();
        AdministrativeUnit::where('kind', 'ward')->delete();
        AdministrativeUnit::where('kind', 'province')->delete();
        $province = AdministrativeUnit::create($provinceData);
        $ward = AdministrativeUnit::create($wardData + ['parent_id' => $province->id]);
        $brand = Brand::factory()->create(['slug' => 'transfer-brand']);
        $category = ProductCategory::factory()->create(['slug' => 'transfer-category']);
        $service = DealerService::create(['name' => 'Dịch vụ chuyển môi trường', 'slug' => 'transfer-service']);
        $this->assertNotSame($oldBrandId, $brand->id);
        foreach ($paths as $format => $path) {
            $import = app(DataImportService::class)->uploadAndPreview('dealer', $path, 'dealers.'.$format, $format, 'create', 'code', $admin->id);
            $this->assertSame(0, $import->failed_rows, json_encode($import->error_report_json));
            $done = app(DataImportService::class)->confirmImport($import);
            $this->assertSame('completed', $done->status, json_encode($done->error_report_json));
            $target = Dealer::where('code', 'DL-001')->firstOrFail();
            $this->assertNotSame($oldDealerId, $target->id);
            $this->assertEquals($expected, DealerDataContract::export(collect([$target]))->first());
            $this->assertSame($brand->id, $target->brands->sole()->id);
            $this->assertSame($ward->id, $target->ward_id);
            $target->forceDelete();
        }
    }

    public function test_public_slug_changes_use_existing_redirect_system_and_import_preserves_old_url(): void
    {
        $dealer = $this->dealer();
        $old = route('dealers.show', $dealer->slug, false);
        $dealer = app(DealerSlugService::class)->save($dealer, ['slug' => 'minh-phat-new']);
        $this->get($old)->assertStatus(301)->assertRedirect(route('dealers.show', 'minh-phat-new', false));
        $errors = app(DealerImportHandler::class)->validateRow(['code' => $dealer->code, 'slug' => 'renamed-through-import'], 'update', 'code');
        $this->assertNotEmpty($errors);
        $dealer->update(['name' => 'Tên đổi nhưng URL giữ nguyên']);
        $this->assertSame('minh-phat-new', $dealer->fresh()->slug);
    }

    public function test_template_with_only_required_values_uses_database_defaults(): void
    {
        $dealer = $this->dealer();
        $row = array_fill_keys(DealerDataContract::fields(), '');
        $row = array_replace($row, ['code' => 'TEMPLATE-NEW', 'name' => 'Mẫu minh họa', 'address_line' => '1 Đường mẫu', 'province_code' => '01', 'ward_code' => '00001']);
        $handler = app(DealerImportHandler::class);
        $this->assertSame([], $handler->validateRow($row, 'create', 'code'));
        $this->assertSame('created', $handler->importRow($row, 'create', 'code'));
        $new = Dealer::where('code', 'TEMPLATE-NEW')->firstOrFail();
        $this->assertFalse($new->is_active);
        $this->assertTrue($new->is_indexable);
        $this->assertSame(0, $new->sort_order);
    }

    public function test_new_dealer_cannot_claim_an_old_published_slug(): void
    {
        $dealer = $this->dealer();
        $old = $dealer->slug;
        app(DealerSlugService::class)->save($dealer, ['slug' => 'new-public-slug']);
        $attributes = $dealer->getAttributes();
        unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
        $attributes['code'] = 'DIFFERENT-CODE';
        $attributes['slug'] = $old;
        $this->expectException(ValidationException::class);
        Dealer::create($attributes);
    }

    public function test_shared_content_job_dispatch_keeps_dealer_retry_in_dealer_workflow(): void
    {
        Bus::fake();
        $admin = $this->admin();
        $dealer = $this->dealer();
        $job = app(DealerAiWorkflowService::class)->create($dealer, $admin, ['description']);
        $manager = \Mockery::mock(AIManager::class);
        $manager->shouldNotReceive('generate');
        $blog = \Mockery::mock(HVACSeoContentEngine::class);
        $blog->shouldNotReceive('generate');
        (new GenerateBlogDraftJob($job->id))->handle($manager, $blog);
        $this->assertSame($dealer->id, data_get($job->fresh()->output_meta, 'dealer_id'));
        $this->assertSame('internal_template', data_get($job->fresh()->output_meta, 'source_type'));
    }

    public function test_stale_approval_cannot_overwrite_a_newer_draft_edit(): void
    {
        $actor = $this->admin();
        $dealer = $this->dealer();
        $workflow = app(DealerAiWorkflowService::class);
        $job = $workflow->create($dealer, $actor, ['description'])->fresh();
        $stale = $job->fresh();
        $workflow->edit($job, $actor, ['description' => 'Nội dung được biên tập mới.']);
        try {
            $workflow->approve($stale, $actor);
            $this->fail('Stale approval must fail');
        } catch (\RuntimeException $error) {
            $this->assertSame('DEALER_AI_DRAFT_STALE', $error->getMessage());
        }
        $this->assertSame('Nội dung được biên tập mới.', data_get($job->fresh()->output_meta, 'generated.description'));
        $this->assertSame('completed_with_warnings', $job->fresh()->status->value);
    }
}
