<div class="space-y-4">
    <p class="text-sm text-gray-500">Bản nháp chỉ là đề xuất; kiểm tra nội dung và fact trước khi Apply.</p>
    @foreach ((array) data_get($job->output_meta, 'fields', []) as $field)
        <section class="rounded-lg border p-3">
            <h3 class="font-semibold">{{ $field }}</h3>
            <div class="prose max-w-none">{!! e(data_get($job->output_meta, 'generated.'.$field, '')) !!}</div>
        </section>
    @endforeach
    <p class="text-xs text-gray-500">Provider: {{ $job->provider ?: 'local governed draft' }} / {{ $job->model ?: '—' }} · Research: {{ data_get($job->output_meta, 'research.status', 'not requested') }}</p>
</div>
