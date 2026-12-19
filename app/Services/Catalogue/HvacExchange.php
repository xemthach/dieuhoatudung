<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Services\DataTransfer\SpreadsheetFileGuard;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

final class HvacExchange
{
    private const VERSION = 'hvac-catalogue-v1';

    private const SECTIONS = [
        'Products', 'Evidence', 'Facts', 'Systems', 'System Members', 'Attributes',
        'Compatibility', 'Bundles', 'Bundle Items', 'Inventory', 'Warranties', 'Variant Groups', 'Variant Members',
    ];

    public function package(): array
    {
        $products = Product::query()->with(['brand'])->whereNotNull('sku')->whereNotNull('model_code')->orderBy('id')->get()->keyBy('id');
        $productKey = fn ($id) => $products->get($id)?->sku;
        $taxonomy = DB::table('hvac_product_taxonomies')->get()->keyBy('product_id');
        $systems = DB::table('hvac_systems')->get()->keyBy('id');
        $bundles = DB::table('hvac_bundles')->get()->keyBy('id');
        $groups = DB::table('hvac_variant_groups')->get()->keyBy('id');
        $reference = DB::table('hvac_fact_evidence')->pluck('reference', 'id');
        $documents = DB::table('hvac_technical_evidence')->join('brands', 'brands.id', '=', 'hvac_technical_evidence.brand_id')
            ->orderBy('hvac_technical_evidence.id')->get(['hvac_technical_evidence.*', 'brands.slug as brand_slug'])->keyBy('id');

        $sections = [
            'Products' => $products->filter(fn ($product) => $product->brand !== null)->map(function ($product) use ($taxonomy, $reference): array {
                $classification = $taxonomy->get($product->id);

                return [
                    'sku' => $product->sku, 'model_code' => $product->model_code, 'brand_slug' => $product->brand->slug,
                    'taxonomy' => $classification ? HvacCatalogue::axes($classification) : null,
                    'status' => $classification?->status, 'fact_reference' => $reference->get($classification?->fact_evidence_id),
                ];
            })->values()->all(),
            'Evidence' => $documents->map(fn ($doc) => Arr::except((array) $doc, ['id', 'brand_id', 'reviewed_by', 'reviewed_at', 'created_at', 'updated_at']))->values()->all(),
            'Facts' => DB::table('hvac_fact_evidence')->orderBy('id')->get()->map(fn ($fact) => [
                'reference' => $fact->reference, 'document_reference' => $documents->get($fact->technical_evidence_id)?->reference,
                'sku' => $productKey($fact->product_id), 'related_sku' => $productKey($fact->related_product_id),
                'system_code' => $systems->get($fact->system_id)?->code, 'claim' => $fact->claim,
                'value' => json_decode($fact->value, true, flags: JSON_THROW_ON_ERROR), 'page_or_table' => $fact->page_or_table,
                'excerpt' => $fact->excerpt, 'status' => $fact->status,
            ])->all(),
            'Systems' => $systems->map(fn ($system) => Arr::only((array) $system, ['code', 'name', 'system_family', 'market_region'])
                + ['sku' => $productKey($system->product_id)])->values()->all(),
            'System Members' => DB::table('hvac_system_members')->orderBy('id')->get()->map(fn ($row) => Arr::only((array) $row, ['quantity', 'requiredness'])
                + ['system_code' => $systems->get($row->system_id)?->code, 'sku' => $productKey($row->product_id), 'fact_reference' => $reference->get($row->fact_evidence_id)])->all(),
            'Attributes' => DB::table('hvac_attribute_values')->orderBy('id')->get()->map(fn ($row) => [
                'sku' => $productKey($row->product_id), 'system_code' => $systems->get($row->system_id)?->code, 'code' => $row->attribute_code,
                'value' => json_decode($row->value, true, flags: JSON_THROW_ON_ERROR), 'fact_reference' => $reference->get($row->fact_evidence_id),
            ])->all(),
            'Compatibility' => DB::table('hvac_product_compatibilities')->orderBy('id')->get()->map(fn ($row) => Arr::only((array) $row, ['relation', 'requiredness', 'market_region'])
                + ['sku' => $productKey($row->product_id), 'related_sku' => $productKey($row->related_product_id),
                    'condition_sku' => $productKey($row->condition_product_id), 'fact_reference' => $reference->get($row->fact_evidence_id)])->all(),
            'Bundles' => $bundles->map(fn ($row) => Arr::only((array) $row, ['code', 'market_region', 'retailer_created', 'pricing_mode'])
                + ['sku' => $productKey($row->product_id), 'main_sku' => $productKey($row->main_product_id),
                    'system_code' => $systems->get($row->system_id)?->code])->values()->all(),
            'Bundle Items' => DB::table('hvac_bundle_items')->orderBy('id')->get()->map(fn ($row) => Arr::only((array) $row, ['quantity', 'requiredness'])
                + ['sku' => $productKey($row->product_id), 'bundle_code' => $bundles->get($row->bundle_id)?->code])->all(),
            'Inventory' => DB::table('hvac_item_inventory')->orderBy('product_id')->get()->map(fn ($row) => ['sku' => $productKey($row->product_id), 'available_quantity' => $row->available_quantity])->all(),
            'Warranties' => DB::table('hvac_item_warranties')->orderBy('id')->get()->map(fn ($row) => Arr::only((array) $row, ['scope', 'months'])
                + ['sku' => $productKey($row->product_id), 'fact_reference' => $reference->get($row->fact_evidence_id)])->all(),
            'Variant Groups' => $groups->map(fn ($row) => Arr::only((array) $row, ['code', 'name', 'axis']))->values()->all(),
            'Variant Members' => DB::table('hvac_variant_members')->orderBy('id')->get()->map(fn ($row) => [
                'group_code' => $groups->get($row->group_id)?->code, 'sku' => $productKey($row->product_id),
                'label' => $row->label, 'fact_reference' => $reference->get($row->fact_evidence_id),
            ])->all(),
        ];
        // Numeric database IDs in condition evidence are environment-specific.
        foreach ($sections['Facts'] as &$fact) {
            if (is_array($fact['value']) && isset($fact['value']['condition']['brand_id'])) {
                $fact['value']['condition']['brand_slug'] = $products->firstWhere('sku', $fact['value']['condition']['sku'])?->brand?->slug;
                unset($fact['value']['condition']['brand_id']);
            }
        }
        unset($fact);

        return ['format' => self::VERSION, 'sha256' => hash('sha256', HvacEvidence::json($sections)), 'sections' => $sections];
    }

