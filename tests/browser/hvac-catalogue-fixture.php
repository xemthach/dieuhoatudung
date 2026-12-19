<?php

use App\Models\Brand;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacEvidence;
use App\Services\Catalogue\HvacTaxonomy;
use Illuminate\Contracts\Console\Kernel;
use Spatie\Permission\Models\Permission;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.url')
    || ! preg_match('/^hvac_catalogue_browser_[a-z0-9_]+$/D', config('database.connections.mysql.database'))) {
    throw new RuntimeException('HVAC browser fixture requires an isolated MySQL browser database.');
}

$brand = Brand::query()->firstOrCreate(['slug' => 'fixture-hvac'], ['name' => 'Fixture HVAC']);
$reviewer = User::query()->where('email', 'hvac-fixture@example.test')->first()
    ?? User::factory()->create(['email' => 'hvac-fixture@example.test', 'is_active' => true]);
$reviewer->givePermissionTo(Permission::findOrCreate('catalogue_dossier.review'));
$evidence = app(HvacEvidence::class);
$catalogue = app(HvacCatalogue::class);
$document = $evidence->registerDocument([
    'brand_id' => $brand->id, 'document' => 'Synthetic E2E fixture', 'document_type' => 'compatibility_table',
    'official_url' => 'https://example.test/hvac-fixture.pdf', 'market_region' => 'VN', 'revision' => 'Fixture 1',
    'retrieved_at' => now()->subDay()->toDateTimeString(), 'sha256' => str_repeat('a', 64),
]);
$evidence->verifyDocument($document, $reviewer);
$fixture = function (string $model, array $axes) use ($brand, $reviewer, $evidence, $catalogue, $document): Product {
    $product = Product::query()->where('sku', $model)->first() ?? Product::factory()->create([
        'brand_id' => $brand->id, 'sku' => $model, 'model_code' => $model, 'name' => $model,
        'slug' => strtolower($model), 'is_active' => true,
    ]);
    $axes = HvacTaxonomy::normalize($axes + ['product_kind' => 'component', 'sell_mode' => 'individual', 'market_region' => 'VN']);
    $fact = $evidence->registerFact($document, 'taxonomy', $axes, 'Table E2E', 'Synthetic scope only.', $product);
    $evidence->verifyFact($fact, $reviewer);
    $catalogue->classify($product, $axes, $fact);

    return $product;
};
$cassette = $fixture('TEST-CASSETTE', ['product_family' => 'air_conditioning', 'component_role' => 'indoor', 'form_factor' => 'cassette_4_way']);
$panel = $fixture('TEST-PANEL', ['product_family' => 'accessory', 'component_role' => 'panel']);
$remote = $fixture('TEST-REMOTE', ['product_family' => 'accessory', 'component_role' => 'wireless_controller']);
$receiver = $fixture('TEST-RECEIVER', ['product_family' => 'accessory', 'component_role' => 'receiver']);
foreach ([
    [$panel, $cassette, 'PANEL_FOR', 'REQUIRED_SEPARATE'],
    [$cassette, $remote, 'CONTROLLED_BY', 'OPTIONAL'],
    [$receiver, $remote, 'RECEIVER_FOR', 'REQUIRED_SEPARATE'],
] as [$source, $target, $relation, $requiredness]) {
    $fact = $evidence->registerFact($document, 'relation:'.$relation, HvacCatalogue::compatibilityValue($requiredness, null),
        'Table E2E', 'Synthetic exact pair only.', $source, null, $target);
    $evidence->verifyFact($fact, $reviewer);
    $catalogue->recordCompatibility($source, $target, $relation, $requiredness, $fact);
}
echo route('product.show', $cassette->slug).PHP_EOL;
