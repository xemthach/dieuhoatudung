@props([
    'faqs',
    'title' => 'Câu Hỏi Thường Gặp',
    'entity' => null, // Used for schema, optional
    'skipSchema' => false, // Skip schema generation when parent handles it
    'faqSettings' => null,
    'module' => 'global',
    'query' => '',
    'highlight' => null,
])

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
    if (! is_array($faqSettings) && class_exists(\App\Services\Faq\FaqSettings::class)) {
        $faqSettings = app(\App\Services\Faq\FaqSettings::class)->forModule($module ?? 'global');
    }
    $faqSettings = array_merge($defaults, is_array($faqSettings) ? $faqSettings : []);
    $limit = (int) ($faqSettings['initial_limit'] ?? 0);
    $visibleFaqs = $limit > 0 ? $faqs->take($limit) : $faqs;
    $firstOpen = filter_var($faqSettings['first_open'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $highlightEnabled = $highlight ?? filter_var($faqSettings['highlight_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $schemaEnabled = filter_var($faqSettings['schema_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
@endphp

@if($visibleFaqs->isNotEmpty())
    <section
        class="border-t border-surface-200 bg-surface-50 py-8 lg:py-12"
        data-faq-root
        data-first-open="{{ $firstOpen ? 'true' : 'false' }}"
    >
        <div class="container-main">
            <x-section-heading :title="$title" />
            <div class="mx-auto mt-6 max-w-3xl space-y-3">
                @foreach($visibleFaqs as $index => $faq)
                    <x-faq-item
                        :faq="$faq"
                        :open="$firstOpen && $index === 0"
                        :query="$query"
                        :highlight="$highlightEnabled"
                    />
                @endforeach
            </div>
        </div>
    </section>

    @if(! $skipSchema && $schemaEnabled && setting('seo.enable_schema', true) && setting('seo.enable_faq_schema', true))
    @push('schema')
        {!! \App\Services\Schema\SchemaService::toScript(app(\App\Services\Schema\SchemaService::class)->faqPage($visibleFaqs)) !!}
    @endpush
    @endif
@endif
