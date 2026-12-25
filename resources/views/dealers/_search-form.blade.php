@php
    $mode = $mode ?? 'full';
    $filters = $filters ?? [];
    $action = $action ?? route('dealers.index');
    $resetUrl = $resetUrl ?? $action;
    $brands = $brands ?? collect();
    $categories = $categories ?? collect();
    $services = $services ?? collect();
    $hiddenFields = $hiddenFields ?? [];
@endphp
<form method="GET" action="{{ $action }}" class="dealer-search-panel grid gap-3 rounded-2xl border border-surface-200 bg-white p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4 {{ $mode === 'compact' ? 'dealer-search-panel--compact' : '' }}" data-dealer-search data-dealer-search-mode="{{ $mode }}">
    @foreach($hiddenFields as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <label class="dealer-field text-sm font-medium text-surface-700">Tìm đại lý
        <input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" class="mt-1 w-full rounded-lg border-surface-300" type="search" inputmode="search" autocomplete="off" placeholder="Tên đại lý hoặc địa chỉ" aria-label="Tìm đại lý">
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Hệ địa chỉ
        <select name="scheme" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Hệ địa chỉ">
            <option value="current" @selected(($filters['scheme'] ?? 'current') === 'current')>Hiện hành</option>
            <option value="legacy" @selected(($filters['scheme'] ?? '') === 'legacy')>Địa chỉ cũ</option>
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Tỉnh/Thành
        <select name="province" data-selected="{{ $filters['province'] ?? '' }}" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Tỉnh hoặc thành phố">
            <option value="">Tất cả</option>
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700" data-legacy-only @if(($filters['scheme'] ?? 'current') !== 'legacy') hidden @endif>Quận/Huyện cũ
        <select name="district" data-selected="{{ $filters['district'] ?? '' }}" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Quận hoặc huyện cũ" @disabled(($filters['scheme'] ?? 'current') !== 'legacy')>
            <option value="">Tất cả</option>
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Phường/Xã
        <select name="ward" data-selected="{{ $filters['ward'] ?? '' }}" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Phường hoặc xã">
            <option value="">Tất cả</option>
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Thương hiệu
        <select name="brand" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Thương hiệu">
            <option value="">Tất cả</option>
            @foreach($brands as $item)<option value="{{ $item->id }}" @selected(($filters['brand'] ?? '') == $item->id)>{{ $item->name }}</option>@endforeach
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Dòng sản phẩm
        <select name="category" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Dòng sản phẩm">
            <option value="">Tất cả</option>
            @foreach($categories as $item)<option value="{{ $item->id }}" @selected(($filters['category'] ?? '') == $item->id)>{{ $item->name }}</option>@endforeach
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Dịch vụ
        <select name="service" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Dịch vụ">
            <option value="">Tất cả</option>
            @foreach($services as $item)<option value="{{ $item->id }}" @selected(($filters['service'] ?? '') == $item->id)>{{ $item->name }}</option>@endforeach
        </select>
    </label>
    <label class="dealer-field text-sm font-medium text-surface-700">Sắp xếp
        <select name="sort" class="mt-1 w-full rounded-lg border-surface-300" aria-label="Sắp xếp kết quả">
            @foreach(['featured'=>'Nổi bật','name'=>'Tên A–Z','rating'=>'Đánh giá cao'] as $value=>$label)<option value="{{ $value }}" @selected(($filters['sort'] ?? 'featured') === $value)>{{ $label }}</option>@endforeach
        </select>
    </label>
    <div class="dealer-search-actions flex flex-wrap items-end gap-3 sm:col-span-2 lg:col-span-4">
        <button type="submit" class="btn-primary px-5 py-2.5">Tìm đại lý</button>
        <a href="{{ $resetUrl }}" class="rounded-lg px-3 py-2.5 text-sm font-semibold text-primary-700 hover:bg-primary-50 hover:underline">Xóa bộ lọc</a>
    </div>
</form>
