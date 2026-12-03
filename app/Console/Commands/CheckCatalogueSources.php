<?php

namespace App\Console\Commands;

use App\Models\CatalogDossierSource;
use Illuminate\Console\Command;

final class CheckCatalogueSources extends Command
{
    protected $signature = 'catalogue:sources-check';
    protected $description = 'Verify original PDF bytes under CATALOGUE_SOURCE_ROOT before human approval';

    public function handle(): int
    {
        $root = realpath(config('catalogue.source_root'));
        $errors = [];
        $checked = 0;
        foreach (CatalogDossierSource::query()->orderBy('id')->cursor() as $source) {
            $path = $root ? realpath($root.DIRECTORY_SEPARATOR.$source->relative_path) : false;
            $valid = $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path)
                && hash_equals($source->sha256, hash_file('sha256', $path));
            if ($valid) $checked++;
            else $errors[] = ['source' => $source->source_code, 'file' => $source->filename, 'sha256' => $source->sha256,
                'action' => 'Provision the original PDF under CATALOGUE_SOURCE_ROOT with the manifest relative path.'];
        }
        $this->line(json_encode(['checked' => $checked, 'errors' => $errors], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
