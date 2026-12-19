@props(['product', 'hvac'])

@php
    $bundle = $hvac['bundle'];
    $variant = $hvac['variant'] ?? null;
    $labels = [
        'INCLUDED' => 'Bao gồm',
        'REQUIRED_SEPARATE' => 'Bắt buộc mua riêng',
        'OPTIONAL' => 'Tùy chọn',
        'CONDITIONAL' => 'Bắt buộc theo điều kiện',
    ];
    $roleLabels = [
        'indoor' => 'Dàn lạnh',
        'outdoor' => 'Dàn nóng',
        'panel' => 'Mặt nạ / Panel',
        'wired_controller' => 'Bộ điều khiển có dây',
        'wireless_controller' => 'Điều khiển không dây',
        'receiver' => 'Bộ nhận tín hiệu',
        'central_controller' => 'Điều khiển trung tâm',
        'bms_gateway' => 'Gateway BMS',
        'wifi_kit' => 'Bộ Wi-Fi',
        'branch_joint' => 'Chia gas / Branch joint',
        'drain_kit' => 'Bộ xả nước',
        'filter' => 'Lọc gió',
        'ventilator' => 'Thiết bị thông gió',
        'other_accessory' => 'Phụ kiện khác',
    ];
    $rows = $bundle['items'] ?? $hvac['configuration'];
    $priceResolver = app(\App\Services\Catalogue\HvacProductView::class);
@endphp

@if($rows->isNotEmpty() || $hvac['relations']->isNotEmpty() || $bundle || $variant)
    <section class="mt-6 rounded-xl border border-surface-200 bg-surface-50 p-4" aria-labelledby="hvac-configuration-heading">
        <h2 id="hvac-configuration-heading" class="font-semibold text-surface-900">
            {{ $bundle ? 'Thành phần bộ bán' : ($variant ? 'Biến thể và thành phần tương thích' : 'Thành phần và tương thích') }}
        </h2>
        @if($variant)
            <div class="mt-3 rounded-lg border border-primary-200 bg-primary-50 p-3" aria-label="Nhóm biến thể sản phẩm">
                <p class="text-sm font-semibold text-surface-900">{{ $variant['name'] }} · {{ $variant['axis'] }}</p>
                <p class="mt-1 text-sm text-surface-700">Lựa chọn hiện tại: {{ $variant['label'] }}</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach($variant['members'] as $member)
                        <a href="{{ route('product.show', $member['product']->slug) }}"
                           class="rounded-md border px-3 py-2 text-sm {{ $member['product']->is($product) ? 'border-primary-600 bg-primary-600 text-white' : 'border-surface-300 bg-white text-surface-800' }}"
                           @if($member['product']->is($product)) aria-current="page" @endif>
                            {{ $member['label'] }} · {{ $member['product']->model_code }}
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
        @if($bundle)
            <p class="mt-2 text-sm text-surface-700">
                {{ !$bundle['complete'] ? 'Cấu hình bộ đang chờ xác minh.' : ($bundle['stock'] === null ? 'Tồn bộ đang chờ xác nhận.' : 'Tồn bộ: '.$bundle['stock']) }}
            </p>
            @if($bundle['complete'] && ($bundle['set_price'] ?? null) !== null)
                <p class="mt-1 text-sm font-semibold text-surface-900">
                    Giá bộ: {{ number_format($bundle['set_price']) }}₫
                    · {{ ($bundle['price_includes_vat'] ?? false) ? 'Đã gồm VAT' : 'Chưa gồm VAT' }}
                </p>
            @elseif(($bundle['pricing_mode'] ?? null) === 'QUOTE_ONLY')
                <p class="mt-1 text-sm font-semibold text-surface-900">Giá bộ: Liên hệ báo giá</p>
            @endif
        @endif
        @foreach($rows->groupBy('requiredness') as $requiredness => $items)
            <h3 class="mt-4 text-sm font-semibold text-surface-800">{{ $labels[$requiredness] }}</h3>
            <ul class="mt-1 space-y-2 text-sm text-surface-700">
                @foreach($items as $item)
                    <li class="rounded-lg border border-surface-200 bg-white p-3">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <a href="{{ route('product.show', $item['product']->slug) }}" class="font-medium text-primary-700 underline">
                                {{ $item['product']->model_code }}
                            </a>
                            @if($item['component_role'] ?? null)
                                <span class="rounded-full bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700">
                                    {{ $roleLabels[$item['component_role']] ?? $item['component_role'] }}
                                </span>
                            @endif
                            <span>× {{ $item['quantity'] }}</span>
                        </div>
                        @php($itemPrice = $item['price'] ?? $priceResolver->itemPrice($item['product']))
                        @if($itemPrice)
                            <span>· Giá lẻ {{ number_format($itemPrice) }}₫</span>
                        @endif
                        @if(array_key_exists('stock', $item))
                            <span>· {{ $item['stock'] === null ? 'Tồn chưa xác nhận' : 'Tồn '.$item['stock'] }}</span>
                        @endif
                        @if($item['evidence'])
                            <a href="{{ $item['evidence']['official_url'] }}" class="ml-1 underline" rel="noopener">{{ $item['evidence']['page_or_table'] }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endforeach
        @if($rows->contains('requiredness', 'REQUIRED_SEPARATE'))
            <p class="mt-3 text-sm text-surface-600">Phạm vi giao hàng không bao gồm các mục mua riêng.</p>
        @endif
        @php($related = $hvac['relations']->reject(fn ($edge) => $rows->contains(fn ($row) => $row['product']->is($edge['product']))))
        @if($related->isNotEmpty())
            <h3 class="mt-4 text-sm font-semibold text-surface-800">Quan hệ đã xác minh</h3>
            <ul class="mt-1 space-y-2 text-sm text-surface-700">
                @foreach($related as $edge)
                    <li>
                        <a href="{{ route('product.show', $edge['product']->slug) }}" class="font-medium text-primary-700 underline">{{ $edge['product']->model_code }}</a>
                        <span>· {{ __('hvac.relations.'.$edge['relation'], locale: 'vi') }}</span>
                        @if($edge['condition_model'])
                            <span>· Khi chọn {{ $edge['condition_model'] }}</span>
                        @endif
                        <a href="{{ $edge['evidence']['official_url'] }}" class="ml-1 underline" rel="noopener">{{ $edge['evidence']['page_or_table'] }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
        @if($hvac['configuration']->isNotEmpty() && !$bundle)
            <form method="GET" action="{{ route('quote.index') }}" class="mt-4 space-y-2" aria-label="Chọn cấu hình báo giá">
                <input type="hidden" name="product" value="{{ $product->slug }}">
                @foreach($hvac['configuration']->where('requiredness', 'OPTIONAL') as $item)
                    <label class="flex min-h-11 items-center gap-2 text-sm text-surface-800">
                        <input type="checkbox" name="configuration_items[]" value="{{ $item['product']->id }}">
                        Thêm {{ $item['product']->model_code }}
                    </label>
                @endforeach
                <button type="submit" class="btn-primary min-h-11 px-4 py-2 text-sm">Xem cấu hình và yêu cầu báo giá</button>
            </form>
        @elseif($bundle && $bundle['complete'])
            <a href="{{ route('quote.index', ['product' => $product->slug]) }}" class="btn-primary mt-4 inline-flex px-4 py-2 text-sm">Yêu cầu báo giá trọn bộ</a>
        @endif
    </section>
@endif
