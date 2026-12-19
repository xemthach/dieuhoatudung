<div class="space-y-4">
    <p class="text-sm text-gray-500">Bản nháp chỉ là đề xuất; kiểm tra nội dung và fact trước khi Apply.</p>
    @if (filled(data_get($job->output_meta, 'review_notes')))
        <p class="text-sm rounded border p-2">Ghi chú duyệt: {{ data_get($job->output_meta, 'review_notes') }}</p>
    @endif
    @foreach ((array) data_get($job->output_meta, 'fields', []) as $field)
        <section class="rounded-lg border p-3">
            <h3 class="font-semibold">{{ config('ai-dealer.fields.'.$field, $field) }}</h3>
            <p class="text-xs text-gray-500">{{ data_get($job->output_meta, 'snippets.'.$field) }}</p>
            <div class="prose max-w-none whitespace-pre-wrap">{{ data_get($job->output_meta, 'generated.'.$field, '') }}</div>
        </section>
    @endforeach
    <p class="text-xs text-gray-500">Provider: {{ $job->provider ?: 'local governed draft' }} / {{ $job->model ?: '—' }} · Research: {{ data_get($job->output_meta, 'research.status', 'not requested') }} · Tone: {{ data_get($job->output_meta, 'tone') }} · Length: {{ data_get($job->output_meta, 'length') }}</p>
</div>
