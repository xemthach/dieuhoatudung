<?php

namespace App\Console\Commands;

use App\Services\Catalogue\CatalogueDatasetRelease;
use App\Services\Catalogue\CatalogueProductExchange;
use Illuminate\Console\Command;

final class CatalogueDataset extends Command
{
    protected $signature = 'catalogue:dataset {operation : build|check|dry-run|apply|verify} {directory} {--dataset-version=}';
    protected $description = 'Verify and apply immutable catalogue review datasets without changing commercial Products';

    public function handle(CatalogueDatasetRelease $release): int
    {
        try {
            $directory = rtrim($this->argument('directory'), '/\\');
            $operation = $this->argument('operation');
            if ($operation !== 'build') $release->inspect($directory);
            $result = match ($operation) {
                'build' => $release->build($directory, (string) $this->option('dataset-version')),
                'check' => ['status' => 'valid', 'manifest' => $release->inspect($directory)[0]],
                'dry-run' => app(CatalogueProductExchange::class)->preview($directory.'/dataset.json', 'json'),
                'apply' => $release->apply($directory),
                'verify' => $release->verify($directory),
                default => throw new \RuntimeException('Unknown operation.'),
            };
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return ($result['valid'] ?? true) ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
    }
}
