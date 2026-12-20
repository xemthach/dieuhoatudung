{{-- FAQ Section --}}
@if(isset($faqs) && $faqs->isNotEmpty())
<section class="border-t border-surface-200 bg-surface-50 py-12 lg:py-16" id="landing-faq">
    <div class="container-main">
        <x-section-heading
            :title="$section->title ?? 'Câu Hỏi Thường Gặp'"
            :subtitle="$section->subtitle ?? ''"
        />
        <div class="mx-auto mt-8 max-w-3xl space-y-3">
            @foreach($faqs as $index => $faq)
                <x-faq-item :faq="$faq" :open="$index === 0" />
            @endforeach
        </div>
    </div>
</section>
@endif

@if(isset($faqs) && $faqs->isNotEmpty())
@push('schema')
{!! \App\Services\Schema\SchemaService::toScript(app(\App\Services\Schema\SchemaService::class)->faqPage($faqs)) !!}
@endpush
@endif
