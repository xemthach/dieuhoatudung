<?php

namespace App\Services\Catalogue;

final class HvacAttributes
{
    public const DEFINITIONS = [
        'cadr' => ['CADR', 'number', 'm³/h', ['purifier']],
        'recommended_area' => ['Diện tích khuyến nghị', 'number', 'm²', ['purifier']],
        'area_test_basis' => ['Cơ sở đo diện tích', 'text', null, ['purifier']],
        'filter_type' => ['Loại màng lọc', 'text', null, ['purifier', 'filter', 'indoor', 'ventilator']],
        'filter_model' => ['Model màng lọc được công bố', 'text', null, ['purifier', 'filter', 'indoor', 'ventilator']],
        'hepa_claim' => ['Cấp lọc HEPA công bố', 'text', null, ['purifier', 'filter', 'indoor']],
        'pm_sensors' => ['Cảm biến PM', 'text', null, ['purifier']],
        'gas_odor_sensor' => ['Cảm biến khí/mùi', 'text', null, ['purifier']],
        'noise' => ['Độ ồn công bố', 'text', 'dB(A)', ['purifier', 'indoor', 'outdoor', 'ventilator']],
        'power' => ['Công suất điện', 'number', 'W', ['purifier', 'ventilator', 'system']],
        'dimensions' => ['Kích thước công bố', 'text', 'mm', ['purifier', 'indoor', 'outdoor', 'panel', 'filter', 'ventilator']],
        'weight' => ['Khối lượng', 'number', 'kg', ['purifier', 'indoor', 'outdoor', 'panel', 'filter', 'ventilator']],
        'humidification' => ['Tạo ẩm', 'boolean', null, ['purifier']],
        'ion' => ['Công nghệ ion', 'text', null, ['purifier', 'indoor']],
        'uv' => ['Công nghệ UV', 'text', null, ['purifier', 'indoor', 'ventilator']],
        'wifi' => ['Wi-Fi tích hợp', 'boolean', null, ['purifier', 'indoor', 'wired_controller', 'central_controller']],
        'filter_replacement_interval' => ['Chu kỳ thay lọc', 'text', null, ['purifier', 'filter', 'ventilator']],
        'air_cleaning_capability' => ['Chức năng làm sạch không khí', 'text', null, ['indoor', 'air_conditioning']],
        'airflow' => ['Lưu lượng không khí', 'text', 'm³/h', ['indoor', 'ventilator']],
        'external_static_pressure' => ['Áp suất tĩnh ngoài', 'text', 'Pa', ['indoor', 'ventilator']],
        'compressor' => ['Máy nén', 'text', null, ['outdoor']],
        'refrigerant' => ['Môi chất lạnh', 'text', null, ['outdoor', 'system']],
        'panel_model' => ['Model mặt nạ', 'text', null, ['panel']],
        'panel_color' => ['Màu mặt nạ', 'text', null, ['panel']],
        'controller_type' => ['Loại điều khiển', 'text', null, ['wired_controller', 'wireless_controller', 'central_controller']],
        'protocol' => ['Giao thức', 'text', null, ['wired_controller', 'wireless_controller', 'receiver', 'central_controller', 'bms_gateway', 'wifi_kit']],
        'controller_features' => ['Tính năng điều khiển', 'text', null, ['wired_controller', 'wireless_controller', 'central_controller', 'bms_gateway', 'wifi_kit']],
        'matched_capacity_btu' => ['Công suất lạnh tổ hợp', 'number', 'BTU/h', ['system']],
        'matched_performance' => ['Hiệu năng tổ hợp', 'text', null, ['system']],
        'heat_recovery_efficiency' => ['Hiệu suất thu hồi nhiệt', 'text', '%', ['ventilator']],
    ];

    public static function normalize(string $code, mixed $value): mixed
    {
        $definition = self::DEFINITIONS[$code] ?? null;
        if ($definition === null) {
            HvacTaxonomy::reject('attribute_code', 'Thuộc tính chưa được định nghĩa.');
        }

        return match ($definition[1]) {
            'number' => is_numeric($value) && is_finite((float) $value) && (float) $value > 0
                ? $value + 0 : HvacTaxonomy::reject('value', 'Cần nhập giá trị số dương.'),
            'boolean' => is_bool($value) ? $value : HvacTaxonomy::reject('value', 'Cần nhập giá trị boolean.'),
            'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 1000
                ? trim($value) : HvacTaxonomy::reject('value', 'Cần nhập giá trị theo tài liệu nguồn.'),
        };
    }
}
