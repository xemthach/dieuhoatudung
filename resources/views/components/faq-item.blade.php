@props([
    'faq',
    'open' => false,
    'query' => '',
    'highlight' => false,
    'showSnippet' => false,
])

@php
    $faqId = (int) ($faq->id ?? 0);
    $domId = $faqId > 0 ? 'faq-'.$faqId : 'faq-'.substr(md5((string) ($faq->question ?? '')), 0, 8);
    $panelId = $domId.'-answer';
    $triggerId = $domId.'-trigger';
    $question = (string) ($faq->question ?? '');
    $answer = (string) ($faq->answer ?? '');
    $query = is_string($query) ? $query : '';
    $highlightQuestion = $highlight && $query !== '' && class_exists(\App\Services\Faq\FaqHighlighter::class);
    $questionHtml = $highlightQuestion
        ? app(\App\Services\Faq\FaqHighlighter::class)->highlight($question, $query)
        : e($question);
    $snippet = $showSnippet && $query !== ''
        ? \Illuminate\Support\Str::limit(strip_tags($answer), 240)
        : '';
@endphp

<div
    id="{{ $domId }}"
    data-faq-item
    data-faq-open="{{ $open ? 'true' : 'false' }}"
    {{ $attributes->merge(['class' => 'rounded-xl border border-surface-200 bg-white transition-all duration-200']) }}
>
    <h2 class="m-0 text-inherit font-inherit">
        <button
            type="button"
            id="{{ $triggerId }}"
            class="flex w-full items-center justify-between px-5 py-4 text-left"
            aria-expanded="true"
            aria-controls="{{ $panelId }}"
            data-faq-trigger
        >
            <span class="text-sm font-semibold text-surface-800 sm:text-base">{!! $questionHtml !!}</span>
            <svg
                class="h-5 w-5 flex-shrink-0 text-surface-400 transition-transform duration-200"
                data-faq-icon
                fill="none" stroke="currentColor" viewBox="0 0 24 24"
                aria-hidden="true"
            >
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
    </h2>

    @if($snippet !== '')
        <p class="px-5 pb-2 text-sm text-surface-500">{!! $highlightQuestion ? app(\App\Services\Faq\FaqHighlighter::class)->highlight($snippet, $query) : e($snippet) !!}</p>
    @endif

    <div
        id="{{ $panelId }}"
        role="region"
        aria-labelledby="{{ $triggerId }}"
        data-faq-panel
    >
        <div class="border-t border-surface-100 px-5 py-4 text-sm leading-relaxed text-surface-600">
            {!! nl2br(e($answer)) !!}
        </div>
        @if($faqId > 0 && app(\App\Services\Faq\FaqSettings::class)->forModule()['feedback_enabled'])
            <form method="POST" action="{{ route('faq.feedback', $faqId) }}" class="border-t border-surface-100 px-5 py-3 text-sm">
                @csrf
                <span>Thông tin này có hữu ích không?</span>
                <button type="submit" name="helpful" value="1" class="ml-3 underline">Có</button>
                <button type="submit" name="helpful" value="0" class="ml-3 underline">Không</button>
            </form>
        @endif
    </div>
</div>
