<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Catalog\CatalogSourceIdentityRepair;
use Illuminate\Console\Command;

class VerifyCatalogSourceIdentity extends Command
{
    protected $signature = 'catalog:verify-source-identity
        {--source=* : Explicit source IDs}
        {--plan= : Private JSON plan path outside the public directory}
        {--apply : Apply the previously reviewed plan on Local only}
        {--digest= : SHA-256 printed by dry-run}
        {--backup-proof= : Verified local backup/restore proof JSON}
        {--actor= : Super Admin operator ID}';

    protected $description = 'Verify legacy Catalog source hashes against original files and all stored model evidence.';

    public function handle(CatalogSourceIdentityRepair $repair): int
    {
        try {
            $path = (string) $this->option('plan');
            $privateRoot = realpath(storage_path('app/private'));
            $directory = realpath(dirname($path));
            if (! $privateRoot || ! $directory || ! str_starts_with(strtolower($directory).DIRECTORY_SEPARATOR, strtolower($privateRoot).DIRECTORY_SEPARATOR)) {
                throw new \InvalidArgumentException('Plan must be stored under storage/app/private in an existing directory.');
            }
            if (! $this->option('apply')) {
                $ids = array_values(array_unique(array_map('intval', $this->option('source'))));
                sort($ids);
                if ($ids === [] || min($ids) < 1) throw new \InvalidArgumentException('Explicit positive --source IDs required.');
                if (is_file($path)) throw new \InvalidArgumentException('Plan already exists; use a new filename.');
                $plan = $repair->inspect($ids);
                file_put_contents($path, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                chmod($path, 0600);
                $this->line(json_encode(['status' => 'VERIFIED_DRY_RUN', 'sources' => count($ids), 'plan_sha256' => $repair->digest($plan)], JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            $connection = config('database.connections.'.config('database.default'));
            if (! app()->environment('local') || config('database.default') !== 'mysql'
                || filled($connection['url'] ?? null)
                || ! in_array($connection['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)) {
                throw new \InvalidArgumentException('Apply requires Local loopback MySQL without a URL override.');
            }
            $proof = json_decode(file_get_contents((string) $this->option('backup-proof')), true, flags: JSON_THROW_ON_ERROR);
            if (($proof['restore_success'] ?? false) !== true || ($proof['source_unchanged'] ?? false) !== true
                || ! is_file($proof['backup_file'] ?? '') || ! hash_equals($proof['backup_sha256'] ?? '', hash_file('sha256', $proof['backup_file']))) {
                throw new \InvalidArgumentException('Verified backup SHA-256 and restore proof required.');
            }
            $actor = User::findOrFail((int) $this->option('actor'));
            if (! $actor->isSuperAdmin()) throw new \InvalidArgumentException('Super Admin actor required.');
            foreach (['products', 'catalog_sources', 'catalog_models', 'catalog_model_fields'] as $table) {
                $rows = \Illuminate\Support\Facades\DB::table($table)->count();
                $checksum = (array) \Illuminate\Support\Facades\DB::selectOne('CHECKSUM TABLE '.$table.' EXTENDED');
                if (($proof['source_before'][$table]['rows'] ?? null) !== $rows
                    || (string) ($proof['source_before'][$table]['checksum'] ?? '') !== (string) ($checksum['Checksum'] ?? '')) {
                    throw new \InvalidArgumentException('Backup does not match current data: '.$table);
                }
            }
            $plan = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $result = $repair->apply($plan, (string) $this->option('digest'), $actor->id);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
    }
}
