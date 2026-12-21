<section class="border-y border-surface-200 bg-surface-50 py-10 sm:py-12 lg:py-16" data-homepage-dealers>
    <div class="container-main space-y-6" data-dealer-directory data-home-dealers data-nearby-url="{{ route('dealers.nearby') }}"
        data-location-url="{{ route('dealers.locations') }}" data-home-mode="{{ $homepageDealerMode }}">
        <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-primary-700">Đại lý & dịch vụ</p>
                <h2 class="mt-1 text-2xl font-bold text-surface-900 sm:text-3xl">{{ $homepageDealerTitle }}</h2>
                @if($homepageDealerSubtitle !== '')<p class="mt-2 max-w-2xl text-surface-600">{{ $homepageDealerSubtitle }}</p>@endif
            </div>
            <a href="{{ route('dealers.index') }}" class="shrink-0 text-sm font-semibold text-primary-700 hover:underline">Xem tất cả đại lý</a>
        </div>

        @include('dealers._search-form', [
            'mode' => 'compact',
            'filters' => $homepageDealerFilters,
            'brands' => $homepageDealerOptions['brands'],
            'categories' => $homepageDealerOptions['categories'],
            'services' => $homepageDealerOptions['services'],
            'action' => route('home'),
            'resetUrl' => route('home'),
            'hiddenFields' => ['limit' => $homepageDealerLimit, 'card_profile' => 'homepage'],
        ])

        @if($homepageDealerGeolocation)
            <div class="dealer-location-toolbar flex flex-wrap items-end gap-3 rounded-2xl border border-surface-200 bg-white p-4 shadow-sm">
                <button type="button" data-nearby class="btn-primary px-5 py-2.5">Tìm đại lý gần tôi</button>
                <label class="text-sm font-medium text-surface-700">Bán kính
                    <select data-radius class="mt-1 rounded-lg border-surface-300">
                        @foreach(config('dealers.radii') as $radius)
                            <option value="{{ $radius }}" @selected((int) $radius === $homepageDealerRadius)>{{ $radius }} km</option>
                        @endforeach
                        <option value="all">Không giới hạn</option>
                    </select>
                </label>
            </div>
        @endif

        <p data-location-status role="status" aria-live="polite" class="min-h-5 text-sm text-surface-600"></p>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p data-result-count class="text-sm text-surface-600">{{ $homepageDealers->count() }} đại lý</p>
            <button type="button" data-toggle-map class="rounded-lg border border-surface-300 px-3 py-2 text-sm font-medium" aria-expanded="false">Bản đồ / Danh sách</button>
        </div>
        <div data-directory-map hidden>
            <p class="mb-2 text-sm text-surface-600">Bản đồ hiển thị các đại lý trong danh sách hiện tại.</p>
            <x-dealer-map :markers="$homepageDealers->filter(fn ($d) => $d->latitude !== null && $d->longitude !== null)->map(fn ($d) => [
                    'id' => $d->id, 'name' => $d->name, 'latitude' => $d->latitude, 'longitude' => $d->longitude,
                    'address' => $d->full_address, 'url' => route('dealers.show', $d->slug),
                    'rating' => $d->average_rating, 'distance_km' => $d->distance_km,
                ])->values()->all()" />
        </div>
        <div data-dealer-pagination hidden></div>
        <div data-dealer-results>
            @include('dealers._cards', ['dealers' => $homepageDealers, 'cardOptions' => $homepageDealerCardOptions])
        </div>
    </div>
</section>
