<?php

use App\Models\Product;
use App\Models\User;
use App\Models\CatalogSource;
use App\Models\CatalogModel;
use App\Models\Tag;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'mysql'
    || ! preg_match('/^codex_product_edit_test_[a-f0-9]{10}$/D', config('database.connections.mysql.database'))) {
    throw new RuntimeException('A dedicated product-edit MySQL test database is required.');
}
$stateFile = storage_path('framework/testing/product-edit-mysql-state.json');
$command = $argv[1] ?? '';
if (in_array($command, ['setup', 'setup-five'], true)) {
    $password = bin2hex(random_bytes(20));
    $user = User::factory()->create(['password' => Hash::make($password), 'is_active' => true]);
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));
    $product = Product::where('sku', 'E2E-BUSINESS-001')->first() ?? Product::factory()->create([
        'sku' => 'E2E-BUSINESS-001', 'name' => 'E2E Old Product Name',
        'short_description' => 'E2E Original Short Description', 'seo_title' => 'E2E Original SEO',
        'seo_description' => 'E2E Original SEO Description',
    ]);
    $source = CatalogSource::firstOrCreate(['source_name' => 'E2E isolated catalog'], ['source_type' => 'xlsx', 'source_sha256' => str_repeat('a', 64)]);
    $catalogModel = CatalogModel::firstOrCreate(['catalog_source_id' => $source->id, 'sku' => 'E2E-BUSINESS-001'], ['model' => 'E2E-MODEL', 'normalized_model' => 'E2EMODEL']);
    $product->update([
        'name' => 'E2E Old Product Name', 'short_description' => 'E2E Original Short Description',
        'seo_title' => 'E2E Original SEO', 'seo_description' => 'E2E Original SEO Description',
        'catalog_source_id' => $source->id, 'catalog_model_id' => $catalogModel->id,
        'technical_capacity_btu' => 11800, 'marketing_capacity_btu' => 12000,
        'specs_json' => [['key' => 'capacity_kw', 'value' => '3.50']],
        'main_image' => 'test-media/product.jpg', 'gallery_json' => ['test-media/gallery.jpg'],
        'regular_price' => 12345678,
    ]);
    $tag = Tag::firstOrCreate(['slug' => 'e2e-business-tag'], ['name' => 'E2E business tag']);
    $product->tags()->syncWithoutDetaching([$tag->id]);
    if ($command === 'setup-five') {
        for ($row = 2; $row <= 5; $row++) {
            $sku = sprintf('E2E-BUSINESS-%03d', $row);
            if (! Product::where('sku', $sku)->exists()) {
                Product::factory()->create([
                    'sku' => $sku,
                    'technical_capacity_btu' => 11800,
                    'marketing_capacity_btu' => 12000,
                ]);
            }
        }
    }
    file_put_contents($stateFile, json_encode(['email' => $user->email, 'password' => $password, 'id' => $product->id]));
    echo 'Fixture ready';
} elseif ($command === 'edit') {
    $path = $argv[2];
    $book = IOFactory::load($path);
    $sheet = $book->getActiveSheet();
    $headers = $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0];
    $changes = ['name' => 'E2E New Product Name'];
    if (($argv[3] ?? 'multi') === 'multi') {
        $changes += ['short_description' => 'E2E New Short Description', 'seo_title' => 'E2E New SEO', 'seo_description' => 'E2E New SEO Description'];
    }
    foreach ($changes as $field => $value) {
        $index = array_search($field, $headers, true);
        if ($index === false) throw new RuntimeException('Missing column '.$field);
        $sheet->setCellValueExplicit([$index + 1, 2], $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
    }
    IOFactory::createWriter($book, 'Xlsx')->save($path);
    $book->disconnectWorksheets();
    echo 'Workbook edited';
} elseif ($command === 'snapshot') {
    $state = json_decode(file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);
    $product = Product::findOrFail($state['id']);
    echo json_encode([
        'product' => $product->getRawOriginal(),
        'products' => Product::orderBy('id')->get()->map->getRawOriginal()->all(),
        'latest_import' => App\Models\DataImportJob::latest('id')->first()?->only(['status', 'updated_rows', 'skipped_rows', 'created_rows', 'failed_rows']),
        'tag_ids' => $product->tags()->orderBy('tags.id')->pluck('tags.id')->all(),
        'catalog_source' => $product->catalogSource?->getRawOriginal(),
        'catalog_model' => $product->catalogModel?->getRawOriginal(),
    ], JSON_THROW_ON_ERROR);
} elseif ($command === 'verify-export') {
    $book = IOFactory::load($argv[2]);
    $sheet = $book->getActiveSheet();
    $headers = $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0];
    $index = array_search('name', $headers, true);
    $expected = ($argv[3] ?? '') === 'unchanged' ? 'E2E Old Product Name' : 'E2E New Product Name';
    if ($index === false || $sheet->getCell([$index + 1, 2])->getValue() !== $expected) {
        throw new RuntimeException('Re-export does not contain the updated name.');
    }
    $book->disconnectWorksheets();
    echo 'Re-export verified';
} else {
    throw new RuntimeException('Unknown fixture command.');
}
