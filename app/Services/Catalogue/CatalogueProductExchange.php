<?php

namespace App\Services\Catalogue;

use App\Models\CatalogDossierBatch;
use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierPage;
use App\Models\CatalogDossierSource;
use App\Models\CatalogDossierStatement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

/** Versioned, additive exchange for catalogue evidence. Never deletes rows. */
class CatalogueProductExchange
{
    public const SCHEMA_VERSION = 1;

    private const COLLECTIONS = ['sources', 'models', 'statements', 'pages'];
    private const ROW_FIELDS = [
        'sources' => ['sha256', 'source_code', 'brand', 'catalog_title', 'filename', 'relative_path', 'market', 'channel', 'edition', 'language', 'page_count', 'review_state'],
        'models' => ['model_key', 'model_raw', 'lookup_key', 'role', 'aliases_json', 'review_state', 'source_sha256'],
        'statements' => ['fingerprint', 'kind', 'field_key', 'label', 'scope', 'paired_model', 'raw_value', 'numeric_value', 'minimum_value', 'maximum_value', 'unit', 'condition_text', 'detail', 'feature_state', 'target_model', 'quantity', 'pdf_page', 'printed_page', 'region_json', 'extraction_method', 'review_state', 'reviewed_at', 'review_reason', 'model_key'],
        'pages' => ['pdf_page', 'page_identity', 'native_chars', 'ocr_attempted', 'candidate_strings', 'image_count', 'page_kind', 'regions_json', 'review_state', 'source_sha256'],
    ];

    public function export(string $format): string
    {
        $format = strtolower($format);
        if (! in_array($format, ['csv', 'xlsx', 'json'], true)) {
            throw new RuntimeException('Định dạng xuất không được hỗ trợ.');
        }
        $data = $this->snapshot();
        $name = 'catalogue-dossier-v1-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $format;
        $path = storage_path('app/private/catalogue-dossier/exports/' . $name);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }

        match ($format) {
            'json' => file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'csv' => $this->writeCsv($path, $data),
            'xlsx' => $this->writeXlsx($path, $data),
            default => throw new RuntimeException('Định dạng xuất không được hỗ trợ.'),
        };

