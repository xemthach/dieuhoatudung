<?php

namespace Tests\Feature;

use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierPage;
use App\Models\CatalogDossierSource;
use App\Models\CatalogDossierStatement;
use App\Models\Product;
use App\Services\Catalogue\CatalogueProductExchange;
use App\Services\Catalogue\CatalogueDossierPublicService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogueProductExchangeTest extends TestCase
{
    use RefreshDatabase;

    private CatalogueProductExchange $exchange;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exchange = app(CatalogueProductExchange::class);
        $this->fixture();
    }

    public function test_json_csv_and_xlsx_exports_are_importable_and_preserve_evidence(): void
    {
        foreach (['json', 'csv', 'xlsx'] as $format) {
            $expected = $this->exchange->snapshot();
            $path = $this->exchange->export($format);
            CatalogDossierPage::query()->delete();
            CatalogDossierStatement::query()->delete();
            CatalogDossierModel::query()->delete();
            CatalogDossierSource::query()->delete();
            $preview = $this->exchange->preview($path, $format);
            $this->assertTrue($preview['valid'], $format . ': ' . implode('; ', $preview['errors']));
            $this->assertSame(['sources' => 1, 'models' => 1, 'statements' => 1, 'pages' => 1], $preview['counts']);
            $batch = $this->exchange->commit($path, $format, $preview['database_digest'], $preview['checksum']);

            $this->assertSame('completed', $batch->status);
            $this->assertSame(1, CatalogDossierSource::count());
            $this->assertSame('MODEL-TEST-00', CatalogDossierModel::firstOrFail()->model_raw);
            $statement = CatalogDossierStatement::firstOrFail();
            $this->assertSame('5.20', $statement->raw_value);
            $this->assertSame('needs_review', $statement->review_state);
            $this->assertSame(1, CatalogDossierPage::firstOrFail()->pdf_page);
            $this->assertSame($expected, $this->exchange->snapshot(), $format . ' must preserve all values, coordinates and relationships.');
        }
    }

    public function test_conflicting_existing_content_is_reported_without_overwrite(): void
    {
        $path = $this->exchange->export('json');
        CatalogDossierStatement::query()->update(['raw_value' => '999']);

        $preview = $this->exchange->preview($path, 'json');

        $this->assertFalse($preview['valid']);
        $this->assertSame('999', CatalogDossierStatement::firstOrFail()->raw_value);
        $this->assertSame(1, CatalogDossierStatement::count());
    }

    public function test_invalid_manifest_and_formula_workbook_are_rejected(): void
    {
        $invalidJson = tempnam(sys_get_temp_dir(), 'catalogue-invalid-');
        file_put_contents($invalidJson, json_encode(['schema_version' => 99, 'sources' => [], 'models' => [], 'statements' => [], 'pages' => []]));
        $this->assertFalse($this->exchange->preview($invalidJson, 'json')['valid']);

        $bookPath = tempnam(sys_get_temp_dir(), 'catalogue-formula-') . '.xlsx';
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        foreach (['Sources', 'Models', 'Statements', 'Pages'] as $sheetName) {
            $sheet = $sheetName === 'Sources' ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($sheetName);
            $sheet->setCellValue('A1', 'payload_json');
        }
        $manifest = $book->createSheet();
        $manifest->setTitle('Manifest');
        $manifest->fromArray([['schema_version', 1], ['contract', 'catalogue-product-dossier']]);
        $book->getSheetByName('Sources')->setCellValue('A2', '=1+1');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($bookPath);
        try {
            $this->exchange->preview($bookPath, 'xlsx');
            $this->fail('Formula workbook should be rejected.');
        } catch (\Throwable $exception) {
            $this->assertInstanceOf(\RuntimeException::class, $exception, $exception->__toString());
        }
    }

    public function test_only_explicitly_approved_catalogue_facts_are_public_searchable_and_comparable(): void
    {
        $product = Product::factory()->create(['model_code' => 'SITE-MODEL-1']);
        $model = CatalogDossierModel::firstOrFail();
        $model->update(['product_id' => $product->id]);
        $statement = CatalogDossierStatement::firstOrFail();

        $public = app(CatalogueDossierPublicService::class);
        $this->assertSame([], $public->rows($product));

        $model->update(['review_state' => 'approved']);
        $statement->update(['review_state' => 'approved']);

        $rows = $public->rows($product);
        $this->assertCount(1, $rows);
        $this->assertSame('MODEL-TEST-00', $rows[0]['model']);
        $this->assertStringContainsString('5.20', $rows[0]['value']);

        $search = app(\App\Services\Search\ProductSearchService::class)->suggest('MODELTEST00');
        $this->assertContains($product->id, collect($search)->pluck('id')->all());

        $comparison = app(\App\Services\Product\ProductComparisonService::class)->buildGroupedSpecs(collect([$product]));
        $this->assertArrayHasKey('Thông tin catalogue đã duyệt', $comparison);
    }

    private function fixture(): void
    {
        $source = CatalogDossierSource::query()->create([
            'sha256' => hash('sha256', 'catalogue source'), 'source_code' => 'TST', 'brand' => 'Test Brand',
            'catalog_title' => 'Test Catalogue', 'filename' => 'test.pdf', 'page_count' => 1,
            'review_state' => 'needs_review',
        ]);
        $model = CatalogDossierModel::query()->create([
            'catalog_dossier_source_id' => $source->id, 'model_key' => hash('sha256', 'test-model-key'),
            'model_raw' => 'MODEL-TEST-00', 'lookup_key' => 'modeltest00', 'role' => 'indoor_unit',
            'aliases_json' => ['MODEL TEST 00'], 'review_state' => 'needs_review',
        ]);
        CatalogDossierStatement::query()->create([
            'catalog_dossier_model_id' => $model->id, 'fingerprint' => hash('sha256', 'test-statement'),
            'kind' => 'spec', 'field_key' => 'cooling_capacity', 'label' => 'Cooling capacity',
            'raw_value' => '5.20', 'numeric_value' => '5.20000000', 'unit' => 'kW', 'condition_text' => 'Cooling',
            'pdf_page' => 1, 'extraction_method' => 'manual_review', 'review_state' => 'needs_review',
        ]);
        CatalogDossierPage::query()->create([
            'catalog_dossier_source_id' => $source->id, 'pdf_page' => 1,
            'page_identity' => hash('sha256', $source->sha256 . ':1'), 'native_chars' => 200,
            'regions_json' => ['MODEL-TEST-00' => [10.5, 12, 30, 40]],
            'page_kind' => 'technical_candidate', 'review_state' => 'needs_review',
        ]);
    }

    public function test_admin_page_renders_and_restricted_user_cannot_enter_or_import(): void
    {
        $admin = \App\Models\User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin)->get('/admin/catalogue-dossier')->assertOk()->assertSee('Hồ sơ catalogue');

        $reader = \App\Models\User::factory()->create();
        $reader->givePermissionTo('catalogue_dossier.view');
        $this->actingAs($reader);
        \Livewire\Livewire::test(\App\Filament\Pages\CatalogueDossierPage::class)
            ->call('commitImport')->assertForbidden();
    }

    public function test_empty_workbook_is_importable_and_concurrent_exports_have_unique_paths(): void
    {
        CatalogDossierPage::query()->delete();
        CatalogDossierStatement::query()->delete();
        CatalogDossierModel::query()->delete();
        CatalogDossierSource::query()->delete();
        $first = $this->exchange->export('xlsx');
        $second = $this->exchange->export('xlsx');
        $this->assertNotSame($first, $second);
        $this->assertTrue($this->exchange->preview($first, 'xlsx')['valid']);
    }

    public function test_file_changed_after_preview_is_rejected_without_writes(): void
    {
        $path = $this->exchange->export('json');
        $preview = $this->exchange->preview($path, 'json');
        file_put_contents($path, file_get_contents($path) . "\n");
        try {
            $this->exchange->commit($path, 'json', $preview['database_digest'], $preview['checksum']);
            $this->fail('Changed file must require a new preview.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Tệp đã thay đổi', $error->getMessage());
        }
        $this->assertSame(0, \App\Models\CatalogDossierBatch::count());
    }
}
