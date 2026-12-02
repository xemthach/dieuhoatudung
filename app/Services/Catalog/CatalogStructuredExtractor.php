<?php

namespace App\Services\Catalog;

use App\Enums\CatalogSectionType;
use App\Models\CatalogModel;
use App\Models\CatalogModelField;
use App\Models\CatalogSource;
use App\Models\Brand;
use App\Services\HVAC\HVACTechnicalNormalizer;
use App\Support\Spreadsheet\SpreadsheetLoader;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CatalogStructuredExtractor
{
    private const MODEL_KEYS = ['model', 'model_code', 'model_indoor', 'model_outdoor', 'sku', 'ma_model'];

    public function __construct(private readonly HVACTechnicalNormalizer $normalizer) {}

    /** Parse a stable file snapshot into exactly the payload used by ingestion and repair. */
    public function inspectFile(array $fileMeta): array
    {
        $path = (string) $fileMeta['path'];
        $ext = strtolower((string) ($fileMeta['extension'] ?? pathinfo($path, PATHINFO_EXTENSION)));
        if (! is_file($path) || ! is_readable($path)) {
            throw new \InvalidArgumentException('CATALOG_SOURCE_FILE_UNREADABLE');
        }
        if (! in_array($ext, ['json', 'csv', 'xlsx', 'xls'], true)) {
            throw new \InvalidArgumentException('CATALOG_SOURCE_FORMAT_UNSUPPORTED');
        }
        $before = hash_file('sha256', $path);
        if (! $before) throw new \InvalidArgumentException('CATALOG_SOURCE_FILE_UNREADABLE');
        $rows = match ($ext) {
            'json' => $this->readJsonRows($path),
            'csv' => $this->readCsvRows($path),
            default => $this->readSpreadsheetRows($path),
        };
        $models = [];
        foreach ($rows as $index => $row) {
            $identity = $this->extractIdentity($row);
            if ($identity['model'] === '' && $identity['sku'] === '') continue;
            $section = $this->sectionType($row['section_type'] ?? $row['source_section'] ?? $fileMeta['section_type'] ?? null);
            $fields = $this->extractFieldPayloads($row, $path, $index + 2, $section);
            if ($fields === []) continue;
            if ($this->normalizer->normalizeModel($identity['model']) === ''
                && $this->normalizer->normalizeSku($identity['sku']) === '') {
                throw new \InvalidArgumentException('CATALOG_MODEL_IDENTITY_EMPTY');
            }
            $models[] = [
                'attributes' => [
                    'model' => $identity['model'] ?: null,
                    'sku' => $identity['sku'] ?: null,
                    'normalized_model' => $this->normalizer->normalizeModel($identity['model']),
                    'normalized_sku' => $this->normalizer->normalizeSku($identity['sku']),
                    'technical_data_json' => collect($fields)->mapWithKeys(fn ($field) => [$field['field_key'] => $field['field_value']])->all(),
                    'source_page' => null,
                    'section_type' => $section->value,
                    'confidence_score' => '0.95',
                    'import_status' => 'parsed',
                    'verification_status' => $section->isTechnicalAuthority() ? 'pending_verification' : 'not_technical',
                    'verified_at' => null,
                ],
                'fields' => array_map(static fn ($field) => array_merge($field, [
                    'source_page' => null, 'extraction_method' => 'structured_row',
                    'confidence_score' => '0.95', 'verified_at' => null,
                ]), $fields),
            ];
        }
        clearstatcache(true, $path);
        if (! hash_equals($before, hash_file('sha256', $path) ?: '')) {
            throw new \InvalidArgumentException('CATALOG_SOURCE_CONTENT_CHANGED');
        }
        return ['sha256' => $before, 'models' => $models, 'extension' => $ext];
    }

    public function extractFile(array $fileMeta, bool $persist = false): array
    {
        $path = (string) $fileMeta['path'];
        $ext = strtolower((string) ($fileMeta['extension'] ?? pathinfo($path, PATHINFO_EXTENSION)));
        if (! in_array($ext, ['json', 'csv', 'xlsx', 'xls'], true)) {
            return ['source' => null, 'models' => 0, 'fields' => 0, 'status' => 'skipped', 'reason' => 'unsupported_extension'];
        }
        $inspection = $this->inspectFile($fileMeta);
        $summary = [
            'source' => null, 'models' => count($inspection['models']),
            'fields' => array_sum(array_map(fn ($model) => count($model['fields']), $inspection['models'])),
            'status' => $inspection['models'] === [] ? 'skipped' : 'ok',
        ];
        if (! $persist || $inspection['models'] === []) return $summary;

        return \Illuminate\Support\Facades\Cache::lock('catalog-ingest:'.hash('sha256', $path), 120)->block(10,
            fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($path, $fileMeta, $inspection, $summary): array {
                $sources = CatalogSource::query()->where('uploaded_file', $path)->lockForUpdate()->get();
                if ($sources->count() > 1) throw new \InvalidArgumentException('CATALOG_SOURCE_PATH_AMBIGUOUS');
                $source = $sources->first();
                if ($source && blank($source->source_sha256)) {
                    throw new \InvalidArgumentException('CATALOG_SOURCE_HASH_MISSING: verify the existing source with catalog:verify-source-identity first.');
                }
                if ($source && ! hash_equals((string) $source->source_sha256, $inspection['sha256'])) {
                    throw new \InvalidArgumentException('CATALOG_SOURCE_CONTENT_CHANGED');
                }
                if (! $source) {
                    $source = CatalogSource::create([
                        'uploaded_file' => $path, 'source_name' => basename($path),
                        'source_type' => $inspection['extension'], 'source_sha256' => $inspection['sha256'],
                        'section_type' => $this->sectionType($fileMeta['section_type'] ?? null)->value,
                        'authority' => $fileMeta['authority'] ?? null,
                        'source_status' => $fileMeta['source_status'] ?? 'unverified',
                        'version' => date('Y-m-d'),
                        'brand_id' => $this->resolveBrandId((string) ($fileMeta['brand'] ?? 'unknown')),
                        'parsed_status' => 'parsed', 'imported_status' => 'pending',
                    ]);
                }
                $identity = app(CatalogModelIdentity::class);
                foreach ($inspection['models'] as $candidate) {
                    $expected = $this->candidateModel($source->id, $candidate);
                    $attributes = $candidate['attributes'];
                    $matches = $source->models()->where(function ($query) use ($attributes): void {
                        foreach (['normalized_model', 'normalized_sku'] as $key) {
                            if (filled($attributes[$key])) $query->orWhere($key, $attributes[$key]);
                        }
                    })->with('fields')->get();
                    if ($matches->isNotEmpty()) {
                        $representative = $identity->representative($matches);
                        if (! $identity->matchesIngestion($representative, $expected)) {
                            throw new \InvalidArgumentException('CATALOG_MODEL_CONFLICT: existing evidence differs from ingestion payload.');
                        }
                        continue;
                    }
                    $model = $source->models()->create($attributes);
                    $model->fields()->createMany($candidate['fields']);
                }
                clearstatcache(true, $path);
                if (! hash_equals($inspection['sha256'], hash_file('sha256', $path) ?: '')) {
                    throw new \InvalidArgumentException('CATALOG_SOURCE_CONTENT_CHANGED');
                }
                return array_replace($summary, ['source' => $source]);
            }));
    }

    public function candidateModel(int $sourceId, array $candidate): CatalogModel
    {
        $model = new CatalogModel(array_merge(['catalog_source_id' => $sourceId], $candidate['attributes']));
        $model->setRelation('fields', new \Illuminate\Database\Eloquent\Collection(
            array_map(fn ($field) => new CatalogModelField($field), $candidate['fields']),
        ));
        return $model;
    }

    private function resolveBrandId(string $brand): ?int
    {
        $brand = Str::lower(trim($brand));
        if ($brand === '' || $brand === 'unknown') {
            return null;
        }

        $record = Brand::query()
            ->where('slug', $brand)
            ->orWhereRaw('LOWER(name) = ?', [$brand])
            ->first();

        return $record?->id;
    }

    private function extractIdentity(array $row): array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[Str::of(Str::ascii((string) $key))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString()] = is_scalar($value) ? trim((string) $value) : '';
        }

        $model = '';
        $sku = '';
        foreach (self::MODEL_KEYS as $key) {
            if ($model === '' && ! empty($normalized[$key] ?? null)) {
                $model = (string) $normalized[$key];
            }
            if ($sku === '' && in_array($key, ['sku', 'model_code'], true) && ! empty($normalized[$key] ?? null)) {
                $sku = (string) $normalized[$key];
            }
        }

        if ($sku === '' && $model !== '') {
            $sku = str_replace('/', '-', $model);
        }

        return ['model' => $model, 'sku' => $sku];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function extractFieldPayloads(array $row, string $path, int $rowNumber, CatalogSectionType $section): array
    {
        $payloads = [];

        foreach ($row as $key => $value) {
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }

            $normalizedKey = $this->normalizer->normalizeFieldKey((string) $key);
            if ($normalizedKey === '' || in_array($normalizedKey, [
                'name', 'slug', 'model', 'model_code', 'sku', 'brand', 'category',
                'section_type', 'source_section', 'source_page', 'source_table_title',
                'source_row_label', 'source_column_model', 'authority', 'source_status',
            ], true)) {
                continue;
            }

            $normalized = $this->normalizer->normalizeValue($value, $normalizedKey, inferUnit: false);
            $payloads[] = [
                'field_key' => $normalizedKey,
                'field_label' => (string) $key,
                'field_value' => trim((string) $value),
                'normalized_value' => $normalized['value'],
                'unit' => $normalized['unit'] ?: null,
                'source_text' => sprintf('file=%s;row=%d;col=%s;value=%s', $path, $rowNumber, (string) $key, trim((string) $value)),
                'source_section' => $section->value,
                'source_table_title' => isset($row['source_table_title']) ? (string) $row['source_table_title'] : null,
                'source_row_label' => isset($row['source_row_label']) ? (string) $row['source_row_label'] : (string) $key,
                'source_column_model' => isset($row['source_column_model']) ? (string) $row['source_column_model'] : null,
                'verification_status' => $section->isTechnicalAuthority() ? 'pending_verification' : 'not_technical',
                'confidence_score' => 0.95,
            ];
        }

        return $payloads;
    }

    private function sectionType(mixed $value): CatalogSectionType
    {
        $normalized = strtolower(trim((string) $value));

        return CatalogSectionType::tryFrom($normalized) ?? CatalogSectionType::UNKNOWN;
    }

    /**
     * @return Collection<int,array<string,mixed>>
     */
    private function readJsonRows(string $path): Collection
    {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return collect();
        }

        if (isset($decoded[0]) && is_array($decoded[0])) {
            return collect($decoded)->filter(fn ($row) => is_array($row))->values();
        }

        if (array_is_list($decoded)) {
            return collect();
        }

        return collect([$decoded]);
    }

    /**
     * @return Collection<int,array<string,mixed>>
     */
    private function readCsvRows(string $path): Collection
    {
        $rows = [];
        $handle = fopen($path, 'rb');
        if (! $handle) {
            return collect();
        }

        $headers = null;
        while (($data = fgetcsv($handle)) !== false) {
            if ($headers === null) {
                $headers = array_map(fn ($h) => trim((string) $h), $data);
                continue;
            }

            if ($headers === [] || $data === []) {
                continue;
            }

            $rows[] = array_combine($headers, array_pad($data, count($headers), null)) ?: [];
        }

        fclose($handle);

        return collect($rows)->filter(fn ($row) => is_array($row) && $row !== [])->values();
    }

    /**
     * @return Collection<int,array<string,mixed>>
     */
    private function readSpreadsheetRows(string $path): Collection
    {
        try {
            $sheet = SpreadsheetLoader::load($path)->getActiveSheet();
        } catch (\Throwable) {
            return collect();
        }

        $rows = $sheet->toArray(null, true, true, true);
        if ($rows === []) {
            return collect();
        }

        $headerRow = array_shift($rows);
        if (! is_array($headerRow)) {
            return collect();
        }

        $headers = [];
        foreach ($headerRow as $column => $headerValue) {
            $headers[$column] = trim((string) $headerValue);
        }

        return collect($rows)
            ->map(function ($row) use ($headers): array {
                $item = [];
                foreach ($headers as $column => $header) {
                    if ($header === '') {
                        continue;
                    }

                    $item[$header] = $row[$column] ?? null;
                }

                return $item;
            })
            ->filter(fn (array $row): bool => collect($row)->filter(fn ($v) => ! is_null($v) && trim((string) $v) !== '')->isNotEmpty())
            ->values();
    }
}