        return $path;
    }

    /** Parse and validate an uploaded dossier without changing catalogue tables. */
    public function preview(string $path, string $format): array
    {
        app(\App\Services\DataTransfer\SpreadsheetFileGuard::class)->assertFile($path, strtolower($format));
        $bytes = filesize($path);
        if ($bytes === false || $bytes > 10 * 1024 * 1024) {
            throw new RuntimeException('Tệp catalogue vượt giới hạn 10 MB.');
        }
        $data = match (strtolower($format)) {
            'json' => $this->readJson($path),
            'csv' => $this->readCsv($path),
            'xlsx' => $this->readXlsx($path),
            default => throw new RuntimeException('Định dạng nhập không được hỗ trợ.'),
        };
        $errors = $this->validate($data);
        $changes = ['insert' => 0, 'unchanged' => 0, 'conflict' => 0];
        if ($errors === []) {
            $current = $this->snapshot();
            $currentByKey = [];
            foreach ($this->rows($current) as [$collection, $key, $row]) {
                $currentByKey[$collection][(string) $row[$key]] = $row;
            }
            foreach ($this->rows($data) as [$collection, $key, $row]) {
                $existing = $currentByKey[$collection][(string) $row[$key]] ?? null;
                if (! $existing) {
                    $changes['insert']++;
                } elseif ($this->canonical($existing) === $this->canonical($row)) {
                    $changes['unchanged']++;
                } else {
                    $changes['conflict']++;
                    $errors[] = "Xung đột {$collection} khóa {$row[$key]}: dữ liệu hiện có khác tệp.";
                }
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'checksum' => hash_file('sha256', $path),
            'database_digest' => $this->databaseDigest(),
            'counts' => array_combine(self::COLLECTIONS, array_map(fn (string $name) => count($data[$name] ?? []), self::COLLECTIONS)),
            'changes' => $changes,
            'errors' => array_slice($errors, 0, 100),
            'valid' => $errors === [],
            'sample_models' => array_slice($data['models'] ?? [], 0, 10),
        ];
    }

    /** Commit a previously previewed upload only if the dossier tables have not changed. */
    public function commit(string $path, string $format, string $expectedDigest, string $expectedChecksum, ?int $actorId = null): CatalogDossierBatch
    {
        $preview = $this->preview($path, $format);
        if (! hash_equals($expectedChecksum, $preview['checksum'])) {
            throw new RuntimeException('Tệp đã thay đổi sau preview. Hãy tải lên và xem trước lại.');
        }
        if (! $preview['valid']) {
            throw new RuntimeException('Không thể nhập: tệp có lỗi hoặc xung đột.');
        }
        if (! hash_equals($expectedDigest, $preview['database_digest'])) {
            throw new RuntimeException('Dữ liệu catalogue đã đổi sau bước xem trước. Hãy tải lại tệp để tạo preview mới.');
        }

        $storedPath = 'private/catalogue-dossier/imports/' . bin2hex(random_bytes(16)) . '-' . basename($path);
        if (! Storage::disk('local')->put($storedPath, file_get_contents($path))) {
            throw new RuntimeException('Không lưu được bản tệp nhập private.');
        }
        $path = Storage::disk('local')->path($storedPath);
        if (! hash_equals($expectedChecksum, hash_file('sha256', $path))) {
            throw new RuntimeException('Tệp thay đổi trong lúc lưu; cần tạo preview mới.');
        }
        $batch = CatalogDossierBatch::query()->create([
            'format' => strtolower($format), 'file_sha256' => $preview['checksum'],
            'private_path' => $storedPath, 'status' => 'preview',
            'database_digest' => $expectedDigest, 'preview_json' => $preview,
            'created_by' => $actorId,
        ]);

        try {
            DB::transaction(function () use ($path, $format, $batch, $expectedDigest): void {
                // Lock the singleton migration ledger row even when the dossier is empty.
                DB::table('migrations')->where('migration', '2026_12_02_000001_create_catalog_dossier_tables')->lockForUpdate()->first();
                if (! hash_equals($expectedDigest, $this->databaseDigest())) {
                    throw new RuntimeException('Dữ liệu catalogue đã thay đổi; batch bị hủy an toàn.');
                }
                $data = match (strtolower($format)) {
                    'json' => $this->readJson($path), 'csv' => $this->readCsv($path), 'xlsx' => $this->readXlsx($path),
                };
                $errors = $this->validate($data);
                if ($errors !== []) {
                    throw new RuntimeException('Tệp không vượt qua kiểm tra toàn vẹn.');
                }
                $recheck = $this->preview($path, $format);
                if (! $recheck['valid']) {
                    throw new RuntimeException('Có xung đột xuất hiện sau preview; lô đã bị hủy.');
                }
                $this->insertRows($data);
                $batch->update(['status' => 'completed', 'finished_at' => now()]);
            }, 3);
        } catch (Throwable $exception) {
            $batch->update(['status' => 'failed', 'errors_json' => ['CATALOGUE_IMPORT_ROLLED_BACK'], 'finished_at' => now()]);
            throw $exception;
        }

        return $batch->refresh();
    }

    public function snapshot(): array
    {
        $result = ['schema_version' => self::SCHEMA_VERSION, 'contract' => 'catalogue-product-dossier'];
        foreach (self::COLLECTIONS as $collection) {
            $model = match ($collection) {
                'sources' => CatalogDossierSource::class,
                'models' => CatalogDossierModel::class,
                'statements' => CatalogDossierStatement::class,
                'pages' => CatalogDossierPage::class,
            };
            $query = $model::query()->with(match ($collection) {
                'models', 'pages' => ['source'],
                'statements' => ['model'],
                default => [],
            });
            $result[$collection] = $query->orderBy('id')->get()->map(function (Model $row) use ($collection): array {
                $attributes = $row->getAttributes();
                unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
                if ($collection === 'models') {
                    $attributes['source_sha256'] = $row->source?->sha256;
                    unset($attributes['catalog_dossier_source_id']);
                    unset($attributes['product_id']);
                }
                if ($collection === 'statements') {
                    $attributes['model_key'] = $row->model?->model_key;
                    unset($attributes['catalog_dossier_model_id']);
                    unset($attributes['reviewed_by']);
                }
                if ($collection === 'pages') {
                    $attributes['source_sha256'] = $row->source?->sha256;
                    unset($attributes['catalog_dossier_source_id']);
                }
                foreach ($attributes as $key => $value) {
                    if (is_string($value) && in_array($key, ['aliases_json', 'region_json', 'regions_json'], true)) {
                        $attributes[$key] = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                    }
                }
                return $attributes;
            })->all();
        }
        $result['content_sha256'] = $this->contentDigest($result);
        return $result;
    }

    public function databaseDigest(): string
    {
        return hash('sha256', json_encode($this->snapshot(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function writeCsv(string $path, array $data): void
    {
        $stream = fopen($path, 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['record_type', 'payload_json']);
        fputcsv($stream, ['manifest', json_encode(['schema_version' => self::SCHEMA_VERSION, 'contract' => $data['contract'], 'content_sha256' => $data['content_sha256']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        foreach (self::COLLECTIONS as $type) {
            foreach ($data[$type] as $row) {
                fputcsv($stream, [$type, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            }
        }
        fclose($stream);
    }

    private function readCsv(string $path): array
    {
        $stream = fopen($path, 'rb');
        $header = fgetcsv($stream);
        if ($header && isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        if ($header !== ['record_type', 'payload_json']) throw new RuntimeException('CSV phải có đúng header record_type,payload_json.');
        $data = ['schema_version' => 0, 'contract' => null, 'content_sha256' => null, ...array_fill_keys(self::COLLECTIONS, [])];
        while (($line = fgetcsv($stream)) !== false) {
            if (($line[0] ?? null) === 'manifest' && count($line) === 2) {
                $manifest = json_decode($line[1], true, 512, JSON_THROW_ON_ERROR);
                $data['schema_version'] = $manifest['schema_version'] ?? 0;
                $data['contract'] = $manifest['contract'] ?? null;
                $data['content_sha256'] = $manifest['content_sha256'] ?? null;
                continue;
            }
            if (count($line) !== 2 || ! in_array($line[0], self::COLLECTIONS, true)) throw new RuntimeException('CSV có dòng sai loại bản ghi.');
            $row = json_decode($line[1], true, 512, JSON_THROW_ON_ERROR);
            $data[$line[0]][] = $row;
        }
        if (($data['contract'] ?? null) !== 'catalogue-product-dossier') throw new RuntimeException('CSV thiếu manifest contract hợp lệ.');
        fclose($stream);
        return $data;
    }

    private function writeXlsx(string $path, array $data): void
    {
        $book = new Spreadsheet();
        $book->getProperties()->setTitle('Catalogue dossier v1')->setDescription('Private review evidence; not an automatic Product import.');
        foreach (self::COLLECTIONS as $index => $type) {
            $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle(ucfirst($type));
            $sheet->fromArray(['payload_json'], null, 'A1');
            $rowNumber = 2;
            foreach ($data[$type] as $row) {
                $sheet->setCellValueExplicit('A' . $rowNumber++, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $sheet->freezePane('A2');
        }
        $meta = $book->createSheet();
        $meta->setTitle('Manifest');
        $meta->fromArray([['schema_version', self::SCHEMA_VERSION], ['contract', $data['contract']], ['content_sha256', $data['content_sha256']], ['checksum_scope', 'canonical records excluding this manifest checksum']]);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private function readXlsx(string $path): array
    {
        $book = IOFactory::load($path);
        $expectedSheets = ['Sources', 'Models', 'Statements', 'Pages', 'Manifest'];
        $actualSheets = $book->getSheetNames();
        sort($expectedSheets);
        sort($actualSheets);
        if ($actualSheets !== $expectedSheets) throw new RuntimeException('XLSX có sheet thiếu hoặc ngoài hợp đồng.');
        $manifest = $book->getSheetByName('Manifest');
        if (! $manifest || $manifest->getCell('A1')->getValue() !== 'schema_version' || $manifest->getCell('A2')->getValue() !== 'contract') {
            throw new RuntimeException('XLSX thiếu manifest hợp lệ.');
        }
        foreach ($manifest->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                    throw new RuntimeException('Manifest XLSX chứa công thức.');
                }
            }
        }
        $data = ['schema_version' => (int) $manifest->getCell('B1')->getValue(), 'contract' => $manifest->getCell('B2')->getValue(), 'content_sha256' => $manifest->getCell('B3')->getValue(), ...array_fill_keys(self::COLLECTIONS, [])];
        foreach (self::COLLECTIONS as $type) {
            $sheet = $book->getSheetByName(ucfirst($type));
            if (! $sheet || $sheet->getCell('A1')->getValue() !== 'payload_json') throw new RuntimeException('XLSX thiếu sheet hoặc header ' . $type . '.');
            if ($sheet->getHighestDataColumn() !== 'A') throw new RuntimeException('XLSX có cột ngoài hợp đồng ở sheet ' . ucfirst($type) . '.');
            if ($sheet->getHighestDataRow() < 2) continue;
            foreach ($sheet->getRowIterator(2) as $row) {
                $cell = $sheet->getCell('A' . $row->getRowIndex());
                if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) throw new RuntimeException('Tệp XLSX chứa công thức ngoài hợp đồng.');
                $value = $cell->getValue();
                if ($value !== null && $value !== '') $data[$type][] = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        $book->disconnectWorksheets();
        return $data;
    }

    private function readJson(string $path): array
    {
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) throw new RuntimeException('JSON root phải là object.');
        return $data;
    }

    private function validate(array $data): array
    {
        $errors = [];
        $expectedKeys = array_merge(['schema_version', 'contract', 'content_sha256'], self::COLLECTIONS);
        $actualKeys = array_keys($data);
        sort($expectedKeys);
        sort($actualKeys);
        if ($actualKeys !== $expectedKeys) $errors[] = 'Tệp có trường root thiếu hoặc ngoài hợp đồng.';
        if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION) $errors[] = 'schema_version không hỗ trợ.';
        if (($data['contract'] ?? 'catalogue-product-dossier') !== 'catalogue-product-dossier') $errors[] = 'contract không đúng.';
        foreach (self::COLLECTIONS as $type) if (! isset($data[$type]) || ! is_array($data[$type])) $errors[] = "Thiếu danh sách {$type}.";
        if ($errors !== []) return $errors;
        foreach (self::COLLECTIONS as $type) {
            if (! array_is_list($data[$type]) || count($data[$type]) > 25000) {
                return ["Danh sách {$type} không hợp lệ hoặc vượt 25.000 dòng."];
            }
            foreach ($data[$type] as $index => $row) {
                if (! is_array($row) || array_is_list($row)) {
                    return ["{$type} dòng " . ($index + 1) . ': cần object bản ghi.'];
                }
            }
        }
        $expectedContentDigest = $data['content_sha256'] ?? null;
        if (! preg_match('/^[a-f0-9]{64}$/', (string) $expectedContentDigest) || ! hash_equals($expectedContentDigest, $this->contentDigest($data))) {
            $errors[] = 'Checksum nội dung catalogue không khớp.';
            return $errors;
        }
        $sourceHashes = [];
        $seen = ['sources' => [], 'models' => [], 'statements' => [], 'pages' => []];
        foreach ($data['sources'] as $row) {
            if (array_diff(array_keys($row), self::ROW_FIELDS['sources']) !== []) $errors[] = 'Nguồn có trường ngoài hợp đồng.';
            if (! preg_match('/^[a-f0-9]{64}$/', (string) ($row['sha256'] ?? ''))) $errors[] = 'Nguồn có SHA-256 không hợp lệ.';
            if (isset($seen['sources'][$row['sha256'] ?? ''])) $errors[] = 'Gói có SHA-256 nguồn trùng lặp.';
            $seen['sources'][$row['sha256'] ?? ''] = true;
            if (! isset($row['brand'], $row['filename'], $row['page_count'])) $errors[] = 'Nguồn thiếu brand, filename hoặc page_count.';
            $sourceHashes[$row['sha256'] ?? ''] = true;
        }
        $modelKeys = [];
        foreach ($data['models'] as $row) {
            if (array_diff(array_keys($row), self::ROW_FIELDS['models']) !== []) $errors[] = 'Model có trường ngoài hợp đồng.';
            if (! preg_match('/^[a-f0-9]{64}$/', (string) ($row['model_key'] ?? ''))) $errors[] = 'Model có model_key không hợp lệ.';
            if (isset($seen['models'][$row['model_key'] ?? ''])) $errors[] = 'Gói có model_key trùng lặp.';
            $seen['models'][$row['model_key'] ?? ''] = true;
            if (! isset($sourceHashes[$row['source_sha256'] ?? ''])) $errors[] = 'Model tham chiếu nguồn không có trong gói.';
            if (! isset($row['model_raw'], $row['lookup_key'], $row['role'], $row['review_state'])) $errors[] = 'Model thiếu trường định danh hoặc trạng thái.';
            $modelKeys[$row['model_key'] ?? ''] = true;
        }
        foreach ($data['statements'] as $row) {
            if (array_diff(array_keys($row), self::ROW_FIELDS['statements']) !== []) $errors[] = 'Statement có trường ngoài hợp đồng.';
            if (! isset($modelKeys[$row['model_key'] ?? ''])) $errors[] = 'Statement tham chiếu model không có trong gói.';
            if (! preg_match('/^[a-f0-9]{64}$/', (string) ($row['fingerprint'] ?? ''))) $errors[] = 'Statement fingerprint không hợp lệ.';
            if (isset($seen['statements'][$row['fingerprint'] ?? ''])) $errors[] = 'Gói có fingerprint statement trùng lặp.';
            $seen['statements'][$row['fingerprint'] ?? ''] = true;
            if (! isset($row['kind'], $row['field_key'], $row['pdf_page'], $row['review_state'])) $errors[] = 'Statement thiếu trường bắt buộc.';
        }
        foreach ($data['pages'] as $row) {
            if (array_diff(array_keys($row), self::ROW_FIELDS['pages']) !== []) $errors[] = 'Trang có trường ngoài hợp đồng.';
            if (! isset($sourceHashes[$row['source_sha256'] ?? ''])) $errors[] = 'Trang tham chiếu nguồn không có trong gói.';
            $identity = hash('sha256', (string) ($row['source_sha256'] ?? '') . ':' . (string) ($row['pdf_page'] ?? ''));
            if (! hash_equals($identity, (string) ($row['page_identity'] ?? ''))) $errors[] = 'Trang có page_identity không khớp nguồn/trang.';
            if (isset($seen['pages'][$identity])) $errors[] = 'Gói có trang nguồn bị trùng lặp.';
            $seen['pages'][$identity] = true;
        }
        return array_values(array_unique($errors));
    }

    private function rows(array $data): iterable
    {
        foreach ($data['sources'] as $row) yield ['sources', 'sha256', $row];
        foreach ($data['models'] as $row) yield ['models', 'model_key', $row];
        foreach ($data['statements'] as $row) yield ['statements', 'fingerprint', $row];
        foreach ($data['pages'] as $row) yield ['pages', 'page_identity', $row];
    }

    private function insertRows(array $data): void
    {
        $sourceIds = [];
        foreach ($data['sources'] as $row) {
            $row['review_state'] = 'needs_review';
            $source = CatalogDossierSource::query()->firstOrCreate(['sha256' => $row['sha256']], $row);
            $sourceIds[$row['sha256']] = $source->id;
        }
        $modelIds = [];
        foreach ($data['models'] as $row) {
            $row['review_state'] = 'needs_review';
            $sourceHash = $row['source_sha256']; unset($row['source_sha256']);
            $row['catalog_dossier_source_id'] = $sourceIds[$sourceHash];
            $row['product_id'] = null;
            $model = CatalogDossierModel::query()->firstOrCreate(['model_key' => $row['model_key']], $row);
            $modelIds[$model->model_key] = $model->id;
        }
        foreach ($data['statements'] as $row) {
            $row['review_state'] = 'needs_review';
            $row['reviewed_by'] = null;
            $row['reviewed_at'] = null;
            $row['review_reason'] = null;
            $modelKey = $row['model_key']; unset($row['model_key']);
            $row['catalog_dossier_model_id'] = $modelIds[$modelKey];
            CatalogDossierStatement::query()->firstOrCreate(['fingerprint' => $row['fingerprint']], $row);
        }
        foreach ($data['pages'] as $row) {
            $row['review_state'] = 'needs_review';
            $sourceHash = $row['source_sha256']; unset($row['source_sha256']);
            $row['catalog_dossier_source_id'] = $sourceIds[$sourceHash];
            $row['page_identity'] = hash('sha256', $sourceHash . ':' . $row['pdf_page']);
            CatalogDossierPage::query()->firstOrCreate(['page_identity' => $row['page_identity']], $row);
        }
    }

    private function canonical(array $attributes): string
    {
        unset(
            $attributes['id'], $attributes['created_at'], $attributes['updated_at'],
            $attributes['review_state'], $attributes['reviewed_at'], $attributes['review_reason'],
            $attributes['product_id'], $attributes['relative_path'],
        );
        ksort($attributes);
        return json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function contentDigest(array $data): string
    {
        unset($data['content_sha256']);
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
