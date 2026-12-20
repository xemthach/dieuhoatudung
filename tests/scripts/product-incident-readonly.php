<?php

use App\Models\Product;
use App\Services\DataTransfer\DataImportService;
use App\Services\AI\AiGuardPolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('local') || config('database.default') !== 'mysql'
    || ! in_array(config('database.connections.mysql.host'), ['localhost', '127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Local loopback MySQL required.');
}
$path = base_path('tests/browser/product_export_selected_fix_0612.xlsx');
$reader = IOFactory::createReaderForFile($path);
$report = [
    'product_active' => Product::count(),
    'product_trashed' => Product::onlyTrashed()->count(),
    'sheets' => $reader->listWorksheetNames($path),
    'file_bytes' => filesize($path),
    'sha256' => hash_file('sha256', $path),
    'jobs' => DB::table('data_import_jobs')->where('module', 'product')->orderByDesc('id')->limit(10)
        ->get(['id', 'file_name', 'mode', 'status', 'total_rows', 'success_rows', 'failed_rows', 'created_at'])->toArray(),
    'job40_receipts' => DB::table('data_import_receipts')->where('data_import_job_id', 40)
        ->selectRaw('result, count(*) as total')->groupBy('result')->get()->toArray(),
    'product_table_count_without_scopes' => DB::table('products')->count(),
    'fact_policy_btu' => [
        'blog' => app(AiGuardPolicy::class)->fact('btu_per_m2', 'blog'),
        'product' => app(AiGuardPolicy::class)->fact('btu_per_m2', 'product'),
    ],
];
try {
    $method = new ReflectionMethod(DataImportService::class, 'readWorkbook');
    $workbook = $method->invoke(app(DataImportService::class), $path, true);
    $report['workbook'] = ['integrity' => 'VALID', 'contract' => $workbook['manifest']['contract'] ?? 'UNMARKED', 'rows' => $workbook['rows']->count()];
} catch (Throwable $error) {
    $report['workbook'] = ['integrity' => 'REJECTED', 'reason' => $error->getMessage()];
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
