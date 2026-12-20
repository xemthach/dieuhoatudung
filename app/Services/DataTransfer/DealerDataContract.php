<?php

namespace App\Services\DataTransfer;

use App\Models\AdministrativeUnit;
use App\Models\Brand;
use App\Models\Dealer;
use App\Models\DealerService;
use App\Models\ProductCategory;
use Illuminate\Support\Collection;

/** Canonical, environment-safe Dealer import/export contract. */
final class DealerDataContract
{
    public const VERSION = 1;

    public const RELATIONS = ['brand_slugs', 'category_slugs', 'service_slugs'];

    public const RELATION_MAP = [
        'brand_slugs' => ['model' => Brand::class, 'relation' => 'brands'],
        'category_slugs' => ['model' => ProductCategory::class, 'relation' => 'categories'],
        'service_slugs' => ['model' => DealerService::class, 'relation' => 'services'],
    ];

    public const GEOGRAPHY = [
        'province' => ['province', 'current', 'province', null],
        'ward' => ['ward', 'current', 'ward', 'province'],
        'legacy_province' => ['legacyProvince', 'legacy', 'province', null],
        'legacy_district' => ['legacyDistrict', 'legacy', 'district', 'legacy_province'],
        'legacy_ward' => ['legacyWard', 'legacy', 'ward', 'legacy_district'],
    ];

    public static function fields(): array
    {
        return ModuleRegistry::allFields('dealer');
    }

    public static function export(Collection $dealers, ?array $fields = null): Collection
    {
        $fields ??= self::fields();
        (new \Illuminate\Database\Eloquent\Collection($dealers->all()))->load(['province', 'ward', 'legacyProvince', 'legacyDistrict', 'legacyWard', 'brands', 'categories', 'services']);

        return $dealers->map(function (Dealer $dealer) use ($fields): array {
            $unit = static fn ($model): array => [
                'code' => $model?->code,
                'slug' => $model?->slug,
            ];
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = match ($field) {
                    'province_code' => $dealer->province?->code,
                    'province_slug' => $dealer->province?->slug,
                    'ward_code' => $dealer->ward?->code,
                    'ward_slug' => $dealer->ward?->slug,
                    'legacy_province_code' => $dealer->legacyProvince?->code,
                    'legacy_province_slug' => $dealer->legacyProvince?->slug,
                    'legacy_district_code' => $dealer->legacyDistrict?->code,
                    'legacy_district_slug' => $dealer->legacyDistrict?->slug,
                    'legacy_ward_code' => $dealer->legacyWard?->code,
                    'legacy_ward_slug' => $dealer->legacyWard?->slug,
                    'brand_slugs' => $dealer->brands->pluck('slug')->filter()->implode('|'),
                    'category_slugs' => $dealer->categories->pluck('slug')->filter()->implode('|'),
                    'service_slugs' => $dealer->services->pluck('slug')->filter()->implode('|'),
                    default => $dealer->getRawOriginal($field) ?? '__NULL__',
                };
                $row[$field] ??= '__NULL__';
            }

            return $row;
        });
    }

    public static function instructions(): array
    {
        return [
            ['field' => 'code', 'required' => true, 'type' => 'string', 'example' => 'DL-MINHPHAT-001', 'rule' => 'Stable dealer code; never use local auto-increment ID.'],
            ['field' => 'slug', 'required' => false, 'type' => 'string', 'example' => 'dien-lanh-minh-phat', 'rule' => 'Optional; blank means generated from name for a new row. Existing slug is preserved when omitted.'],
            ['field' => 'province_code / ward_code', 'required' => true, 'type' => 'string', 'example' => '01 / 00001', 'rule' => 'Current geography code; code is resolved with dataset version, never copied as FK.'],
            ['field' => 'brand_slugs / category_slugs / service_slugs', 'required' => false, 'type' => 'string or array', 'example' => 'daikin|gree', 'rule' => 'Use stable slugs. Empty explicitly clears when the column is present; absent column preserves relations.'],
            ['field' => 'description / seo_description', 'required' => false, 'type' => 'text', 'example' => 'Nội dung đã xác minh', 'rule' => 'Blank values are preserved unless the explicit token __NULL__ is used.'],
            ['field' => '__contract', 'required' => true, 'type' => 'string', 'example' => 'DEALER_DATA_EDIT_V1', 'rule' => 'JSON metadata only; parser rejects unsupported versions.'],
        ];
    }

    public static function resolveUnit(?string $code, ?string $slug, string $kind, ?int $parentId = null, string $scheme = 'current'): ?AdministrativeUnit
    {
        $query = AdministrativeUnit::query()
            ->where('scheme', $scheme)->where('dataset_version', config('dealers.'.$scheme.'_version'))
            ->where('kind', $kind)->when($parentId, fn ($q) => $q->where('parent_id', $parentId));
        if (filled($code)) {
            $matches = (clone $query)->where('code', trim($code))->get();
            if ($matches->count() === 1) {
                if (filled($slug) && $matches->first()->slug !== trim($slug)) {
                    throw new \InvalidArgumentException('Code và slug địa giới mâu thuẫn.');
                }

                return $matches->first();
            }
            if ($matches->isEmpty()) {
                return null;
            }
            if ($matches->count() > 1) {
                throw new \InvalidArgumentException("Địa giới {$kind} có code bị trùng.");
            }
        }
        if (filled($slug)) {
            $matches = $query->where('slug', trim($slug))->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            if ($matches->count() > 1) {
                throw new \InvalidArgumentException("Địa giới {$kind} có slug bị trùng.");
            }
        }

        return null;
    }

    public static function resolveRelation(string $field, mixed $value): Collection
    {
        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            }
        }
        $values = is_array($value) ? $value : preg_split('/\s*[|,]\s*/u', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
        $values = array_values(array_unique(array_filter(array_map('trim', $values))));
        $model = self::RELATION_MAP[$field]['model'] ?? throw new \InvalidArgumentException('Quan hệ Dealer không hợp lệ.');
        if ($values === []) {
            return new \Illuminate\Database\Eloquent\Collection;
        }
        $rows = $model::query()->whereIn('slug', $values)->get();
        $missing = array_values(array_diff($values, $rows->pluck('slug')->all()));
        if ($missing !== []) {
            throw new \InvalidArgumentException("{$field} không tìm thấy slug: ".implode(', ', $missing));
        }
        if ($rows->count() !== count($values)) {
            throw new \InvalidArgumentException("{$field} có slug không duy nhất.");
        }

        return $rows;
    }
}