    public function write(string $path, array $package): void
    {
        $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($format === 'json') {
            file_put_contents($path, HvacEvidence::json($package), LOCK_EX);

            return;
        }
        $manifest = Arr::only($package, ['format', 'sha256']);
        if ($format === 'csv') {
            $file = new \SplFileObject($path, 'w');
            $file->fputcsv(['section', 'payload_json'], escape: '');
            $file->fputcsv(['Manifest', HvacEvidence::json($manifest)], escape: '');
            foreach ($package['sections'] as $section => $rows) {
                foreach ($rows as $row) {
                    $file->fputcsv([$section, HvacEvidence::json($row)], escape: '');
                }
            }

            return;
        }
        if ($format !== 'xlsx') {
            HvacTaxonomy::reject('file', 'Định dạng hỗ trợ là XLSX, CSV hoặc JSON.');
        }
        $book = new Spreadsheet;
        foreach (['Manifest' => [$manifest], ...$package['sections']] as $name => $rows) {
            $sheet = $name === 'Manifest' ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($name)->setCellValueExplicit('A1', 'payload_json', DataType::TYPE_STRING);
            foreach ($rows as $index => $row) {
                $sheet->setCellValueExplicit('A'.($index + 2), HvacEvidence::json($row), DataType::TYPE_STRING);
            }
        }
        (new XlsxWriter($book))->save($path);
        $book->disconnectWorksheets();
    }

    public function read(string $path): array
    {
        if (! is_file($path) || filesize($path) > 20000000) {
            HvacTaxonomy::reject('file', 'Tệp trao đổi thiếu hoặc vượt 20 MB.');
        }
        $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($format === 'json') {
            return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        }
        $records = array_fill_keys(['Manifest', ...self::SECTIONS], []);
        if ($format === 'csv') {
            $file = new \SplFileObject($path);
            while (! $file->eof()) {
                $row = $file->fgetcsv(escape: '');
                if ($row === [null] || $row === ['section', 'payload_json']) {
                    continue;
                }
                if (count($row) !== 2 || ! array_key_exists($row[0], $records)) {
                    HvacTaxonomy::reject('file', 'Dòng CSV sai cấu trúc.');
                }
                $records[$row[0]][] = json_decode($row[1], true, flags: JSON_THROW_ON_ERROR);
            }
        } elseif ($format === 'xlsx') {
            $guard = app(SpreadsheetFileGuard::class);
            $guard->assertFile($path, 'xlsx');
            $reader = new XlsxReader;
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
            $guard->assertSpreadsheet($book);
            foreach ($book->getWorksheetIterator() as $sheet) {
                $name = $sheet->getTitle();
                if (! array_key_exists($name, $records) || $sheet->getHighestDataColumn() !== 'A') {
                    HvacTaxonomy::reject('file', 'Tab XLSX sai cấu trúc.');
                }
                foreach ($sheet->rangeToArray('A2:A'.max(2, $sheet->getHighestDataRow()), calculateFormulas: false) as [$json]) {
                    if ($json !== null) {
                        $records[$name][] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                    }
                }
            }
            $book->disconnectWorksheets();
        } else {
            HvacTaxonomy::reject('file', 'Định dạng hỗ trợ là XLSX, CSV hoặc JSON.');
        }
        $manifest = array_shift($records);
        if (count($manifest) !== 1) {
            HvacTaxonomy::reject('file', 'Thiếu manifest.');
        }

        return $manifest[0] + ['sections' => $records];
    }

