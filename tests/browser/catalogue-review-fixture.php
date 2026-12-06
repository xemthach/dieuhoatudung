<?php

use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierReview;
use App\Models\CatalogDossierSource;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || basename(config('database.connections.sqlite.database')) !== 'product-data-governance-browser-isolated.sqlite') {
    throw new RuntimeException('Isolated browser database required.');
}
$statePath = storage_path('framework/testing/catalogue-review-fixture.json');
if (($argv[1] ?? 'setup') === 'snapshot') {
    $state = json_decode(file_get_contents($statePath), true);
    echo json_encode([
        'candidate_product' => CatalogDossierModel::findOrFail($state['candidate'])->product_id,
        'resolved_product' => CatalogDossierModel::findOrFail($state['resolved'])->product_id,
        'review_count' => CatalogDossierReview::whereIn('catalog_dossier_model_id', [$state['candidate'], $state['resolved']])->count(),
    ]);
    exit;
}
$user = User::factory()->create(['is_active' => true]);
$password = bin2hex(random_bytes(12));
$user->update(['password' => Hash::make($password)]);
$user->assignRole(Role::findOrCreate('super_admin', 'web'));
$source = CatalogDossierSource::create(['sha256' => hash('sha256', 'review-browser'),
    'brand' => 'Review fixture', 'filename' => 'fixture.pdf', 'page_count' => 1]);
$models = [];
foreach (['candidate' => 'unresolved_mention', 'resolved' => 'indoor'] as $key => $role) {
    $models[$key] = CatalogDossierModel::create(['catalog_dossier_source_id' => $source->id,
        'model_key' => hash('sha256', 'review-browser-'.$key), 'model_raw' => 'REVIEW-'.$key,
        'lookup_key' => $key, 'role' => $role])->id;
}
$state = ['email' => $user->email, 'password' => $password, ...$models,
    'product' => Product::factory()->create()->id];
file_put_contents($statePath, json_encode($state));
echo json_encode($state);
