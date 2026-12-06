<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DeploymentFingerprintTest extends TestCase
{
    public function test_deployment_preserves_every_original_column_while_accepting_nullable_additions(): void
    {
        $prefix = storage_path('framework/testing/deploy-fingerprint-'.Str::uuid());
        $database = $prefix.'.sqlite';
        $script = $prefix.'.php';
        $columns = $prefix.'.json';
        touch($database);
        preg_match("/php <<'PHP'\r?\n(.*?)\r?\nPHP/s", file_get_contents(base_path('deploy.sh')), $matches);
        $this->assertNotEmpty($matches[1]);
        file_put_contents($script, $matches[1]);
        config(['database.connections.fingerprint_test' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']]);
        try {
            Schema::connection('fingerprint_test')->create('products', function (Blueprint $table) {
                $table->id();
                $table->string('name');
            });
            DB::connection('fingerprint_test')->table('products')->insert(['name' => 'Keep original data']);
            $run = function (string $mode) use ($script, $columns, $database): array {
                $process = new Process([PHP_BINARY, $script], base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
                    'APP_CONFIG_CACHE' => storage_path('framework/testing/fingerprint-unused-config.php'),
                    'CACHE_STORE' => 'array', 'DEPLOY_FINGERPRINT_COLUMNS' => $columns, 'DEPLOY_FINGERPRINT_CAPTURE' => $mode,
                ]);
                $process->mustRun();

                return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            };
            $before = $run('capture');
            Schema::connection('fingerprint_test')->table('products', fn (Blueprint $table) => $table->json('new_evidence')->nullable());
            $this->assertSame($before, $run('verify'));
            DB::connection('fingerprint_test')->table('products')->update(['name' => 'Changed original data']);
            $this->assertNotSame($before, $run('verify'));
        } finally {
            DB::purge('fingerprint_test');
            foreach ([$database, $script, $columns] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
