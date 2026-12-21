<x-layouts.app :seo-title="$seo->getTitle()" :seo-description="$seo->getDescription()" :canonical="$seo->getCanonical()" :robots="$seo->getRobots()" :og-image="$seo->getOgImage()">
<section class="py-8">
<div class="container-main space-y-6" data-dealer-directory data-nearby-url="{{ route('dealers.nearby') }}" data-location-url="{{ route('dealers.locations') }}">
    <h1 class="text-2xl font-bold">{{ $region ? 'Đại lý tại '.$region->full_name : 'Tìm đại lý' }}</h1>
    @if($region?->introduction)<p>{{ $region->introduction }}</p>@endif
    @if($errors->any())<p class="text-red-700" role="alert">{{ $errors->first() }}</p>@endif
    @include('dealers._search-form', ['mode' => 'full', 'filters' => $filters, 'brands' => $brands, 'categories' => $categories, 'services' => $services, 'action' => route('dealers.index'), 'resetUrl' => route('dealers.index')])
    <div class="dealer-location-toolbar flex flex-wrap items-end gap-3 rounded-2xl border border-surface-200 bg-white p-4 shadow-sm">
        <button type="button" data-nearby class="btn-primary px-5 py-2.5">Tìm đại lý gần tôi</button>
        <label class="text-sm font-medium text-surface-700">Bán kính<select data-radius class="ml-2 rounded-lg border-surface-300">@foreach(config('dealers.radii') as $radius)<option value="{{ $radius }}" @selected($radius===20)>{{ $radius }} km</option>@endforeach<option value="all">Không giới hạn</option></select></label>
        <button type="button" data-toggle-map class="rounded-lg border border-surface-300 px-4 py-2 font-semibold text-surface-800 hover:bg-surface-50" aria-expanded="false">Bản đồ / Danh sách</button>
    </div>
    <p data-location-status role="status" aria-live="polite" class="min-h-5 text-sm text-surface-600"></p>
    <p data-result-count class="text-sm font-medium text-surface-700">{{ $dealers->total() }} đại lý</p>
    <div data-directory-map hidden>
        <p class="mb-2 text-sm">Bản đồ hiển thị đại lý có tọa độ trong kết quả hiện tại.</p>
        <x-dealer-map :markers="$dealers->filter(fn($d)=>$d->latitude !== null && $d->longitude !== null)->map(fn($d)=>app(\App\Http\Controllers\DealerController::class)->marker($d))->values()->all()" />
    </div>
    <div data-dealer-results>@include('dealers._cards')</div>
    <div data-dealer-pagination>{{ $dealers->links() }}</div>
    @if($regions->isNotEmpty())
    <section class="space-y-3"><h2 class="text-xl font-semibold text-surface-900">Đại lý theo khu vực</h2><div class="flex flex-wrap gap-3">
        @foreach($regions as $unit)
            @php
                $target = array_replace($filters, [$unit->kind=>$unit->id]);
                if($unit->kind==='province') unset($target['district'],$target['ward']);
                if($unit->kind==='district') unset($target['ward']);
            @endphp
            @php
                $regionUrl = route('dealers.index',$target);
                if(array_diff(array_keys($filters),['scheme','province','district']) === []) {
                    if($unit->kind === 'province') $regionUrl = $unit->scheme === 'current'
                        ? route('dealers.region',$unit->slug) : route('dealers.legacy-region',$unit->slug);
                    if($unit->kind === 'district') $regionUrl = route('dealers.legacy-region',[$unit->parent->slug,$unit->slug]);
                }
            @endphp
            <a class="rounded-xl border border-surface-200 bg-white px-3 py-2 text-sm font-medium text-surface-700 transition hover:border-primary-300 hover:bg-primary-50 hover:text-primary-800" href="{{ $regionUrl }}">{{ $unit->full_name }} ({{ $unit->dealer_count }})</a>
        @endforeach
    </div></section>
    @endif
</div>
</section>
</x-layouts.app>