    public function stage(array $package): int
    {
        $sections = $package['sections'] ?? [];
        if (($package['format'] ?? '') !== self::VERSION || ! is_array($sections)
            || array_diff(array_keys($sections), self::SECTIONS) || array_diff(self::SECTIONS, array_keys($sections))
            || ! is_string($package['sha256'] ?? null)
            || ! hash_equals(hash('sha256', HvacEvidence::json($sections)), $package['sha256'])) {
            HvacTaxonomy::reject('file', 'Manifest hoặc checksum của gói HVAC không hợp lệ.');
        }
        $productRows = validator(['rows' => $sections['Products']], [
            'rows' => ['array', 'list'], 'rows.*.sku' => ['required', 'string', 'distinct:ignore_case'],
            'rows.*.model_code' => ['required', 'string'], 'rows.*.brand_slug' => ['required', 'string'],
        ])->validate()['rows'];
        foreach ($sections as $rows) {
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 10000) {
                HvacTaxonomy::reject('file', 'Mỗi phần cần là danh sách tối đa 10.000 dòng.');
            }
            foreach ($rows as $row) {
                if (! is_array($row) || array_is_list($row)) {
                    HvacTaxonomy::reject('file', 'Mỗi dòng cần chứa các trường có tên.');
                }
            }
        }
        foreach (['Evidence' => 'reference', 'Facts' => 'reference', 'Systems' => 'code', 'Bundles' => 'code', 'Variant Groups' => 'code'] as $section => $key) {
            $identity = collect($sections[$section])->pluck($key);
            if ($identity->contains(fn ($value) => ! is_string($value) || $value === '')
                || $identity->map(fn (string $value) => strtolower($value))->unique()->count() !== $identity->count()) {
                HvacTaxonomy::reject('file', 'Khóa định danh cần có giá trị và không trùng trong '.$section.'.');
            }
        }
        $products = Product::query()->with('brand')->whereIn('sku', array_column($productRows, 'sku'))->get()->keyBy('sku');
        foreach ($productRows as $row) {
            $product = $products->get($row['sku']);
            if (! $product || $product->model_code !== $row['model_code'] || $product->brand?->slug !== $row['brand_slug']) {
                HvacTaxonomy::reject('file', 'Gói chứa SKU chưa khớp model và thương hiệu trên hệ đích. Hãy chuyển Product trước.');
            }
            if (isset($row['taxonomy'])) {
                HvacTaxonomy::normalize($row['taxonomy']);
            }
        }
        $sku = $products->keys()->flip();
        $references = collect($sections['Facts'])->pluck('reference')->filter()->flip();
        $documents = collect($sections['Evidence'])->pluck('reference')->filter()->flip();
        $systems = collect($sections['Systems'])->pluck('code')->filter()->flip();
        $bundles = collect($sections['Bundles'])->pluck('code')->filter()->flip();
        $groups = collect($sections['Variant Groups'])->pluck('code')->filter()->flip();
        foreach ($sections as $rows) {
            foreach ($rows as $row) {
                foreach ([
                    'sku' => $sku, 'related_sku' => $sku, 'condition_sku' => $sku, 'main_sku' => $sku,
                    'fact_reference' => $references, 'document_reference' => $documents,
                    'system_code' => $systems, 'bundle_code' => $bundles, 'group_code' => $groups,
                ] as $key => $index) {
                    if (isset($row[$key]) && (! is_string($row[$key]) || ! $index->has($row[$key]))) {
                        HvacTaxonomy::reject('file', 'Tham chiếu không tồn tại trong gói: '.$key);
                    }
                }
            }
        }
        DB::table('hvac_exchange_packages')->insertOrIgnore([
            'sha256' => $package['sha256'], 'payload' => HvacEvidence::json($package), 'status' => 'CANDIDATE',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('hvac_exchange_packages')->where('sha256', $package['sha256'])->value('id');
    }
}
