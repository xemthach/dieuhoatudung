@php
    $cardOptions = array_merge([
        'address'=>true, 'contact'=>true, 'logo' => true, 'verified' => true, 'distance' => true, 'rating' => true, 'review_count' => true,
        'brands' => true, 'categories' => true, 'services' => true, 'phone' => true,
        'brand_style' => 'logo_name', 'product_line_style' => 'icon_badge', 'service_style' => 'icon_badge',
        'card_style' => 'standard', 'max_brands' => 4, 'max_product_lines' => 4, 'max_services' => 4,
    ], $cardOptions ?? []);
@endphp
<div class="dealer-card-grid grid min-w-0 gap-4 sm:grid-cols-2 xl:grid-cols-3">
@forelse($dealers as $dealer)
    @include('dealers._card', ['dealer' => $dealer, 'cardOptions' => $cardOptions])
@empty
    <div class="dealer-empty-state rounded-2xl border border-dashed border-surface-300 bg-white p-8 text-center sm:col-span-2 xl:col-span-3">
        <x-heroicon-o-building-storefront class="mx-auto h-10 w-10 text-surface-400" aria-hidden="true" />
        <p class="mt-3 font-semibold text-surface-800">Không tìm thấy đại lý phù hợp.</p>
        <p class="mt-1 text-sm text-surface-600">Bạn có thể đổi bộ lọc hoặc bán kính để xem kết quả khác.</p>
    </div>
@endforelse
</div>
