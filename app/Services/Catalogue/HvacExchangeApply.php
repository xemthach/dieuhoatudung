<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class HvacExchangeApply
{
    public function __construct(private readonly HvacCatalogue $catalogue, private readonly HvacOffers $offers, private readonly HvacVariants $variants) {}

    /**
     * A package can name proposed effects. Only separately reviewed local
     * citations can authorize those effects, including when IDs differ.
     */
    public function apply(int $id, User $reviewer, array $reviewedFactMap = []): void
    {
        HvacEvidence::authorizeReview($reviewer);

        DB::transaction(function () use ($id, $reviewedFactMap): void {
            $package = DB::table('hvac_exchange_packages')->where('id', $id)->lockForUpdate()->first();
            if (! $package) {
                HvacTaxonomy::reject('package', 'Gói HVAC không tồn tại.');
            }
            if ($package->status === 'APPLIED') {
                return;
            }

            $sections = json_decode($package->payload, true, flags: JSON_THROW_ON_ERROR)['sections'];
            $products = Product::query()->with('brand')->whereIn('sku', array_column($sections['Products'], 'sku'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('sku');
            $factIds = DB::table('hvac_fact_evidence')->where('status', 'VERIFIED')
                ->whereIn('reference', array_column($sections['Facts'], 'reference'))->pluck('id', 'reference')->all();
            $factIds = $reviewedFactMap + $factIds;
            $fact = function (array $row) use ($factIds): int {
                $id = $factIds[$row['fact_reference'] ?? ''] ?? null;
                if (filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    HvacTaxonomy::reject('evidence', 'Thiếu trích dẫn local đã duyệt cho '.$row['fact_reference'].'.');
                }

                return (int) $id;
            };

            foreach ($sections['Products'] as $row) {
                $product = $products->get($row['sku']);
                if (! $product || $product->model_code !== $row['model_code'] || $product->brand?->slug !== $row['brand_slug']) {
                    HvacTaxonomy::reject('sku', 'Danh tính SKU thay đổi sau khi lên gói.');
                }
                if (($row['taxonomy'] ?? null) === null) {
                    continue;
                }
                if (($row['status'] ?? null) === 'VERIFIED') {
                    $this->catalogue->classify($product, $row['taxonomy'], $fact($row));
                } elseif ($this->catalogue->taxonomy($product) === null) {
                    $this->catalogue->classify($product, $row['taxonomy'], legacyBasis: 'exchange:'.$package->sha256);
                }
            }

            $systems = [];
            foreach ($sections['Systems'] as $row) {
                $product = $products->get($row['sku']);
                $taxonomy = $product ? $this->catalogue->verifiedTaxonomy($product) : null;
                if (! $taxonomy || $taxonomy->system_family !== $row['system_family'] || $taxonomy->market_region !== $row['market_region']) {
                    HvacTaxonomy::reject('system', 'Phạm vi tổ hợp không khớp SKU và bằng chứng.');
                }
                $system = DB::table('hvac_systems')->where('code', $row['code'])->first();
                if ($system && (int) $system->product_id !== $product->id) {
                    HvacTaxonomy::reject('system', 'Mã hệ thống đã gắn với SKU khác.');
                }
                $systems[$row['code']] = (int) ($system?->id ?? $this->catalogue->createSystem($product, $row['code'], $row['name']));
            }

            foreach ($sections['System Members'] as $row) {
                $this->catalogue->addSystemMember($systems[$row['system_code']], $products->get($row['sku']),
                    (int) $row['quantity'], $row['requiredness'], $fact($row));
            }
            foreach ($sections['Attributes'] as $row) {
                $this->catalogue->putAttribute($row['code'], $row['value'], $fact($row),
                    $products->get($row['sku'] ?? ''), $systems[$row['system_code'] ?? ''] ?? null);
            }
            foreach ($sections['Compatibility'] as $row) {
                if ($row['market_region'] !== HvacEvidence::SITE_MARKET) {
                    HvacTaxonomy::reject('market_region', 'Quan hệ chưa được xác minh cho thị trường Việt Nam.');
                }
                $this->catalogue->recordCompatibility(
                    $products->get($row['sku']), $products->get($row['related_sku']), $row['relation'],
                    $row['requiredness'], $fact($row), $products->get($row['condition_sku'] ?? ''),
                );
            }
            $items = collect($sections['Bundle Items'])->groupBy('bundle_code');
            foreach ($sections['Bundles'] as $row) {
                if ($row['market_region'] !== HvacEvidence::SITE_MARKET) {
                    HvacTaxonomy::reject('market_region', 'Bộ bán chưa được xác minh cho thị trường Việt Nam.');
                }
                $bundleItems = $items->get($row['code'], collect())->map(fn ($item) => [
                    'product_id' => $products->get($item['sku'])->id,
                    'quantity' => $item['quantity'], 'requiredness' => $item['requiredness'],
                ])->values()->all();
                $this->offers->putBundle($products->get($row['sku']), $products->get($row['main_sku']), $row['code'],
                    $bundleItems, (bool) $row['retailer_created'], $systems[$row['system_code'] ?? ''] ?? null,
                    (string) ($row['pricing_mode'] ?? 'FIXED_SET_PRICE'));
            }
            foreach ($sections['Warranties'] as $row) {
                $this->catalogue->putWarranty($products->get($row['sku']), $row['scope'], (int) $row['months'], $fact($row));
            }
            foreach ($sections['Inventory'] as $row) {
                $this->offers->setInventory($products->get($row['sku']), (int) $row['available_quantity']);
            }
            $groups = collect($sections['Variant Members'])->groupBy('group_code');
            foreach ($sections['Variant Groups'] as $row) {
                $members = $groups->get($row['code'], collect())->map(fn ($item) => [
                    'product_id' => $products->get($item['sku'])->id,
                    'label' => $item['label'], 'fact_evidence_id' => $fact($item),
                ])->values()->all();
                $this->variants->put($row['code'], $row['name'], $row['axis'], $members);
            }
            DB::table('hvac_exchange_packages')->where('id', $id)->update(['status' => 'APPLIED', 'updated_at' => now()]);
        });
    }
}
