<?php

namespace App\Services\DataTransfer;

use App\Models\DataExportJob;
use App\Models\Product;
use App\Support\EncodingGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DataExportService
{
    /**
     * Create an export job and process it.
     */
    public function export(
        string $module,
        string $fileType,
        array $fieldGroups = [],
        array $filters = [],
        array $selectedIds = [],
        string $scope = 'all',
        ?int $userId = null,
        string $intent = 'auto',
    ): DataExportJob {
        if ($module === 'dealer' && ! in_array($fileType, ['csv', 'xlsx', 'json'], true)) {
            throw new \InvalidArgumentException('Dealer chỉ hỗ trợ CSV, XLSX và JSON.');
        }
        $scope = $this->normalizeScope($scope);
        $selectedIds = $this->normalizeIds($selectedIds);
        if (! in_array($intent, ['normal', 'auto', 'system_backup', 'product_transfer', 'business_edit'], true)) {
            throw new \InvalidArgumentException('Unsupported export intent.');
        }
        foreach (array_keys($filters) as $field) {
            if (! in_array($field, ModuleRegistry::allFields($module), true)) {
                throw new \InvalidArgumentException('Unknown export filter field.');
            }
        }
        $governance = app(ImportGovernanceService::class);
        if ($intent === 'product_transfer' && ! $governance->enabled('product_transfer.enabled')) {
            throw new \RuntimeException('PRODUCT_TRANSFER is disabled by Import Governance.');
        }
        if ($intent === 'system_backup' && ! $this->isProductSystemRestoreExport($module, $fileType, $scope, $fieldGroups, $filters, $selectedIds)) {
            throw new \InvalidArgumentException('System Backup requires the complete unfiltered Product XLSX population.');
        }

        $job = DataExportJob::create([
            'module' => $module,
            'file_type' => $fileType,
            'field_groups_json' => $fieldGroups ?: null,
            'filters_json' => $filters ?: null,
            'selected_ids_json' => $selectedIds ?: null,
            'status' => 'pending',
            'created_by' => $userId ?? auth()->id(),
        ]);

        try {
            $job->update(['status' => 'processing', 'started_at' => now()]);

            $systemRestoreExport = $intent === 'system_backup' || ($intent === 'auto' && $this->isProductSystemRestoreExport(
                $module,
                $fileType,
                $scope,
                $fieldGroups,
                $filters,
                $selectedIds,
            ));
            $productTransfer = $intent === 'product_transfer' && $module === 'product' && $fileType === 'xlsx';
            if ($intent === 'product_transfer' && ! $productTransfer) {
                throw new \InvalidArgumentException('PRODUCT_TRANSFER is available only for Product XLSX exports.');
            }

            $fields = $this->resolveFields($module, $fieldGroups);
            if ($systemRestoreExport) {
                $fields = ProductSystemRestoreContract::fields();
            }
            $query = $this->buildQuery($module, $filters, $selectedIds, $scope);
            if ($systemRestoreExport) {
                $data = $query->withTrashed()->select($fields)->orderBy('id')->get()->map(
                    fn (Product $product): array => collect($fields)->mapWithKeys(fn (string $field): array => [
                        $field => json_encode($product->getRawOriginal($field), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    ])->all(),
                );
            } elseif ($intent === 'business_edit') {
                if ($module !== 'product' || ! in_array($fileType, ['xlsx', 'csv'], true)) {
                    throw new \InvalidArgumentException('File nghiệp vụ chỉ hỗ trợ Product CSV/XLSX.');
                }
                $fields = ProductDataImportContract::fields();
                $data = $query->with(['brand' => fn ($query) => $query->withTrashed(), 'category' => fn ($query) => $query->withTrashed()])->orderBy('id')->get()->map(function ($product) use ($fields): array {
                    $row = [];
                    foreach ($fields as $field) {
                        $row[$field] = match ($field) {
                            'brand_slug' => $product->brand?->slug ?? '', 'category_slug' => $product->category?->slug ?? '',
                            default => $product->getRawOriginal($field),
                        };
                    }

                    return $row;
                });
            } elseif ($productTransfer) {
                $fields = ProductTransferContract::fields();
                $data = $this->fetchProductTransferData($query);
            } else {
                $data = $this->fetchData($query, $fields, $module);
            }

            $fileName = $this->generateFileName($module, $fileType, $scope, $data->count());
            $filePath = $this->writeFile($data, $fields, $fileType, $fileName, $module, $systemRestoreExport, $productTransfer, $scope, $job->id);

            $job->update([
                'status' => 'completed',
                'file_path' => $filePath,
                'file_name' => $fileName,
                'total_rows' => $data->count(),
                'format_context_json' => [
                    'intent' => $systemRestoreExport ? 'system_backup' : $intent,
                    'scope' => $scope,
                    'sha256' => hash_file('sha256', Storage::disk('local')->path($filePath)) ?: throw new \RuntimeException('Cannot read export checksum.'),
                ],
                'finished_at' => now(),
                'expires_at' => now()->addDays((int) setting('import_export.keep_files_days', 30)),
            ]);
        } catch (\Throwable $e) {
            $job->update([
                'status' => 'failed',
                'finished_at' => now(),
            ]);
            throw $e;
        }

        return $job;
    }

    private function fetchProductTransferData(Builder $query): Collection
    {
        return $query->with([
            'brand:id,slug', 'category:id,slug', 'catalogSource.brand', 'catalogSource.category', 'catalogModel',
        ])->select(ProductSystemRestoreContract::fields(1))->orderBy('id')->get()
            ->map(function ($product): array {
                $row = [];
                foreach (ProductSystemRestoreContract::fields(1) as $field) {
                    $value = $product->getAttribute($field);
                    if (is_array($value)) {
                        $value = EncodingGuard::jsonEncode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                    if ($value instanceof \BackedEnum) {
                        $value = $value->value;
                    }
                    $row[$field] = $value;
                }

                return array_merge($row, [
                    'source_brand_id' => $product->brand_id, 'brand_slug' => $product->brand?->slug,
                    'source_category_id' => $product->product_category_id, 'category_slug' => $product->category?->slug,
                    'source_catalog_source_id' => $product->catalog_source_id, 'source_catalog_model_id' => $product->catalog_model_id,
                ], app(ProductTransferCatalogReferences::class)->export($product));
            });
    }

    /**
     * Resolve which fields to export based on selected groups.
     */
    protected function resolveFields(string $module, array $fieldGroups): array
    {
        if (empty($fieldGroups)) {
            return ModuleRegistry::allFields($module);
        }

        return ModuleRegistry::fieldsForGroups($module, $fieldGroups);
    }

    /**
     * A Product System Restore represents the complete, unfiltered Product
     * population. The export UI submits every group for "all fields", while
     * callers that omit grouping submit an empty list; both have the same
     * semantic intent.
     */
    private function isProductSystemRestoreExport(
        string $module,
        string $fileType,
        string $scope,
        array $fieldGroups,
        array $filters,
        array $selectedIds,
    ): bool {
        if ($module !== 'product' || $fileType !== 'xlsx' || $scope !== 'all' || $selectedIds !== []) {
            return false;
        }

        // Keep this aligned with buildQuery(): null and blank filter values do
        // not constrain the query. An empty array is intentionally effective
        // there, so it cannot be treated as a full-population restore export.
        foreach ($filters as $value) {
            if ($value !== null && $value !== '') {
                return false;
            }
        }

        if ($fieldGroups === []) {
            return true;
        }

        $submittedGroups = array_values(array_map('strval', $fieldGroups));
        $productGroups = array_keys(ModuleRegistry::fieldGroups('product'));
        sort($submittedGroups);
        sort($productGroups);

        return $submittedGroups === $productGroups;
    }

    /**
     * Build the Eloquent query with optional filters and selected IDs.
     */
    protected function buildQuery(string $module, array $filters, array $selectedIds, string $scope): Builder
    {
        $modelClass = ModuleRegistry::modelClass($module);
        $query = $modelClass::query();

        if (in_array($scope, ['selected', 'current_page', 'filter'], true)) {
            if ($scope === 'selected' && empty($selectedIds)) {
                throw new \InvalidArgumentException('Chưa chọn bản ghi để export.');
            }

            $filterWithoutIdSnapshot = $scope === 'filter' && $selectedIds === []
                && array_filter($filters, fn ($value) => $value !== '' && $value !== null) !== [];
            if (! $filterWithoutIdSnapshot) {
                $query->whereKey($selectedIds);
            }
        } elseif (! empty($selectedIds)) {
            $query->whereIn('id', $selectedIds);
        }

        // Apply basic column filters
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($module === 'dealer' && (str_ends_with($key, '_code') || str_ends_with($key, '_slug'))) {
                $relation = match (true) {
                    str_starts_with($key, 'province_') => 'province', str_starts_with($key, 'ward_') => 'ward',
                    str_starts_with($key, 'legacy_province_') => 'legacyProvince', str_starts_with($key, 'legacy_district_') => 'legacyDistrict',
                    str_starts_with($key, 'legacy_ward_') => 'legacyWard', default => null,
                };
                if ($relation) {
                    $column = str_ends_with($key, '_code') ? 'code' : 'slug';
                    $query->whereHas($relation, fn ($related) => is_array($value) ? $related->whereIn($column, $value) : $related->where($column, $value));

                    continue;
                }
            }
            if ($module === 'dealer' && in_array($key, DealerDataContract::RELATIONS, true)) {
                $relation = match ($key) {
                    'brand_slugs' => 'brands', 'category_slugs' => 'categories', 'service_slugs' => 'services'
                };
                $query->whereHas($relation, fn ($related) => is_array($value) ? $related->whereIn('slug', $value) : $related->where('slug', $value));

                continue;
            }

            if (is_array($value)) {
                $query->whereIn($key, $value);
            } else {
                $query->where($key, $value);
            }
        }

        return $query;
    }

    protected function normalizeScope(string $scope): string
    {
        return match ($scope) {
            'filtered' => 'filter',
            'selected', 'current_page', 'filter', 'all' => $scope,
            default => throw new \InvalidArgumentException("Unsupported export scope: {$scope}"),
        };
    }

    protected function normalizeIds(array $ids): array
    {
        return collect($ids)
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Fetch data from DB and format for export.
     */
    protected function fetchData(Builder $query, array $fields, string $module): Collection
    {
        if ($module === 'dealer') {
            return DealerDataContract::export($query->orderBy('id')->get(), $fields);
        }
        $chunkSize = (int) setting('import_export.export_chunk_size', 1000);

        $results = collect();
        $query->select($fields)->orderBy('id')
            ->chunk($chunkSize, function ($records) use (&$results, $fields) {
                foreach ($records as $record) {
                    $row = [];
                    foreach ($fields as $field) {
                        $value = $record->$field;
                        // Serialize JSON/array fields
                        if (is_array($value)) {
                            $value = EncodingGuard::jsonEncode($value, JSON_PRETTY_PRINT);
                        }
                        // Format boolean fields
                        if (is_bool($value)) {
                            $value = $value ? '1' : '0';
                        }
                        // Handle enum values
                        if ($value instanceof \BackedEnum) {
                            $value = $value->value;
                        }
                        if (is_string($value)) {
                            $value = EncodingGuard::ensureUtf8($value, autoFixMojibake: true, rejectBroken: true, context: "export field {$field}");
                        }
                        $row[$field] = $value;
                    }
                    $results->push($row);
                }
            });

        return $results;
    }

    /**
     * Write data to a file in the specified format.
     */
    protected function writeFile(
        Collection $data,
        array $fields,
        string $fileType,
        string $fileName,
        string $module,
        bool $systemRestoreExport = false,
        bool $productTransfer = false,
        string $scope = 'all',
        ?int $jobId = null,
    ): string {
        if ($systemRestoreExport && (
            $module !== 'product'
            || $fileType !== 'xlsx'
            || $fields !== ProductSystemRestoreContract::fields()
        )) {
            throw new \LogicException('System Product Restore must use the canonical Product XLSX field contract.');
        }

        $dir = 'data-exports/'.$module;
        Storage::disk('local')->makeDirectory($dir);
        $relativePath = $dir.'/'.$jobId.'-'.$fileName;
        $fullPath = Storage::disk('local')->path($relativePath);

        match ($fileType) {
            'xlsx' => $this->writeXlsx($data, $fields, $fullPath, $systemRestoreExport, $productTransfer, $scope),
            'csv' => $this->writeCsv($data, $fields, $fullPath),
            'xml' => $this->writeXml($data, $fields, $fullPath, $module),
            'json' => $this->writeJson($data, $fullPath, $module),
            default => throw new \InvalidArgumentException("Unsupported file type: {$fileType}"),
        };

        return $relativePath;
    }

    /**
     * Write XLSX file using PhpSpreadsheet.
     */
    protected function writeXlsx(Collection $data, array $fields, string $path, bool $systemRestore = false, bool $productTransfer = false, string $scope = 'all'): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data');

        // Write headers
        foreach ($fields as $colIndex => $field) {
            $sheet->setCellValue([$colIndex + 1, 1], $field);
            $sheet->getStyle([$colIndex + 1, 1])->getFont()->setBold(true);
        }

        // Write data rows
        $rowIndex = 2;
        $payloadRows = [];
        foreach ($data as $row) {
            foreach ($fields as $colIndex => $field) {
                $value = $row[$field] ?? '';
                if ($systemRestore || $productTransfer) {
                    // A system restore is a data contract, not a presentation
                    // sheet. Keep IDs, decimal scale and JSON as literal strings;
                    // Excel's automatic numeric coercion alters the manifest.
                    $serialized = (string) $value;
                    if (strlen(mb_convert_encoding($serialized, 'UTF-16LE', 'UTF-8')) > ProductSystemRestoreContract::XLSX_CELL_SAFE_LENGTH * 2) {
                        $token = ProductSystemRestoreContract::PAYLOAD_TOKEN_PREFIX.$field;
                        foreach (mb_str_split($serialized, intdiv(ProductSystemRestoreContract::XLSX_CELL_SAFE_LENGTH, 2)) as $chunkIndex => $chunk) {
                            $payloadRows[] = [(string) ($row['id'] ?? ''), $field, $chunkIndex, $chunk];
                        }
                        $sheet->setCellValueExplicit([$colIndex + 1, $rowIndex], $token, DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValueExplicit([$colIndex + 1, $rowIndex], $serialized, DataType::TYPE_STRING);
                    }
                } else {
                    if (strlen(mb_convert_encoding((string) $value, 'UTF-16LE', 'UTF-8')) > 32767 * 2) {
                        throw new \InvalidArgumentException("XLSX field {$field} at row {$rowIndex} exceeds the safe cell size. Use CSV or JSON for long text.");
                    }
                    $sheet->setCellValueExplicit(
                        [$colIndex + 1, $rowIndex],
                        (string) $value,
                        DataType::TYPE_STRING,
                    );
                }
            }
            $rowIndex++;
        }

        // Auto-size columns (up to 50 cols)
        foreach (range(1, min(count($fields), 50)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        if ($systemRestore || $productTransfer) {
            if ($payloadRows !== []) {
                $payload = $spreadsheet->createSheet();
                $payload->setTitle($productTransfer ? ProductTransferContract::PAYLOAD_SHEET : ProductSystemRestoreContract::PAYLOAD_SHEET);
                foreach (['product_id', 'field', 'chunk_index', 'value'] as $column => $header) {
                    $payload->setCellValue([$column + 1, 1], $header);
                }
                foreach ($payloadRows as $index => $payloadRow) {
                    foreach ($payloadRow as $column => $value) {
                        $payload->setCellValueExplicit([$column + 1, $index + 2], (string) $value, DataType::TYPE_STRING);
                    }
                }
                $payload->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
            }
            $metadata = $spreadsheet->createSheet();
            $metadata->setTitle($productTransfer ? ProductTransferContract::METADATA_SHEET : ProductSystemRestoreContract::METADATA_SHEET);
            $metadata->setCellValue('A1', 'key');
            $metadata->setCellValue('B1', 'value');
            $metadataRow = 2;
            $contractMetadata = $productTransfer ? ProductTransferContract::metadata($fields, $data, $scope) : ProductSystemRestoreContract::metadata($fields, $data);
            foreach ($contractMetadata as $key => $value) {
                $metadata->setCellValue([1, $metadataRow], $key);
                $metadata->setCellValueExplicit([2, $metadataRow], (string) $value, DataType::TYPE_STRING);
                $metadataRow++;
            }
            $metadata->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
            $spreadsheet->setActiveSheetIndex(0);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Write CSV file with UTF-8 BOM for proper Vietnamese display in Excel.
     */
    protected function writeCsv(Collection $data, array $fields, string $path): void
    {
        $addBom = (bool) setting('import_export.csv_utf8_bom', true);

        $fp = fopen($path, 'w');

        // Add UTF-8 BOM
        if ($addBom) {
            fwrite($fp, "\xEF\xBB\xBF");
        }

        // Write header
        fputcsv($fp, $fields, escape: '');

        // Write data
        foreach ($data as $row) {
            $csvRow = [];
            foreach ($fields as $field) {
                $value = $row[$field] ?? '';
                $csvRow[] = SpreadsheetFileGuard::looksLikeFormula($value) ? "'".$value : $value;
            }
            fputcsv($fp, $csvRow, escape: '');
        }

        fclose($fp);
    }

    /**
     * Write XML file with proper UTF-8 encoding.
     */
    protected function writeXml(Collection $data, array $fields, string $path, string $module): void
    {
        $xml = new \XMLWriter;
        $xml->openUri($path);
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('data');
        $xml->writeAttribute('module', $module);
        $xml->writeAttribute('exported_at', now()->toIso8601String());
        $xml->writeAttribute('total', (string) $data->count());

        foreach ($data as $row) {
            $xml->startElement('record');
            foreach ($fields as $field) {
                $value = $row[$field] ?? '';
                $xml->startElement($field);
                $xml->text((string) $value);
                $xml->endElement();
            }
            $xml->endElement(); // record
        }

        $xml->endElement(); // data
        $xml->endDocument();
        $xml->flush();
    }

    /**
     * Write JSON file with UTF-8 support.
     */
    protected function writeJson(Collection $data, string $path, string $module = ''): void
    {
        $rows = $data->map(function (array $row) use ($module): array {
            if ($module === 'dealer') {
                foreach (DealerDataContract::RELATIONS as $field) {
                    if (array_key_exists($field, $row)) {
                        $row[$field] = $row[$field] === '' ? [] : preg_split('/\s*\|\s*/u', (string) $row[$field], -1, PREG_SPLIT_NO_EMPTY);
                    }
                }
            }

            return $row;
        });
        $payload = $module === 'dealer' ? ['__contract' => 'DEALER_DATA_EDIT_V1', 'contract_version' => DealerDataContract::VERSION, 'rows' => $rows->values()->all()] : $rows->values()->all();
        $json = EncodingGuard::jsonEncode($payload, JSON_PRETTY_PRINT);

        file_put_contents($path, $json);
    }

    /**
     * Generate a filename for the export.
     */
    protected function generateFileName(string $module, string $fileType, string $scope, int $rowCount): string
    {
        $timestamp = now()->format('Y-m-d_His');

        return "{$module}_export_{$scope}_{$rowCount}_{$timestamp}.{$fileType}";
    }

    /**
     * Get the download path for a completed export.
     */
    public function getDownloadPath(DataExportJob $job): ?string
    {
        if (! $job->isDownloadable()) {
            return null;
        }

        return Storage::disk('local')->path($job->file_path);
    }

    /**
     * Cleanup old export files.
     */
    public function cleanupExpired(): int
    {
        $expired = DataExportJob::where('status', 'completed')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($expired as $job) {
            if ($job->file_path && Storage::disk('local')->exists($job->file_path)) {
                Storage::disk('local')->delete($job->file_path);
            }
            $job->update(['status' => 'expired']);
            $count++;
        }

        return $count;
    }
}
