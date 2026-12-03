<?php

namespace App\Console\Commands;

use App\Services\Catalogue\CatalogueProductExchange;
use Illuminate\Console\Command;
use RuntimeException;

final class ValidateCatalogueDossierFile extends Command
{
    protected $signature = 'catalogue:dossier-validate {file}';
    protected $description = 'Validate a catalogue dossier exchange file without changing database rows';

    public function handle(CatalogueProductExchange $exchange): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This validation command is restricted to Local and Testing.');
            return self::FAILURE;
        }
        $path = realpath((string) $this->argument('file'));
        if (! $path || ! is_file($path)) throw new RuntimeException('File not found.');
        $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $preview = $exchange->preview($path, $format);
        $this->line(json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $preview['valid'] ? self::SUCCESS : self::FAILURE;
    }
}
