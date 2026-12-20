<div class="space-y-4">
    <p class="text-sm text-gray-500">Bản nháp chưa xuất bản. Ảnh minh họa được phân biệt với ảnh của Product.</p>
    <article class="content-studio-preview">
        <h1>{{ $studio['outline']['title'] ?? 'Bản nháp' }}</h1>
        {!! app(\App\Services\Content\RichHtmlSanitizer::class)->sanitize($studio['rendered_html'] ?? '') !!}
    </article>
    <details class="rounded-lg border p-3 text-sm">
        <summary>Nguồn ảnh và model AI</summary>
        <ul class="mt-2 space-y-2">
            @foreach ($studio['sections'] ?? [] as $section)
                @if ($image = $section['image'] ?? null)
                    <li>{{ $section['heading'] }}: {{ $image['classification'] }} · {{ $image['source'] }} · {{ $image['permission'] }} · Media #{{ $image['media_id'] }}</li>
                @elseif (($section['image_status'] ?? '') === 'unavailable')
                    <li>{{ $section['heading'] }}: chưa có ảnh phù hợp đã xác minh.</li>
                @endif
            @endforeach
            @foreach ($studio['steps'] ?? [] as $step)
                <li>{{ $step['operation'] }}: {{ $step['provider'] ?? '—' }} / {{ $step['model'] ?? '—' }} · {{ $step['tokens'] ?? 0 }} token</li>
            @endforeach
        </ul>
    </details>
</div>
