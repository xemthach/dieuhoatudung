<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

final class HvacCatalogue
{
    public function __construct(private readonly HvacEvidence $evidence) {}

    public static function schemaReady(): bool
    {
        $schema = DB::connection()->getSchemaBuilder();
        $tables = $schema->getTableListing($schema->getCurrentSchemaName(), schemaQualified: false);

        return array_diff([
            'hvac_product_taxonomies', 'hvac_technical_evidence', 'hvac_fact_evidence',
            'hvac_systems', 'hvac_system_members', 'hvac_product_compatibilities',
            'hvac_attribute_definitions', 'hvac_attribute_values',
            'hvac_bundles', 'hvac_bundle_items', 'hvac_item_inventory', 'hvac_item_warranties',
        ], $tables) === [];
    }

    public function taxonomy(Product $product): ?stdClass
    {
        if (! self::schemaReady()) {
            return null;
        }

        return $product->exists ? DB::table('hvac_product_taxonomies')->where('product_id', $product->id)->first() : null;
    }

    public function verifiedTaxonomy(Product $product): ?stdClass
    {
        $row = $this->taxonomy($product);
        if ($row?->status !== 'VERIFIED' || $row->market_region !== HvacEvidence::SITE_MARKET
            || ! $this->evidence->supports((int) $row->fact_evidence_id, 'taxonomy', self::axes($row), $product->id)) {
            return null;
        }

        return $row;
    }

