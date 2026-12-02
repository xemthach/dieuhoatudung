<?php

namespace Tests\Feature;

use App\Models\CatalogModel;
use App\Models\CatalogModelField;
use App\Models\User;
use App\Services\Catalog\CatalogSourceIdentityRepair;
use App\Services\Catalog\CatalogStructuredExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogSourceIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_structured_ingestion_pins_file_hash_and_reuses_equivalent_models(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('identity.json', json_encode([[
            'model' => 'TEST-18', 'sku' => 'TEST-18', 'capacity_kw' => '5.20',
        ]]));
        $path = Storage::disk('local')->path('identity.json');
        $meta = ['path' => $path, 'section_type' => 'technical_appendix'];
        $extractor = app(CatalogStructuredExtractor::class);
        $first = $extractor->extractFile($meta, true);
        $this->assertSame(hash_file('sha256', $path), $first['source']->source_sha256);
        $before = CatalogModelField::count();
        $expected = $extractor->candidateModel($first['source']->id, $extractor->inspectFile($meta)['models'][0]);
        $identity = app(\App\Services\Catalog\CatalogModelIdentity::class);
        $this->assertSame($identity->fingerprint(CatalogModel::firstOrFail()), $identity->fingerprint($expected));
        $second = $extractor->extractFile($meta, true);
        $this->assertSame($first['source']->id, $second['source']->id);
        $this->assertSame(1, CatalogModel::count());
        $this->assertSame($before, CatalogModelField::count());
    }

    public function test_changed_source_file_cannot_rewrite_its_pinned_identity_or_append_models(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('identity.json', '[{"model":"TEST-18","capacity_kw":"5.20"}]');
        $meta = ['path' => $disk->path('identity.json')];
        $extractor = app(CatalogStructuredExtractor::class);
        $source = $extractor->extractFile($meta, true)['source'];
        $hash = $source->source_sha256;
        $disk->put('identity.json', '[{"model":"TEST-24","capacity_kw":"7.00"}]');
        try {
            $extractor->extractFile($meta, true);
            $this->fail('Changed source bytes must be rejected.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('SOURCE_CONTENT_CHANGED', $error->getMessage());
        }
        $this->assertSame($hash, $source->fresh()->source_sha256);
        $this->assertSame(1, CatalogModel::count());
    }

    public function test_legacy_repair_matches_original_values_without_promoting_provenance(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('identity.json', '[{"model":"TEST-18","capacity_kw":"5.20"}]');
        $extractor = app(CatalogStructuredExtractor::class);
        $source = $extractor->extractFile(['path' => Storage::disk('local')->path('identity.json')], true)['source'];
        $source->update(['source_sha256' => null]);
        $model = CatalogModel::firstOrFail();
        $model->update(['verification_status' => 'unverified']);
        $model->fields()->update(['verification_status' => 'unverified', 'extraction_method' => null, 'source_row_label' => null]);
        $before = $model->fresh()->getRawOriginal();
        $fields = $model->fields()->get()->map->getRawOriginal()->all();
        $repair = app(CatalogSourceIdentityRepair::class);
        $plan = $repair->inspect([$source->id]);
        $result = $repair->apply($plan, $repair->digest($plan), User::factory()->create()->id);
        $this->assertSame(0, $result['products_updated']);
        $this->assertSame(0, $result['models_deleted']);
        $this->assertSame(hash_file('sha256', $source->uploaded_file), $source->fresh()->source_sha256);
        $this->assertSame($before, $model->fresh()->getRawOriginal());
        $this->assertSame($fields, $model->fields()->get()->map->getRawOriginal()->all());
        $this->assertDatabaseHas('import_governance_audits', ['policy_key' => 'catalog_source.identity_verified']);
    }

    public function test_repair_blocks_changed_evidence_after_preview(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('identity.json', '[{"model":"TEST-18","capacity_kw":"5.20"}]');
        $source = app(CatalogStructuredExtractor::class)->extractFile(['path' => Storage::disk('local')->path('identity.json')], true)['source'];
        $source->update(['source_sha256' => null]);
        $repair = app(CatalogSourceIdentityRepair::class);
        $plan = $repair->inspect([$source->id]);
        CatalogModelField::query()->update(['field_value' => 'DIFFERENT']);
        try {
            $repair->apply($plan, $repair->digest($plan), User::factory()->create()->id);
            $this->fail('Changed evidence must block repair.');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('MISMATCH', $error->getMessage());
        }
        $this->assertNull($source->fresh()->source_sha256);
        $this->assertDatabaseCount('import_governance_audits', 0);
    }

    public function test_logical_identity_preserves_json_object_list_and_scalar_types(): void
    {
        $identity = app(\App\Services\Catalog\CatalogModelIdentity::class);
        $fingerprints = [];
        foreach (['{"value":{}}', '{"value":[]}', '{"value":false}', '{"value":0}', '{"value":"0"}', '{"value":null}'] as $json) {
            $model = new CatalogModel;
            $model->setRawAttributes(['catalog_source_id' => 1, 'technical_data_json' => $json]);
            $model->setRelation('fields', new \Illuminate\Database\Eloquent\Collection);
            $fingerprints[] = $identity->fingerprint($model);
        }
        $this->assertCount(6, array_unique($fingerprints));
    }
}
