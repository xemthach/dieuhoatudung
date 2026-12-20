<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
$sqliteName = basename($database);
if (! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || ! str_starts_with($sqliteName, 'dealer-browser-isolated-')
    || ! str_ends_with($sqliteName, '.sqlite')
    || basename($app->getCachedConfigPath()) !== 'dealer-browser-config.php') {
    throw new RuntimeException('Refusing to configure a non-isolated Dealer browser runtime.');
}

$configuration = config()->all();
$configuration['filesystems']['disks']['tmp-for-tests'] = [
    'driver' => 'local',
    'root' => storage_path('framework/testing/dealer-browser-upload-tmp'),
    'throw' => true,
    'visibility' => 'private',
];
$configuration['mail']['default'] = 'array';
$configuration['queue']['default'] = 'sync';
file_put_contents($app->getCachedConfigPath(), '<?php return '.var_export($configuration, true).';');
echo "Isolated Dealer browser runtime configured.\n";
