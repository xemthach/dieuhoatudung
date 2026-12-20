<?php

// Livewire's PHPUnit upload trait normally supplies this disk. Browser HTTP
// requests need a persistent disk shared across their separate PHP requests.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$cacheFile = basename($app->getCachedConfigPath());
$sqlite = config('database.default') === 'sqlite'
    && basename(config('database.connections.sqlite.database')) === 'product-data-governance-browser-isolated.sqlite'
    && $cacheFile === 'browser-config.php';
$mysql = config('database.default') === 'mysql'
    && config('database.connections.mysql.host') === '127.0.0.1'
    && empty(config('database.connections.mysql.url'))
    && preg_match('/^codex_product_edit_test_[a-f0-9]{10}$/D', config('database.connections.mysql.database'))
    && $cacheFile === 'product-edit-browser-config.php';
if (! app()->environment('testing') || (! $sqlite && ! $mysql)) {
    throw new RuntimeException('Refusing to configure a non-isolated browser runtime.');
}
$configuration = config()->all();
$configuration['ai']['worker_desired_state_path'] = storage_path('framework/testing/browser-worker-desired-state.json');
$configuration['filesystems']['disks']['tmp-for-tests'] = [
    'driver'=>'local', 'root'=>storage_path('framework/testing/'.($mysql ? 'product-edit-browser-upload-tmp' : 'browser-upload-tmp')),
    'throw'=>true, 'visibility'=>'private',
];
file_put_contents($app->getCachedConfigPath(), '<?php return '.var_export($configuration, true).';');
echo "Isolated browser upload runtime configured.\n";
