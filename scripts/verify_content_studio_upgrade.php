<?php

// Local-only backup, restore rehearsal and additive schema upgrade. Never uses
// a production connection and never drops the source database.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = config('database.connections.mysql');
if (($argv[1] ?? '') !== '--apply-local' || ! app()->environment('local')
    || config('database.default') !== 'mysql' || filled($connection['url'] ?? null)
    || ! in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Explicit --apply-local with loopback Local MySQL required.');
}
$source = $connection['database'];
if (! preg_match('/^[A-Za-z0-9_-]+$/D', $source)) {
    throw new RuntimeException('Invalid source identifier.');
}
$pending = array_values(array_diff(array_map(fn ($file) => pathinfo($file, PATHINFO_FILENAME), glob(database_path('migrations/*.php'))), DB::table('migrations')->pluck('migration')->all()));
if (array_diff($pending, ['2026_12_06_000001_add_ai_content_capabilities_and_media_evidence']) !== []) {
    throw new RuntimeException('Unexpected pending migrations; inspect before upgrading.');
}
$directory = storage_path('app/private/content-studio-upgrade/'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(4)));
if (! mkdir($directory, 0700, true)) {
    throw new RuntimeException('Cannot create private backup directory.');
}
$options = $directory.'/mysql-options.cnf';
$quote = static fn ($value) => '"'.addcslashes((string) $value, "\\\"\n\r").'"';
file_put_contents($options, "[client]\nhost=".$quote($connection['host'])."\nport=".(int) $connection['port']."\nuser=".$quote($connection['username'])."\npassword=".$quote($connection['password'])."\n");
chmod($options, 0600);
$pdo = DB::connection()->getPdo();
$clone = 'audit_studio_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(4));
if (! preg_match('/^audit_studio_[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/D', $clone) || $clone === $source) {
    throw new RuntimeException('Unsafe restore target.');
}
$columns = [];
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $columns[$table] = array_column($pdo->query('SHOW COLUMNS FROM `'.str_replace('`', '``', $table).'`')->fetchAll(PDO::FETCH_ASSOC), 'Field');
}
$digest = static function (PDO $pdo, string $database, array $columns): array {
    $result = [];
    foreach ($columns as $table => $fields) {
        $table = str_replace('`', '``', $table);
        $quoted = array_map(fn ($field) => '`'.str_replace('`', '``', $field).'`', $fields);
        $primary = $pdo->query('SHOW KEYS FROM `'.$database.'`.`'.$table.'` WHERE Key_name = \'PRIMARY\'')->fetchAll(PDO::FETCH_ASSOC);
        usort($primary, fn ($a, $b) => $a['Seq_in_index'] <=> $b['Seq_in_index']);
        $order = $primary ? array_map(fn ($key) => '`'.str_replace('`', '``', $key['Column_name']).'`', $primary) : $quoted;
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $statement = $pdo->query('SELECT '.implode(',', $quoted).' FROM `'.$database.'`.`'.$table.'` ORDER BY '.implode(',', $order));
        $hash = hash_init('sha256');
        $rows = 0;
        while ($row = $statement->fetch(PDO::FETCH_NUM)) {
            $serialized = json_encode(array_map(fn ($value) => $value === null ? null : base64_encode((string) $value), $row), JSON_THROW_ON_ERROR);
            hash_update($hash, strlen($serialized).':'.$serialized);
            $rows++;
        }
        $statement->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $result[$table] = ['rows' => $rows, 'old_columns_sha256' => hash_final($hash)];
    }

    return $result;
};
$created = false;
try {
    $before = $digest($pdo, $source, $columns);
    $sql = $directory.'/database.sql';
    (new Process(['mysqldump', '--defaults-extra-file='.$options, '--single-transaction', '--no-tablespaces', '--skip-lock-tables', '--set-gtid-purged=OFF', '--result-file='.$sql, $source]))->setTimeout(300)->mustRun();
    $sha = hash_file('sha256', $sql);
    file_put_contents($directory.'/database.sql.sha256', $sha.'  database.sql'.PHP_EOL);
    $pdo->exec('CREATE DATABASE `'.$clone.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    (new Process(['mysql', '--defaults-extra-file='.$options, $clone]))->setInput(fopen($sql, 'rb'))->setTimeout(300)->mustRun();
    if ($digest($pdo, $clone, $columns) !== $before) {
        throw new RuntimeException('Restored data differs from Local source.');
    }
    config(['database.connections.studio_rehearsal' => array_replace($connection, ['database' => $clone])]);
    Artisan::call('migrate', ['--database' => 'studio_rehearsal', '--force' => true]);
    $rehearsed = $digest($pdo, $clone, $columns);
    foreach ($before as $table => $value) {
        if ($table !== 'migrations' && $rehearsed[$table] !== $value) {
            throw new RuntimeException('Rehearsal changed data: '.$table);
        }
    }
    if ($digest($pdo, $source, $columns) !== $before) {
        throw new RuntimeException('Local source changed during rehearsal; stop and inspect.');
    }
    Artisan::call('migrate', ['--force' => true]);
    $after = $digest($pdo, $source, $columns);
    foreach ($before as $table => $value) {
        if ($table !== 'migrations' && $after[$table] !== $value) {
            throw new RuntimeException('Local upgrade changed data: '.$table);
        }
    }
    $proof = ['backup_file' => $sql, 'backup_sha256' => $sha, 'restore_rehearsal' => 'PASS',
        'migration' => 'PASS', 'data_parity' => 'PASS', 'tables_verified' => count($columns) - 1,
        'products' => $after['products']['rows'], 'applied' => $pending, 'before' => $before, 'after' => $after];
    file_put_contents($directory.'/proof.json', json_encode($proof, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo json_encode(array_diff_key($proof, ['before' => true, 'after' => true]), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    DB::purge('studio_rehearsal');
    if ($created) {
        $pdo->exec('DROP DATABASE `'.$clone.'`');
    }
    if (is_file($options)) {
        unlink($options);
    }
}
