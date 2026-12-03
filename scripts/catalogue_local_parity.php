<?php

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('local') || config('database.default') !== 'mysql'
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Local loopback MySQL required.');
}
$target = $argv[1] ?? '';
if ($target !== 'codex_catalogue_restore_20261202') throw new RuntimeException('Unexpected restore database.');
$cfg = config('database.connections.mysql');
$cfg['database'] = $target;
config(['database.connections.catalogue_restore' => $cfg]);
$models = [App\Models\Product::class, App\Models\CatalogSource::class,
    App\Models\CatalogModel::class, App\Models\CatalogModelField::class,
    App\Models\SiteSetting::class];
$results = [];
foreach ($models as $class) {
    $pair = [];
    foreach (['mysql', 'catalogue_restore'] as $connection) {
        $hash = hash_init('sha256');
        $count = 0;
        $model = new $class;
        $model->setConnection($connection);
        foreach ($model->newQueryWithoutScopes()->orderBy('id')->cursor() as $row) {
            $attributes = $row->getRawOriginal();
            ksort($attributes);
            hash_update($hash, json_encode($attributes, JSON_THROW_ON_ERROR)."\n");
            $count++;
        }
        $pair[$connection] = ['count' => $count, 'sha256' => hash_final($hash)];
    }
    $results[$class] = ['match' => $pair['mysql'] === $pair['catalogue_restore'], 'values' => $pair];
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
exit(in_array(false, array_column($results, 'match'), true) ? 1 : 0);
