<?php

namespace App\Services\Catalogue;

use App\Models\Product;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class HvacVariants
{
    public function __construct(private readonly HvacCatalogue $catalogue, private readonly HvacEvidence $evidence) {}

    public function put(string $code, string $name, string $axis, array $members): void
    {
        validator(compact('code', 'name', 'axis', 'members'), [
            'code' => ['required', 'alpha_dash:ascii', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'axis' => ['required', Rule::in(['color', 'size', 'material', 'pattern'])],
            'members' => ['required', 'array', 'list', 'min:2', 'max:50'],
            'members.*.product_id' => ['required', 'integer', 'distinct'],
            'members.*.label' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'members.*.fact_evidence_id' => ['required', 'integer'],
        ])->validate();

        if ($this->resolve($code, $axis, collect($members)->map(fn ($row) => (object) $row)->all()) === null) {
            HvacTaxonomy::reject('members', 'Mỗi mặt hàng cần trích dẫn thuộc cùng nhóm biến thể và đúng thuộc tính phân biệt.');
        }

        DB::transaction(function () use ($code, $name, $axis, $members): void {
            $group = DB::table('hvac_variant_groups')->where('code', $code)->lockForUpdate()->first();
            DB::table('hvac_variant_groups')->updateOrInsert(compact('code'), [
                'name' => $name, 'axis' => $axis, 'created_at' => $group?->created_at ?? now(), 'updated_at' => now(),
            ]);
            $groupId = DB::table('hvac_variant_groups')->where('code', $code)->value('id');
            DB::table('hvac_variant_members')->where('group_id', $groupId)->delete();
            DB::table('hvac_variant_members')->insert(array_map(fn ($row) => Arr::only($row, ['product_id', 'label', 'fact_evidence_id']) + [
                'group_id' => $groupId, 'created_at' => now(), 'updated_at' => now(),
            ], $members));
        });
    }

    public function forProduct(Product $product): ?array
    {
        $member = DB::table('hvac_variant_members')->where('product_id', $product->id)->first();
        $group = $member ? DB::table('hvac_variant_groups')->find($member->group_id) : null;
        if (! $group || ! ($members = $this->resolve($group->code, $group->axis, DB::table('hvac_variant_members')->where('group_id', $group->id)->orderBy('id')->get()->all()))) {
            return null;
        }

        return ['code' => $group->code, 'name' => $group->name, 'axis' => $group->axis, 'label' => $member->label, 'members' => $members];
    }

    private function resolve(string $code, string $axis, array $members): ?array
    {
        $resolved = [];
        $shared = null;
        foreach ($members as $member) {
            $product = Product::query()->where('is_active', true)->find($member->product_id);
            $taxonomy = $product ? $this->catalogue->verifiedTaxonomy($product) : null;
            if ($taxonomy?->product_kind !== 'equipment' || $taxonomy->sell_mode !== 'individual'
                || ! $this->evidence->supports((int) $member->fact_evidence_id, 'variant:'.$code, [
                    'axis' => $axis, 'label' => $member->label,
                ], $product->id)) {
                return null;
            }
            $signature = HvacCatalogue::axes($taxonomy) + ['brand_id' => $product->brand_id];
            if ($shared !== null && $signature !== $shared) {
                return null;
            }
            $shared = $signature;
            $resolved[] = ['product' => $product, 'label' => $member->label];
        }

        return count($resolved) >= 2 ? $resolved : null;
    }
}
