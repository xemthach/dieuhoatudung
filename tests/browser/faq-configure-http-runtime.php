<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
if (! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || basename($database) !== 'faq-browser-isolated.sqlite'
    || basename($app->getCachedConfigPath()) !== 'faq-browser-config.php') {
    throw new RuntimeException('Refusing to configure a non-isolated FAQ browser runtime.');
}

$configuration = config()->all();
$configuration['cache']['stores']['faq-browser-mailbox'] = [
    'driver' => 'file',
    'path' => storage_path('framework/testing/faq-browser-mailbox'),
];
$configuration['filament']['cache_store'] = 'faq-browser-mailbox';
$configuration['filesystems']['disks']['tmp-for-tests'] = [
    'driver' => 'local',
    'root' => storage_path('framework/testing/faq-browser-upload-tmp'),
    'throw' => true,
    'visibility' => 'private',
];
file_put_contents($app->getCachedConfigPath(), '<?php return '.var_export($configuration, true).';');
echo "Isolated FAQ browser runtime configured.\n";
