<?php

namespace App\Console\Commands;

use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierPage;
use App\Models\CatalogDossierSource;
use App\Models\CatalogDossierStatement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Load supplied, non-publishable reference rows into the review-only dossier store. */
final class IngestCatalogueDossierReference extends Command
{
    protected $signature = 'catalogue:dossier-ingest {directory} {--survey=} {--commit : Persist review-only catalogue evidence}';
    protected $description = 'Preview or ingest the supplied catalogue reference dataset as unapproved evidence';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This evidence-ingest command is restricted to Local and Testing.');
            return self::FAILURE;
        }

        $directory = realpath((string) $this->argument('directory'));
        if (! $directory || ! is_dir($directory)) throw new RuntimeException('Reference directory not found.');
        $reference = json_decode(file_get_contents($directory . DIRECTORY_SEPARATOR . 'Doi_chung_catalogue.json'), true, 512, JSON_THROW_ON_ERROR);
        if (($reference['purpose'] ?? null) !== 'reference_fixtures_not_publishable_inventory' || ($reference['schema_version'] ?? null) !== '1.0') {
            throw new RuntimeException('Reference package purpose/version is not the approved fixture contract.');
        }

        if (! $this->option('survey')) throw new RuntimeException('Provide the complete PDF page survey with --survey.');
        $survey = json_decode(file_get_contents((string) $this->option('survey')), true, 512, JSON_THROW_ON_ERROR);
        if (($survey['schema_version'] ?? null) !== 1 || ! is_array($survey['files'] ?? null)) throw new RuntimeException('Invalid PDF survey manifest.');

        $sourceMap = [];
        foreach ($reference['Sources'] as $source) {
            if (! preg_match('/^[a-f0-9]{64}$/', $source['sha256'] ?? '')) throw new RuntimeException('Invalid source SHA-256 in reference package.');
            $sourceMap[$source['source']] = $source;
        }
        foreach (['Specs', 'Features', 'Relations'] as $name) {
            foreach ($reference[$name] as $row) if (! isset($sourceMap[$row['source']])) throw new RuntimeException("{$name} row refers to unknown source.");
        }
        $mentions = $this->readMentions($directory . DIRECTORY_SEPARATOR . 'Model_mentions.csv');
        foreach ($mentions as $row) if (! isset($sourceMap[$row['source']])) throw new RuntimeException('Model mention refers to unknown source.');
        foreach ($survey['files'] as $file) {
            if (! preg_match('/^[a-f0-9]{64}$/', $file['sha256'] ?? '') || ! isset($file['relative_path'], $file['page_count'], $file['pages'])) throw new RuntimeException('Invalid survey source entry.');
            $catalogueRoot = dirname($directory);
            $pdfPath = realpath($catalogueRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file['relative_path']));
            if (! $pdfPath || ! str_starts_with($pdfPath, $catalogueRoot . DIRECTORY_SEPARATOR) || ! hash_equals($file['sha256'], hash_file('sha256', $pdfPath))) {
                throw new RuntimeException('PDF is missing or changed since survey: ' . basename((string) $file['relative_path']));
            }
            if (count($file['pages']) !== (int) $file['page_count']) throw new RuntimeException('Survey page count mismatch.');
        }

        $counts = [
            'sources' => count(array_unique(array_merge(array_column($reference['Sources'], 'sha256'), array_column($survey['files'] ?? [], 'sha256')))),
            'pages' => array_sum(array_map(fn (array $file) => count($file['pages'] ?? []), $survey['files'] ?? [])),
            'models' => $this->countModelIdentities($reference, $sourceMap, $mentions),
            'statements' => count($reference['Specs']) + count($reference['Features']) + count($reference['Relations']) + count($mentions),
            'all_review_state' => 'needs_review',
            'products_created_or_updated' => 0,
        ];
        $this->table(['Item', 'Count / policy'], collect($counts)->map(fn ($value, $key) => [$key, is_int($value) ? number_format($value) : $value])->values()->all());
        if (! $this->option('commit')) {
            $this->comment('Dry run only. Re-run with --commit after an approved Local database backup and migration.');
            return self::SUCCESS;
        }

        foreach (['catalog_dossier_sources', 'catalog_dossier_models', 'catalog_dossier_statements', 'catalog_dossier_pages'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Missing {$table}; run the additive migration on the backed-up Local database first.");
        }

        DB::transaction(function () use ($reference, $sourceMap, $survey, $mentions): void {
            $sourceIds = [];
            foreach ($reference['Sources'] as $source) {
                $record = CatalogDossierSource::query()->firstOrCreate(['sha256' => $source['sha256']], [
                    'source_code' => $source['source'], 'brand' => $source['brand'], 'catalog_title' => $source['catalog'],
                    'filename' => $source['filename'], 'market' => $source['market'], 'edition' => $source['catalog'],
                    'page_count' => $source['pages'], 'review_state' => 'needs_review',
                ]);
                $sourceIds[$source['source']] = $record->id;
            }
            $referenceByHash = collect($reference['Sources'])->keyBy('sha256');
            foreach ($survey['files'] ?? [] as $file) {
                $matched = $referenceByHash->get($file['sha256']);
                $record = CatalogDossierSource::query()->firstOrCreate(['sha256' => $file['sha256']], [
                    'source_code' => $matched['source'] ?? $file['source_code'] ?? null,
                    'brand' => $matched['brand'] ?? $file['brand'] ?? 'Unknown',
                    'catalog_title' => $matched['catalog'] ?? $file['catalog_title'] ?? null,
                    'filename' => $file['filename'], 'relative_path' => $file['relative_path'] ?? null,
                    'market' => $matched['market'] ?? $file['market'] ?? null,
                    'page_count' => $file['page_count'], 'review_state' => 'needs_review',
                ]);
                if ($matched && blank($record->relative_path)) {
                    $record->update(['relative_path' => $file['relative_path']]);
                }
                $sourceIds[$file['source_code']] = $record->id;
            }

            foreach ($survey['files'] ?? [] as $file) {
                $sourceId = CatalogDossierSource::query()->where('sha256', $file['sha256'])->value('id');
                foreach ($file['pages'] as $page) {
                    $identity = hash('sha256', $file['sha256'] . ':' . $page['pdf_page']);
                    CatalogDossierPage::query()->firstOrCreate(['page_identity' => $identity], [
                        'catalog_dossier_source_id' => $sourceId, 'pdf_page' => $page['pdf_page'],
                        'native_chars' => $page['native_chars'], 'ocr_attempted' => (bool) ($page['ocr_attempted'] ?? false),
                        'candidate_strings' => count($page['model_regions'] ?? []), 'image_count' => $page['image_count'] ?? 0,
                        'page_kind' => $page['page_kind'] ?? 'needs_classification', 'regions_json' => $page['model_regions'] ?? [],
                        'review_state' => 'needs_review',
                    ]);
                }
            }

            foreach (['Specs' => 'spec', 'Features' => 'feature', 'Relations' => 'relation'] as $collection => $kind) {
                foreach ($reference[$collection] as $row) {
                    $source = $sourceMap[$row['source']];
                    $modelRaw = (string) $row['model'];
                    $role = (string) ($row['scope'] ?? 'model');
                    $modelKey = $this->modelKey($source['sha256'], $modelRaw, $role);
                    $model = CatalogDossierModel::query()->firstOrCreate(['model_key' => $modelKey], [
                        'catalog_dossier_source_id' => $sourceIds[$row['source']], 'model_raw' => $modelRaw,
                        'lookup_key' => $this->lookupKey($modelRaw), 'role' => $role,
                        'review_state' => 'needs_review',
                    ]);
                    $statement = $this->statement($kind, $row);
                    $fingerprint = hash('sha256', json_encode([$source['sha256'], $modelKey, $statement], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    CatalogDossierStatement::query()->firstOrCreate(['fingerprint' => $fingerprint], [
                        'catalog_dossier_model_id' => $model->id, 'kind' => $kind, 'field_key' => $statement['field_key'],
                        'label' => $statement['label'] ?? null, 'scope' => $statement['scope'] ?? null,
                        'paired_model' => $statement['paired_model'] ?? null, 'raw_value' => $statement['raw_value'] ?? null,
                        'numeric_value' => $statement['numeric_value'] ?? null, 'minimum_value' => $statement['minimum_value'] ?? null,
                        'maximum_value' => $statement['maximum_value'] ?? null, 'unit' => $statement['unit'] ?? null,
                        'condition_text' => $statement['condition_text'] ?? null, 'detail' => $statement['detail'] ?? null,
                        'feature_state' => $statement['feature_state'] ?? null, 'target_model' => $statement['target_model'] ?? null,
                        'quantity' => $statement['quantity'] ?? null, 'pdf_page' => $statement['pdf_page'],
                        'extraction_method' => 'reference_fixture', 'review_state' => 'needs_review',
                    ]);
                }
            }
            foreach ($mentions as $mention) {
                $source = $sourceMap[$mention['source']];
                $modelRaw = (string) $mention['raw_candidate'];
                $role = 'unresolved_mention';
                $model = CatalogDossierModel::query()->firstOrCreate(['model_key' => $this->modelKey($source['sha256'], $modelRaw, $role)], [
                    'catalog_dossier_source_id' => $sourceIds[$mention['source']], 'model_raw' => $modelRaw,
                    'lookup_key' => $this->lookupKey($modelRaw), 'role' => $role, 'review_state' => 'needs_review',
                ]);
                $statementData = [
                    'kind' => 'mention', 'field_key' => 'unresolved_model_mention', 'label' => 'Chuỗi model cần xác minh',
                    'raw_value' => $modelRaw, 'detail' => 'Method=' . $mention['method'] . '; status=' . $mention['status'],
                    'pdf_page' => (int) $mention['page'],
                ];
                $fingerprint = hash('sha256', json_encode([$source['sha256'], $model->model_key, $statementData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                CatalogDossierStatement::query()->firstOrCreate(['fingerprint' => $fingerprint], [
                    'catalog_dossier_model_id' => $model->id, ...$statementData,
                    'extraction_method' => 'candidate_mention', 'review_state' => 'needs_review',
                ]);
            }
        }, 3);

        $this->info('Review-only evidence ingestion completed; existing Products were not read or changed.');
        return self::SUCCESS;
    }

    private function modelKey(string $sourceHash, string $model, string $role): string
    {
        return hash('sha256', json_encode([$sourceHash, $model, $role], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function lookupKey(string $model): string
    {
        return mb_strtolower((string) preg_replace('/[^\pL\pN]+/u', '', trim($model)));
    }

    private function pageKind(array $page): string
    {
        if (in_array(strtolower((string) $page['ocr_attempted']), ['yes', 'true', '1'], true) || (int) $page['native_chars'] < 100) return 'image_review_required';
        return 'needs_classification';
    }

    private function statement(string $kind, array $row): array
    {
        return match ($kind) {
            'spec' => ['field_key' => $row['metric'], 'label' => $row['metric'], 'scope' => $row['scope'], 'paired_model' => $row['paired_model'] ?: null,
                'raw_value' => $row['raw'], 'numeric_value' => is_numeric($row['value']) ? (string) $row['value'] : null,
                'minimum_value' => is_numeric($row['minimum']) ? (string) $row['minimum'] : null,
                'maximum_value' => is_numeric($row['maximum']) ? (string) $row['maximum'] : null,
                'unit' => $row['unit'] ?: null, 'condition_text' => $row['condition'] ?: null, 'pdf_page' => (int) $row['page']],
            'feature' => ['field_key' => $row['feature'], 'label' => $row['feature'], 'scope' => $row['scope'], 'feature_state' => $row['state'],
                'detail' => $row['detail'] ?: null, 'pdf_page' => (int) $row['page']],
            'relation' => ['field_key' => $row['relation'], 'label' => $row['relation'], 'target_model' => $row['target'],
                'quantity' => is_numeric($row['quantity']) ? (int) $row['quantity'] : null, 'condition_text' => $row['condition'] ?: null,
                'pdf_page' => (int) $row['page']],
        };
    }

    private function readMentions(string $path): array
    {
        $stream = fopen($path, 'rb');
        if (! $stream) throw new RuntimeException('Could not read Model_mentions.csv.');
        $header = fgetcsv($stream);
        if (isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        if ($header !== ['source', 'page', 'brand', 'raw_candidate', 'method', 'status']) throw new RuntimeException('Model_mentions.csv header is invalid.');
        $mentions = [];
        while (($row = fgetcsv($stream)) !== false) {
            if (count($row) !== count($header)) throw new RuntimeException('Malformed row in Model_mentions.csv.');
            $item = array_combine($header, $row);
            if (blank($item['raw_candidate']) || ! ctype_digit($item['page'])) throw new RuntimeException('Invalid unresolved model mention.');
            $mentions[] = $item;
        }
        fclose($stream);
        return $mentions;
    }

    private function countModelIdentities(array $reference, array $sourceMap, array $mentions): int
    {
        $identities = [];
        foreach (array_merge($reference['Specs'], $reference['Features'], $reference['Relations']) as $row) {
            $role = (string) ($row['scope'] ?? 'model');
            $identities[$this->modelKey($sourceMap[$row['source']]['sha256'], $row['model'], $role)] = true;
        }
        foreach ($mentions as $row) {
            $identities[$this->modelKey($sourceMap[$row['source']]['sha256'], $row['raw_candidate'], 'unresolved_mention')] = true;
        }
        return count($identities);
    }
}
