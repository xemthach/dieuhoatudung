<?php

namespace App\Services\Catalogue;

use App\Models\CatalogDossierRelease;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Immutable review dataset releases; never mutate commercial Product fields. */
final class CatalogueDatasetRelease
{
    private const KEYS = ['sources' => 'sha256', 'models' => 'model_key', 'statements' => 'fingerprint', 'pages' => 'page_identity'];

    public function build(string $directory, string $version): array
    {
        if (! app()->environment('local')) throw new RuntimeException('Build requires Local source data.');
        if (! preg_match('/^[a-z0-9][a-z0-9.-]{0,79}$/', $version)) throw new RuntimeException('Invalid dataset version.');
        if (is_dir($directory)) throw new RuntimeException('Dataset directory already exists; version is immutable.');
        $data = DB::transaction(fn () => app(CatalogueProductExchange::class)->snapshot());
        foreach (self::KEYS as $type => $key) foreach ($data[$type] as $row) {
            if ($row['review_state'] !== 'needs_review') throw new RuntimeException('This release profile supports review-only data; approved evidence needs a separate publication contract.');
        }
        mkdir($directory, 0750, true);
        $bytes = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($directory.'/dataset.json', $bytes);
        $counts = array_map(fn ($rows) => count($rows), array_intersect_key($data, self::KEYS));
        $byBrand = [];
        $sources = array_column($data['sources'], null, 'sha256');
        $models = array_column($data['models'], null, 'model_key');
        foreach (self::KEYS as $type => $key) foreach ($data[$type] as $row) {
            $hash = match ($type) {
                'sources' => $row['sha256'], 'statements' => $models[$row['model_key']]['source_sha256'],
                default => $row['source_sha256'],
            };
            $brand = $sources[$hash]['brand'];
            $byBrand[$brand][$type] = ($byBrand[$brand][$type] ?? 0) + 1;
        }
        $manifest = [
            'dataset_version' => $version, 'schema_version' => 1, 'profile_version' => 'catalogue-review-v1',
            'state' => 'needs_review', 'scope' => 'All current Local dossier rows; no commercial Products',
            'files' => ['dataset.json' => hash('sha256', $bytes)],
            'logical_sha256' => $this->fingerprint($data), 'counts' => $counts, 'by_brand' => $byBrand,
            'dependencies' => ['import' => [], 'public_display' => [], 'approval' => 'Exact source PDFs must be provisioned and hash-verified separately; no approval is granted by this package.'],
            'sources' => array_map(fn ($source) => array_intersect_key($source, array_flip(['sha256', 'filename', 'brand', 'catalog_title', 'market', 'channel', 'edition', 'page_count'])), $data['sources']),
            'coverage' => 'PARTIAL: reference facts and unresolved candidates; not a complete extraction of every PDF table.',
        ];
        file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->inspect($directory);
        return $manifest;
    }

    public function inspect(string $directory): array
    {
        $path = $directory.'/manifest.json';
        $manifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['schema_version'] ?? null) !== 1 || ($manifest['profile_version'] ?? null) !== 'catalogue-review-v1'
            || array_keys($manifest['files'] ?? []) !== ['dataset.json']) throw new RuntimeException('Unsupported dataset manifest.');
        $file = $directory.'/dataset.json';
        if (! is_file($file) || ! hash_equals($manifest['files']['dataset.json'], hash_file('sha256', $file))) {
            throw new RuntimeException('dataset.json missing or SHA-256 mismatch; retrieve the exact release package again.');
        }
        $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (! hash_equals($manifest['logical_sha256'], $this->fingerprint($data))) throw new RuntimeException('Dataset logical fingerprint mismatch.');
        foreach (self::KEYS as $type => $key) {
            if (count($data[$type]) !== ($manifest['counts'][$type] ?? -1)) throw new RuntimeException('Manifest count mismatch: '.$type);
            foreach ($data[$type] as $row) if ($row['review_state'] !== 'needs_review') throw new RuntimeException('Review dataset contains a publication decision.');
        }
        $receipt = CatalogDossierRelease::where('version', $manifest['dataset_version'])->first();
        if ($receipt && ! hash_equals($receipt->manifest_sha256, hash_file('sha256', $path))) throw new RuntimeException('Same dataset version has different bytes; refuse replacement.');
        return [$manifest, $data];
    }

    public function apply(string $directory): array
    {
        [$manifest] = $this->inspect($directory);
        return DB::transaction(function () use ($directory, $manifest): array {
            DB::table('migrations')->where('migration', '2026_12_02_000001_create_catalog_dossier_tables')->lockForUpdate()->first();
            $this->inspect($directory);
            $exchange = app(CatalogueProductExchange::class);
            $preview = $exchange->preview($directory.'/dataset.json', 'json');
            if (! $preview['valid']) throw new RuntimeException(implode("\n", $preview['errors']));
            if ($preview['changes']['insert'] > 0) {
                $exchange->commit($directory.'/dataset.json', 'json', $preview['database_digest'], $preview['checksum']);
            }
            $verified = $this->verify($directory);
            CatalogDossierRelease::firstOrCreate(['version' => $manifest['dataset_version']], [
                'manifest_sha256' => hash_file('sha256', $directory.'/manifest.json'),
                'logical_sha256' => $manifest['logical_sha256'], 'counts' => $manifest['counts'], 'applied_at' => now(),
            ]);
            return $verified + ['changes' => $preview['changes']];
        });
    }

    public function verify(string $directory): array
    {
        [$manifest, $expected] = $this->inspect($directory);
        $snapshot = app(CatalogueProductExchange::class)->snapshot();
        $scoped = [];
        foreach (self::KEYS as $type => $key) {
            $keys = array_fill_keys(array_column($expected[$type], $key), true);
            $scoped[$type] = array_values(array_filter($snapshot[$type], fn ($row) => isset($keys[$row[$key]])));
        }
        if (! hash_equals($manifest['logical_sha256'], $this->fingerprint($scoped))) {
            throw new RuntimeException('Dataset parity failed: missing/changed records or references; release not marked applied.');
        }
        return ['status' => 'verified', 'dataset_version' => $manifest['dataset_version'], 'logical_sha256' => $manifest['logical_sha256'], 'counts' => $manifest['counts']];
    }

    public function fingerprint(array $data): string
    {
        $logical = [];
        foreach (self::KEYS as $type => $key) {
            $rows = $data[$type];
            usort($rows, fn ($a, $b) => strcmp($a[$key], $b[$key]));
            $logical[$type] = $rows;
        }
        return hash('sha256', json_encode($this->sortMaps($logical), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function sortMaps(mixed $value): mixed
    {
        if (! is_array($value)) return $value;
        if (! array_is_list($value)) ksort($value);
        return array_map(fn ($item) => $this->sortMaps($item), $value);
    }
}
