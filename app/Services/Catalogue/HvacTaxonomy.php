<?php

namespace App\Services\Catalogue;

use Illuminate\Validation\Rule;

final class HvacTaxonomy
{
    public const AXES = [
        'product_family' => ['air_conditioning', 'air_purification', 'ventilation', 'accessory', 'consumable', 'installation'],
        'product_kind' => ['equipment', 'component', 'set', 'system', 'service'],
        'system_family' => ['single_split', 'multi_split', 'vrf', 'packaged', 'air_purifier', 'erv', 'hrv', 'fresh_air', 'ventilation'],
        'component_role' => ['indoor', 'outdoor', 'panel', 'wired_controller', 'wireless_controller', 'receiver', 'central_controller', 'bms_gateway', 'wifi_kit', 'branch_joint', 'filter', 'other_accessory', 'purifier', 'ventilator', 'installation'],
        'form_factor' => ['wall_mounted', 'cassette', 'cassette_1_way', 'cassette_2_way', 'cassette_4_way', 'cassette_360', 'ducted', 'ducted_low_static', 'ducted_medium_static', 'ducted_high_static', 'ceiling_suspended', 'floor_standing', 'floor_console'],
        'sell_mode' => ['individual', 'included_only', 'complete_set', 'configurable', 'quote_only', 'service'],
    ];

    public const RELATIONS = [
        'REQUIRES', 'OPTIONAL_FOR', 'COMPATIBLE_WITH', 'INCLUDED_WITH', 'CONTROLLED_BY',
        'RECEIVER_FOR', 'PANEL_FOR', 'FILTER_FOR', 'REPLACES', 'PART_OF_SYSTEM',
    ];

    public const REQUIREDNESS = ['INCLUDED', 'REQUIRED_SEPARATE', 'OPTIONAL', 'CONDITIONAL'];

    public const DOCUMENT_TYPES = ['catalogue', 'datasheet', 'engineering_manual', 'compatibility_table', 'warranty_policy'];

    public const ADMIN_MACHINE_TYPES = [
        'wall_mounted', 'cassette', 'ducted', 'floor_standing', 'vrf', 'other',
    ];

    public static function fromAdminChoices(string $machineType, string $sellMode, ?string $role = null): array
    {
        if (! in_array($machineType, self::ADMIN_MACHINE_TYPES, true)) {
            self::reject('machine_type', 'Loại máy chưa được đăng ký trong registry.');
        }

        $formFactor = match ($machineType) {
            'wall_mounted' => 'wall_mounted',
            'cassette' => 'cassette',
            'ducted' => 'ducted',
            'floor_standing' => 'floor_standing',
            default => null,
        };
        $kind = match ($sellMode) {
            'complete_set' => 'set',
            'configurable' => 'system',
            default => 'equipment',
        };

        return self::normalize([
            'product_family' => 'air_conditioning',
            'product_kind' => $kind,
            'system_family' => $machineType === 'vrf' ? 'vrf' : 'single_split',
            'component_role' => $kind === 'equipment' ? ($role ?: 'indoor') : null,
            'form_factor' => $formFactor,
            'sell_mode' => $sellMode,
            'market_region' => 'VN',
        ]);
    }

    public static function normalize(array $attributes): array
    {
        $rules = [];
        foreach (self::AXES as $axis => $values) {
            $rules[$axis] = [in_array($axis, ['product_family', 'product_kind', 'sell_mode'], true) ? 'required' : 'nullable', Rule::in($values)];
        }
        $rules['market_region'] = ['nullable', 'regex:/^[A-Z]{2}$/D'];
        $axes = validator($attributes, $rules)->validate() + array_fill_keys(['system_family', 'component_role', 'form_factor', 'market_region'], null);

        $role = $axes['component_role'];
        [$family, $kind] = match ($role) {
            'indoor', 'outdoor' => ['air_conditioning', 'component'],
            'purifier' => ['air_purification', 'equipment'],
            'ventilator' => ['ventilation', 'equipment'],
            'filter' => ['consumable', 'component'],
            'installation' => ['installation', 'service'],
            null => [null, null],
            default => ['accessory', 'component'],
        };

        if ($family !== null && ($axes['product_family'] !== $family || $axes['product_kind'] !== $kind)) {
            self::reject('component_role', 'Vai trò không khớp với họ sản phẩm và loại mặt hàng.');
        }
        if ($role === null && in_array($axes['product_kind'], ['component', 'service'], true)) {
            self::reject('component_role', 'Mặt hàng này cần vai trò cụ thể.');
        }
        if ($axes['form_factor'] !== null && ($axes['product_family'] !== 'air_conditioning' || $role === 'outdoor')) {
            self::reject('form_factor', 'Kiểu lắp đặt này dành cho mặt hàng điều hòa hoặc dàn lạnh.');
        }
        if (($axes['sell_mode'] === 'complete_set' && $axes['product_kind'] !== 'set')
            || ($axes['sell_mode'] === 'configurable' && $axes['product_kind'] !== 'system')
            || ($axes['sell_mode'] === 'service' && $axes['product_kind'] !== 'service')) {
            self::reject('sell_mode', 'Hình thức bán không khớp với loại mặt hàng.');
        }

        return $axes;
    }

    public static function allowsRelation(object $subject, object $object, string $relation, string $requiredness): bool
    {
        $from = $subject->component_role;
        $to = $object->component_role;
        $equipment = ['indoor', 'outdoor', 'purifier', 'ventilator'];
        $controllers = ['wired_controller', 'wireless_controller', 'central_controller', 'bms_gateway', 'wifi_kit'];

        return match ($relation) {
            'PANEL_FOR' => $from === 'panel' && $to === 'indoor' && str_starts_with($object->form_factor ?? '', 'cassette'),
            'FILTER_FOR' => $from === 'filter' && in_array($to, $equipment, true),
            'RECEIVER_FOR' => $from === 'receiver' && $to === 'wireless_controller',
            'CONTROLLED_BY' => (in_array($from, $equipment, true) || $subject->product_kind === 'system') && in_array($to, $controllers, true),
            'REPLACES' => $from !== null && $from === $to,
            'PART_OF_SYSTEM' => $object->product_kind === 'system' && $from !== null,
            'INCLUDED_WITH' => $requiredness === 'INCLUDED' && $from !== null,
            'OPTIONAL_FOR' => $requiredness === 'OPTIONAL' && $from !== null,
            'REQUIRES' => in_array($requiredness, ['REQUIRED_SEPARATE', 'CONDITIONAL', 'INCLUDED'], true),
            'COMPATIBLE_WITH' => $requiredness === 'OPTIONAL',
            default => false,
        };
    }

    public static function warrantyScopes(object $taxonomy): array
    {
        $owner = $taxonomy->component_role ?? $taxonomy->product_kind;
        return array_values(array_unique([$owner, ...match ($owner) {
            'outdoor' => ['compressor'],
            'installation' => ['labor'],
            default => [],
        }]));
    }

    public static function reject(string $field, string $message): never
    {
        throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);
    }
}