    public function classify(Product $product, array $attributes, ?int $factId = null, ?string $legacyBasis = null): void
    {
        $axes = HvacTaxonomy::normalize($attributes);
        DB::transaction(function () use ($product, $axes, $factId, $legacyBasis): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $current = $this->taxonomy($product);
            if ($factId === null && $current?->status === 'VERIFIED') {
                HvacTaxonomy::reject('taxonomy', 'Phân loại đã xác minh cần trích dẫn mới để thay đổi.');
            }
            if ($factId !== null && ($axes['market_region'] !== HvacEvidence::SITE_MARKET
                || ! $this->evidence->supports($factId, 'taxonomy', $axes, $product->id))) {
                HvacTaxonomy::reject('fact_evidence_id', 'Trích dẫn không xác nhận đúng phân loại và model.');
            }
            DB::table('hvac_product_taxonomies')->updateOrInsert(['product_id' => $product->id], $axes + [
                'status' => $factId === null ? 'CANDIDATE' : 'VERIFIED',
                'fact_evidence_id' => $factId,
                'legacy_basis' => $legacyBasis,
                'created_at' => $current?->created_at ?? now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function recordCompatibility(Product $product, Product $related, string $relation, string $requiredness, int $factId, ?Product $condition = null): void
    {
        $from = $this->verifiedTaxonomy($product);
        $to = $this->verifiedTaxonomy($related);
        if ($product->is($related) || ! $from || ! $to
            || ! in_array($requiredness, HvacTaxonomy::REQUIREDNESS, true)
            || ! HvacTaxonomy::allowsRelation($from, $to, $relation, $requiredness)
            || ($condition !== null) !== ($requiredness === 'CONDITIONAL')
            || ($condition && ($condition->is($product) || $condition->is($related) || ! $this->verifiedTaxonomy($condition)))
            || ! $this->evidence->supports($factId, 'relation:'.$relation, self::compatibilityValue($requiredness, $condition), $product->id, null, $related->id)) {
            HvacTaxonomy::reject('fact_evidence_id', 'Cần trích dẫn xác nhận đúng hai model, loại quan hệ và điều kiện.');
        }

        DB::table('hvac_product_compatibilities')->upsert([[
            'product_id' => $product->id,
            'related_product_id' => $related->id,
            'relation' => $relation,
            'market_region' => HvacEvidence::SITE_MARKET,
            'requiredness' => $requiredness,
            'condition_product_id' => $condition?->id,
            'fact_evidence_id' => $factId,
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['product_id', 'related_product_id', 'relation', 'market_region'], [
            'requiredness', 'condition_product_id', 'fact_evidence_id', 'updated_at',
        ]);
    }

    public static function compatibilityValue(string $requiredness, ?Product $condition): array
    {
        return ['requiredness' => $requiredness, 'condition' => $condition ? HvacEvidence::productIdentity($condition) : null];
    }

    /** @return Collection<int, array{product: Product, from_subject: bool, relation: string, requiredness: string, condition_id: ?int, condition_model: ?string, evidence: array}> */
    public function compatibilities(Product $product): Collection
    {
        $owner = $this->verifiedTaxonomy($product);
        if (! $owner) {
            return collect();
        }
        $edges = DB::table('hvac_product_compatibilities')
            ->where('market_region', $owner->market_region)
            ->where(fn ($query) => $query->where('product_id', $product->id)->orWhere('related_product_id', $product->id))
            ->orderBy('id')->get();
        $products = Product::query()->where('is_active', true)->whereKey(
            $edges->flatMap(fn (stdClass $edge) => [$edge->product_id, $edge->related_product_id, $edge->condition_product_id])->filter()->unique()->all()
        )->get()->keyBy('id');

        return $edges->map(function (stdClass $edge) use ($product, $owner, $products): ?array {
            $outgoing = (int) $edge->product_id === (int) $product->id;
            $other = $products->get($outgoing ? $edge->related_product_id : $edge->product_id);
            $condition = $products->get($edge->condition_product_id);
            $otherTaxonomy = $other ? $this->verifiedTaxonomy($other) : null;
            if (! $otherTaxonomy || ($edge->condition_product_id && (! $condition || ! $this->verifiedTaxonomy($condition)))
                || ! HvacTaxonomy::allowsRelation($outgoing ? $owner : $otherTaxonomy, $outgoing ? $otherTaxonomy : $owner, $edge->relation, $edge->requiredness)
                || ! $this->evidence->supports((int) $edge->fact_evidence_id, 'relation:'.$edge->relation,
                    self::compatibilityValue($edge->requiredness, $condition), (int) $edge->product_id, null, (int) $edge->related_product_id)) {
                return null;
            }

            return [
                'product' => $other, 'from_subject' => $outgoing, 'relation' => $edge->relation,
                'requiredness' => $edge->requiredness, 'condition_id' => $condition?->id,
                'condition_model' => $condition?->model_code,
                'evidence' => $this->evidence->trace((int) $edge->fact_evidence_id),
            ];
        })->filter()->values();
    }

    public function createSystem(Product $anchor, string $code, string $name): int
    {
        validator(compact('code', 'name'), [
            'code' => ['required', 'alpha_dash:ascii', 'max:120', 'unique:hvac_systems,code'],
            'name' => ['required', 'string', 'max:255'],
        ])->validate();
        $taxonomy = $this->verifiedTaxonomy($anchor);
        if ($taxonomy?->product_kind !== 'system' || ! $taxonomy->system_family) {
            HvacTaxonomy::reject('product_id', 'Cần SKU đã xác minh là hệ thống kỹ thuật.');
        }

        return (int) DB::table('hvac_systems')->insertGetId([
            'code' => $code, 'name' => $name, 'product_id' => $anchor->id,
            'system_family' => $taxonomy->system_family, 'market_region' => $taxonomy->market_region,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function addSystemMember(int $systemId, Product $product, int $quantity, string $requiredness, int $factId): void
    {
        $system = DB::table('hvac_systems')->find($systemId);
        $kind = $this->verifiedTaxonomy($product)?->product_kind;
        if (! $system || (int) $system->product_id === (int) $product->id || ! in_array($kind, ['component', 'equipment'], true)
            || $quantity < 1 || $quantity > 999 || ! in_array($requiredness, ['INCLUDED', 'REQUIRED_SEPARATE', 'OPTIONAL'], true)
            || ! $this->evidence->supports($factId, 'system_member', compact('quantity', 'requiredness'), null, $systemId, $product->id)) {
            HvacTaxonomy::reject('fact_evidence_id', 'Trích dẫn không xác nhận thành phần, số lượng và đúng tổ hợp.');
        }
        DB::table('hvac_system_members')->upsert([[
            'system_id' => $systemId, 'product_id' => $product->id, 'quantity' => $quantity,
            'requiredness' => $requiredness, 'fact_evidence_id' => $factId, 'created_at' => now(), 'updated_at' => now(),
        ]], ['system_id', 'product_id'], ['quantity', 'requiredness', 'fact_evidence_id', 'updated_at']);
    }

    public function systemMembers(int $systemId): Collection
    {
        $system = DB::table('hvac_systems')->find($systemId);
        $anchor = $system?->product_id ? Product::query()->where('is_active', true)->find($system->product_id) : null;
        $taxonomy = $anchor ? $this->verifiedTaxonomy($anchor) : null;
        if ($taxonomy?->product_kind !== 'system' || $taxonomy->system_family !== $system->system_family
            || $taxonomy->market_region !== $system->market_region) {
            return collect();
        }

        return DB::table('hvac_system_members')->where('system_id', $systemId)->orderBy('id')->get()
            ->map(function (stdClass $member) use ($systemId): ?array {
                $product = Product::query()->where('is_active', true)->find($member->product_id);
                if (! $product || ! $this->verifiedTaxonomy($product)
                    || ! $this->evidence->supports((int) $member->fact_evidence_id, 'system_member',
                        ['quantity' => (int) $member->quantity, 'requiredness' => $member->requiredness], null, $systemId, $product->id)) {
                    return null;
                }

                return ['product' => $product, 'quantity' => (int) $member->quantity, 'requiredness' => $member->requiredness,
                    'evidence' => $this->evidence->trace((int) $member->fact_evidence_id)];
            })->filter()->values();
    }

    public function putAttribute(string $code, mixed $value, int $factId, ?Product $product = null, ?int $systemId = null): void
    {
        $value = HvacAttributes::normalize($code, $value);
        [$label, $type, $unit, $owners] = HvacAttributes::DEFINITIONS[$code];
        $owner = $this->attributeOwner($product, $systemId);
        if (! in_array($owner, $owners, true)
            || ! $this->evidence->supports($factId, 'attribute:'.$code, $value, $product?->id, $systemId)) {
            HvacTaxonomy::reject('attribute_code', 'Thông số cần đúng chủ thể và giá trị đã xác minh.');
        }

        DB::transaction(function () use ($code, $label, $type, $unit, $owners, $product, $systemId, $value, $factId): void {
            DB::table('hvac_attribute_definitions')->updateOrInsert(['code' => $code], [
                'label' => $label, 'data_type' => $type, 'unit' => $unit, 'owners' => HvacEvidence::json($owners),
            ]);
            DB::table('hvac_attribute_values')->upsert([[
                'product_id' => $product?->id,
                'system_id' => $systemId,
                'attribute_code' => $code,
                'value' => HvacEvidence::json($value),
                'fact_evidence_id' => $factId,
                'created_at' => now(),
                'updated_at' => now(),
            ]], [$product ? 'product_id' : 'system_id', 'attribute_code'], ['value', 'fact_evidence_id', 'updated_at']);
        });
    }

    public function attributes(?Product $product = null, ?int $systemId = null): Collection
    {
        $owner = $this->attributeOwner($product, $systemId);
        if (! $owner) {
            return collect();
        }

        return DB::table('hvac_attribute_values')->where('product_id', $product?->id)->where('system_id', $systemId)
            ->orderBy('attribute_code')->get()->map(function (stdClass $attribute) use ($owner, $product, $systemId): ?array {
                $value = json_decode($attribute->value, true, flags: JSON_THROW_ON_ERROR);
                $definition = HvacAttributes::DEFINITIONS[$attribute->attribute_code] ?? null;
                if (! $definition || ! in_array($owner, $definition[3], true)
                    || ! $this->evidence->supports((int) $attribute->fact_evidence_id, 'attribute:'.$attribute->attribute_code, $value, $product?->id, $systemId)) {
                    return null;
                }

                return ['code' => $attribute->attribute_code, 'label' => $definition[0], 'unit' => $definition[2], 'value' => $value,
                    'evidence' => $this->evidence->trace((int) $attribute->fact_evidence_id)];
            })->filter()->values();
    }

    public function putWarranty(Product $product, string $scope, int $months, int $factId): void
    {
        $taxonomy = $this->verifiedTaxonomy($product);
        if (! $taxonomy || ! in_array($scope, HvacTaxonomy::warrantyScopes($taxonomy), true) || $months < 1 || $months > 600
            || ! $this->evidence->supports($factId, 'warranty:'.$scope, $months, $product->id)) {
            HvacTaxonomy::reject('scope', 'Phạm vi bảo hành phải khớp đúng mặt hàng và bằng chứng.');
        }
        DB::table('hvac_item_warranties')->upsert([[
            'product_id' => $product->id, 'scope' => $scope, 'months' => $months,
            'fact_evidence_id' => $factId, 'created_at' => now(), 'updated_at' => now(),
        ]], ['product_id', 'scope'], ['months', 'fact_evidence_id', 'updated_at']);
    }

    public function warranties(Product $product): Collection
    {
        $taxonomy = $this->verifiedTaxonomy($product);
        if (! $taxonomy) {
            return collect();
        }

        return DB::table('hvac_item_warranties')->where('product_id', $product->id)
            ->whereIn('scope', HvacTaxonomy::warrantyScopes($taxonomy))->orderBy('scope')->get()
            ->filter(fn (stdClass $row) => $this->evidence->supports((int) $row->fact_evidence_id, 'warranty:'.$row->scope, (int) $row->months, $product->id))
            ->values();
    }

    public static function axes(stdClass $row): array
    {
        return Arr::only((array) $row, [...array_keys(HvacTaxonomy::AXES), 'market_region']);
    }

    public static function publicTaxonomyQuery(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('hvac_product_taxonomies as classification')
            ->join('hvac_fact_evidence as fact', 'fact.id', '=', 'classification.fact_evidence_id')
            ->join('hvac_technical_evidence as document', 'document.id', '=', 'fact.technical_evidence_id')
            ->whereColumn('classification.product_id', 'products.id')
            ->whereColumn('fact.product_id', 'products.id')
            ->where('classification.status', 'VERIFIED')
            ->where('classification.market_region', HvacEvidence::SITE_MARKET)
            ->where('fact.status', 'VERIFIED')->whereNotNull('fact.reviewed_at')->where('fact.claim', 'taxonomy')
            ->where('document.status', 'VERIFIED')->where('document.market_region', HvacEvidence::SITE_MARKET)
            ->whereColumn('document.brand_id', 'products.brand_id')
            ->whereColumn('fact.subject_identity->sku', 'products.sku')
            ->whereColumn('fact.subject_identity->model_code', 'products.model_code');
    }

    private function attributeOwner(?Product $product, ?int $systemId): ?string
    {
        if (($product === null) === ($systemId === null)) {
            return null;
        }
        if ($product) {
            $taxonomy = $this->verifiedTaxonomy($product);

            return $taxonomy?->component_role ?? $taxonomy?->product_family;
        }
        $system = DB::table('hvac_systems')->find($systemId);
        $anchor = $system?->product_id ? Product::find($system->product_id) : null;

        return $anchor && $this->verifiedTaxonomy($anchor)?->product_kind === 'system' ? 'system' : null;
    }
}
