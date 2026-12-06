<?php

// Run focused tests in a newly generated MySQL database, never the Local source.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = config('database.connections.mysql');
if (! app()->environment('local') || config('database.default') !== 'mysql'
    || filled($connection['url'] ?? null)
    || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Local loopback MySQL required.');
}
$target = 'audit_studio_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(4));
if (! preg_match('/^audit_studio_[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/D', $target) || $target === $connection['database']) {
    throw new RuntimeException('Unsafe test database.');
}
$pdo = DB::connection()->getPdo();
$snapshot = static function (PDO $pdo): array {
    $result = [];
    foreach (['products', 'catalog_sources', 'catalog_models', 'catalog_model_fields', 'site_settings', 'dealers', 'dealer_brand', 'dealer_product_category', 'dealer_dealer_service', 'dealer_reviews', 'ai_content_jobs'] as $table) {
        $result[$table] = $pdo->query('CHECKSUM TABLE '.$table.' EXTENDED')->fetch(PDO::FETCH_ASSOC)['Checksum'];
    }

    return $result;
};
$before = $snapshot($pdo);
$created = false;
try {
    $pdo->exec('CREATE DATABASE '.$target.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    $environment = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $target,
        'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'],
        'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'], 'DB_URL' => '',
        'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ];
    $probe = new Process([PHP_BINARY, '-r',
        'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); if(config("database.default")!=="mysql" || config("database.connections.mysql.database")!==getenv("DB_DATABASE") || !str_starts_with(getenv("DB_DATABASE"),"audit_studio_")) exit(1);',
    ], base_path(), $environment);
    $probe->mustRun();
    $test = new Process([PHP_BINARY, 'artisan', 'test',
        'tests/Feature/ImportGovernanceTest.php', 'tests/Feature/ProductTransferTest.php',
        'tests/Feature/ProductSystemRestoreRoundTripTest.php',
        'tests/Feature/DealerVNextTest.php',
        'tests/Feature/ContentStudioTest.php', 'tests/Feature/CatalogueDossierReviewTest.php',
        'tests/Feature/AIProviderGatewayTest.php', 'tests/Feature/AIContentGovernanceTest.php',
        'tests/Feature/AIProductContentSystemTest.php', '--no-ansi',
    ], base_path(), $environment);
    $test->setTimeout(600);
    $test->run();
    echo $test->getOutput();
    if ($test->getErrorOutput() !== '') {
        fwrite(STDERR, $test->getErrorOutput());
    }
    if ($before !== $snapshot($pdo)) {
        throw new RuntimeException('Local source changed during isolated MySQL verification.');
    }
    echo json_encode(['source_unchanged' => true, 'isolated_mysql_test_exit' => $test->getExitCode()]).PHP_EOL;
    $exitCode = $test->isSuccessful() ? 0 : 1;
} finally {
    if ($created) {
        $pdo->exec('DROP DATABASE '.$target);
    }
}
exit($exitCode);
