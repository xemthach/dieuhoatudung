<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || basename(config('database.connections.sqlite.database')) !== 'product-data-governance-browser-isolated.sqlite') {
    throw new RuntimeException('Isolated browser database required.');
}
$user = App\Models\User::factory()->create(['is_active' => true]);
$password = bin2hex(random_bytes(12));
$user->update(['password' => Illuminate\Support\Facades\Hash::make($password)]);
$user->assignRole(Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
$source = App\Models\CatalogDossierSource::create(['sha256' => hash('sha256', 'ui-test'),
    'brand' => 'UI fixture', 'filename' => 'fixture.pdf', 'page_count' => 1]);
for ($i = 1; $i <= 45; $i++) {
    App\Models\CatalogDossierModel::create(['catalog_dossier_source_id' => $source->id,
        'model_key' => hash('sha256', 'ui-model-'.$i), 'model_raw' => 'UI-MODEL-'.$i,
        'lookup_key' => 'ui'.$i, 'role' => 'indoor']);
}
echo json_encode(['email' => $user->email, 'password' => $password]);
