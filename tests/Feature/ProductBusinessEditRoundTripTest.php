<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\DataTransfer\DataExportService;
use App\Services\DataTransfer\DataImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ProductBusinessEditRoundTripTest extends TestCase
{
    use RefreshDatabase;

    public function test_edited_business_xlsx_preview_contains_name_diff_and_updates_product(): void
    {
        $product = Product::factory()->create(['sku' => 'ROUNDTRIP-001', 'name' => 'Old name']);
        $before = $product->fresh()->getRawOriginal();
        $export = app(DataExportService::class)->export('product', 'xlsx', selectedIds: [$product->id], scope: 'selected', intent: 'business_edit');
        $path = Storage::disk('local')->path($export->file_path);
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $headers = $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0];
        $sheet->setCellValueExplicit([array_search('name', $headers, true) + 1, 2], 'New name', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        $book->disconnectWorksheets();
        try {
            $job = app(DataImportService::class)->uploadAndPreview('product', $path, 'edit.xlsx', 'xlsx', 'update', 'sku', intent: 'business');
            $this->assertSame('previewing', $job->status, json_encode($job->error_report_json));
            $this->assertSame(0, $job->failed_rows, json_encode($job->error_report_json));
            $this->assertSame('Old name', data_get($job->preview_data_json, '0.diff.name.old'));
            $this->assertSame('New name', data_get($job->preview_data_json, '0.diff.name.new'));
            $this->assertSame('completed', app(DataImportService::class)->confirmImport($job)->status);
            $this->assertSame('New name', $product->fresh()->name);
            $after = $product->fresh()->getRawOriginal();
            unset($before['name'], $before['updated_at'], $after['name'], $after['updated_at']);
            $this->assertSame($before, $after);
        } finally {
            Storage::disk('local')->delete($export->file_path);
            if (isset($job)) Storage::disk('local')->delete($job->file_path);
        }
    }

    public function test_multiple_fields_and_blank_cells_preserve_unrelated_values(): void
    {
        $product = Product::factory()->create(['sku' => 'ROUNDTRIP-002', 'name' => 'Old', 'short_description' => 'Keep me', 'seo_title' => 'Old SEO', 'seo_description' => 'Old description']);
        $path = storage_path('framework/testing/product-roundtrip-'.bin2hex(random_bytes(8)).'.csv');
        file_put_contents($path, "sku,name,short_description,seo_title,seo_description,category_slug\nROUNDTRIP-002,New,,New SEO,New description,   \n");
        try {
            $job = app(DataImportService::class)->uploadAndPreview('product', $path, 'edit.csv', 'csv', 'update', 'sku', intent: 'business');
            $this->assertSame('previewing', $job->status, json_encode($job->error_report_json));
            $this->assertSame(['name', 'seo_title', 'seo_description'], array_keys($job->preview_data_json[0]['diff']));
            $this->assertSame('completed', app(DataImportService::class)->confirmImport($job)->status);
            $product->refresh();
            $this->assertSame('New', $product->name);
            $this->assertSame('Keep me', $product->short_description);
            $this->assertSame('New SEO', $product->seo_title);
            $this->assertSame('New description', $product->seo_description);
        } finally {
            unlink($path);
            if (isset($job)) Storage::disk('local')->delete($job->file_path);
        }
    }

    public function test_unchanged_business_export_does_not_save_product(): void
    {
        $product = Product::factory()->create(['sku' => 'ROUNDTRIP-003', 'name' => 'Unchanged']);
        $export = app(DataExportService::class)->export('product', 'xlsx', selectedIds: [$product->id], scope: 'selected', intent: 'business_edit');
        try {
            $job = app(DataImportService::class)->uploadAndPreview('product', Storage::disk('local')->path($export->file_path), 'edit.xlsx', 'xlsx', 'update', 'sku', intent: 'business');
            $this->assertSame('previewing', $job->status, json_encode($job->error_report_json));
            $this->assertSame('unchanged', $job->preview_data_json[0]['action']);
            $this->assertSame([], $job->preview_data_json[0]['diff']);
            $result = app(DataImportService::class)->confirmImport($job);
            $this->assertSame('completed', $result->status);
            $this->assertSame(0, $result->updated_rows);
            $this->assertSame(1, $result->skipped_rows);
        } finally {
            Storage::disk('local')->delete($export->file_path);
            if (isset($job)) Storage::disk('local')->delete($job->file_path);
        }
    }

    public function test_auto_detection_uses_business_handler_for_unmarked_xlsx(): void
    {
        $product = Product::factory()->create(['sku' => 'ROUNDTRIP-004']);
        $export = app(DataExportService::class)->export('product', 'xlsx', selectedIds: [$product->id], scope: 'selected', intent: 'business_edit');
        try {
            $job = app(DataImportService::class)->uploadAndPreview('product', Storage::disk('local')->path($export->file_path), 'edit.xlsx', 'xlsx', 'update', 'sku', intent: 'detect');
            $this->assertSame('PRODUCT_DATA_EDIT', data_get($job->format_context_json, 'contract'));
            $this->assertSame('business', data_get($job->format_context_json, 'intent'));
            $this->assertSame('detect', data_get($job->format_context_json, 'requested_intent'));
        } finally {
            Storage::disk('local')->delete($export->file_path);
            if (isset($job)) Storage::disk('local')->delete($job->file_path);
        }
    }
}
