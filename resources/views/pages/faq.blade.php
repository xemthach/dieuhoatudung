@php
    $defaults = [
        'page_size' => 12,
        'initial_limit' => 6,
        'first_open' => false,
        'search_enabled' => true,
        'highlight_enabled' => true,
        'feedback_enabled' => false,
        'debounce_ms' => 300,
        'schema_enabled' => true,
    ];
    if (! isset($faqSettings) || ! is_array($faqSettings)) {
        $faqSettings = class_exists(\App\Services\Faq\FaqSettings::class)
            ? app(\App\Services\Faq\FaqSettings::class)->forModule('global')
            : [];
    }
    $faqSettings = array_merge($defaults, is_array($faqSettings) ? $faqSettings : []);
    $whitelist = ['q', 'topic', 'sort', 'context', 'context_id'];
    $criteria = $criteria ?? [];
    if (! is_array($criteria) || $criteria === []) {
        $criteria = [];
        foreach ($whitelist as $key) {
            $value = request()->query($key);
            if ($value !== null && $value !== '') {
                $criteria[$key] = $value;
            }
        }
    }
    $criteria = array_intersect_key($criteria, array_flip($whitelist));
    $q = (string) ($criteria['q'] ?? '');
    $firstOpen = filter_var($faqSettings['first_open'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $searchEnabled = filter_var($faqSettings['search_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $highlightEnabled = filter_var($faqSettings['highlight_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $schemaEnabled = filter_var($faqSettings['schema_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $isPaginator = $faqs instanceof \Illuminate\Contracts\Pagination\Paginator;
    $queryForLinks = array_filter($criteria, fn ($value) => $value !== null && $value !== '');
    $topics = $topics ?? collect();
    $resultCount = $isPaginator ? $faqs->total() : $faqs->count();
@endphp

<x-layouts.app seo-title="Câu Hỏi Thường Gặp Về Điều Hòa" :canonical="$canonical ?? route('faq.dieu-hoa')" :robots="$robots ?? 'index,follow'">
    <div
        class="container-main py-12"
        data-faq-hub
        data-faq-enhanced="{{ ! empty($faqSettings['enabled']) ? 'true' : 'false' }}"
        data-faq-root
        data-first-open="{{ $firstOpen ? 'true' : 'false' }}"
        data-search-enabled="{{ $searchEnabled ? 'true' : 'false' }}"
        data-debounce-ms="{{ (int) ($faqSettings['debounce_ms'] ?? 300) }}"
    >
        <h1 class="text-3xl font-bold mb-8">Câu Hỏi Thường Gặp</h1>

        @if($searchEnabled)
            <form
                method="GET"
                action="{{ route('faq.dieu-hoa') }}"
                class="mb-8 max-w-3xl space-y-3"
                data-faq-search-form
            >
                <div class="flex flex-col gap-3 sm:flex-row">
                    <label class="block flex-1 text-sm font-medium text-surface-700">
                        Tìm câu hỏi
                        <input
                            type="search"
                            name="q"
                            value="{{ $q }}"
                            maxlength="200"
                            autocomplete="off"
                            data-faq-search-input
                            class="mt-1 w-full rounded-lg border border-surface-300 px-3 py-2 text-base"
                            placeholder="Nhập từ khóa…"
                        >
                    </label>
                    @if($topics instanceof \Illuminate\Support\Collection && $topics->isNotEmpty())
                        <label class="block text-sm font-medium text-surface-700 sm:w-48">
                            Chủ đề
                            <select name="topic" class="mt-1 w-full rounded-lg border border-surface-300 px-3 py-2 text-base">
                                <option value="">Tất cả</option>
                                @foreach($topics as $topic)
                                    @php
                                        $topicValue = is_object($topic) ? ($topic->slug ?? $topic->id ?? '') : (string) $topic;
                                        $topicLabel = is_object($topic) ? ($topic->name ?? $topic->label ?? $topicValue) : (string) $topic;
                                    @endphp
                                    <option value="{{ $topicValue }}" @selected((string) ($criteria['topic'] ?? '') === (string) $topicValue)>{{ $topicLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label class="block text-sm font-medium text-surface-700 sm:w-44">
                        Sắp xếp
                        <select name="sort" class="mt-1 w-full rounded-lg border border-surface-300 px-3 py-2 text-base">
                            <option value="" @selected(($criteria['sort'] ?? '') === '')>Mặc định</option>
                            <option value="relevance" @selected(($criteria['sort'] ?? '') === 'relevance')>Liên quan</option>
                            <option value="newest" @selected(($criteria['sort'] ?? '') === 'newest')>Mới nhất</option>
                        </select>
                    </label>
                </div>
                @foreach(['context', 'context_id'] as $hidden)
                    @if(filled($criteria[$hidden] ?? null))
                        <input type="hidden" name="{{ $hidden }}" value="{{ $criteria[$hidden] }}">
                    @endif
                @endforeach
                <button type="submit" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white">Tìm kiếm</button>
            </form>
        @endif

        <p class="sr-only" data-faq-status role="status" aria-live="polite"></p>

        <div data-faq-results data-total="{{ $resultCount }}" class="max-w-3xl">
            @if($faqs->isNotEmpty())
                <p class="mb-4 text-sm text-surface-600" data-faq-count>
                    {{ $q !== '' ? 'Tìm thấy '.$resultCount.' câu hỏi' : $resultCount.' câu hỏi' }}
                </p>
                <div class="space-y-4">
                    @foreach($faqs as $index => $faq)
                        <x-faq-item
                            :faq="$faq"
                            :open="$firstOpen && $index === 0 && $q === ''"
                            :query="$q"
                            :highlight="$highlightEnabled"
                            :show-snippet="$q !== ''"
                        />
                    @endforeach
                </div>

                @if($isPaginator && $faqs->hasPages())
                    <nav class="mt-8 hidden sm:block" aria-label="Phân trang câu hỏi">
                        {{ $faqs->appends($queryForLinks)->links() }}
                    </nav>
                    <nav class="mt-8 sm:hidden" aria-label="Phân trang câu hỏi">
                        {{ $faqs->appends($queryForLinks)->links('pagination::simple-tailwind') }}
                    </nav>
                @endif
            @else
                <div class="rounded-xl border border-surface-200 bg-white py-12 text-center">
                    <p class="text-surface-600">Không tìm thấy câu hỏi phù hợp.</p>
                </div>
            @endif
        </div>
    </div>

    @if($schemaEnabled && setting('seo.enable_schema', true) && setting('seo.enable_faq_schema', true))
        @push('schema')
            {!! \App\Services\Schema\SchemaService::toScript(app(\App\Services\Schema\SchemaService::class)->faqPage($faqs)) !!}
        @endpush
    @endif
</x-layouts.app>
