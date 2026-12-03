<?php

namespace App\Console\Commands;

use App\Services\Catalogue\CatalogueProductExchange;
use Illuminate\Console\Command;

final class ExportCatalogueDossier extends Command
{
    protected $signature = 'catalogue:dossier-export {directory : Destination directory}';
    protected $description = 'Export the current catalogue dossier in CSV, XLSX, and JSON formats';

    public function handle(CatalogueProductExchange $exchange): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This bulk export command is restricted to Local and Testing.');
            return self::FAILURE;
        }
        $directory = (string) $this->argument('directory');
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error('Could not create export directory.');
            return self::FAILURE;
        }
        foreach (['csv', 'xlsx', 'json'] as $format) {
            $generated = $exchange->export($format);
            $target = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'catalogue-dossier-v1.' . $format;
            if (! copy($generated, $target)) {
                $this->error("Could not write {$format} export.");
                return self::FAILURE;
            }
            $this->line(json_encode([
                'format' => $format, 'path' => $target, 'bytes' => filesize($target),
                'sha256' => hash_file('sha256', $target),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        return self::SUCCESS;
    }
}
