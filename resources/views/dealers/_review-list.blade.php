<div class="dealer-review-list space-y-4 rounded-2xl border border-surface-200 bg-white p-5 sm:p-6" data-dealer-review-list>
    <div>
        <p class="text-sm font-semibold uppercase tracking-wide text-primary-700">Phản hồi công khai</p>
        <h2 class="mt-1 text-xl font-bold text-surface-900">Đánh giá đại lý</h2>
        <p class="mt-1 text-sm text-surface-600">Đánh giá được hiển thị sau khi được kiểm duyệt.</p>
    </div>
    @if(session('dealer_review_success'))
        <p role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-emerald-800">{{ session('dealer_review_success') }}</p>
    @endif
    @if($errors->any())
        <p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800">{{ $errors->first() }}</p>
    @endif
    @if($dealer->reviews_visible)
        @if($dealer->review_count > 0)
            <div class="grid gap-2 border-b border-surface-100 pb-4" aria-label="Phân bố đánh giá">
                @foreach(range(5, 1) as $star)
                    <div class="flex items-center gap-3 text-sm">
                        <span class="w-12 shrink-0">{{ $star }} sao</span>
                        <progress class="h-2 min-w-0 flex-1 accent-amber-500" max="{{ max(1, $dealer->review_count) }}" value="{{ $ratingDistribution[$star] ?? 0 }}" aria-label="{{ $star }} sao"></progress>
                        <span class="w-6 text-right">{{ $ratingDistribution[$star] ?? 0 }}</span>
                    </div>
                @endforeach
            </div>
        @endif
        <p class="text-sm text-surface-600">{{ $dealer->review_count ? number_format($dealer->average_rating, 1, ',', '.').'/5 · '.$dealer->review_count.' đánh giá' : 'Chưa có đánh giá công khai.' }}</p>
        @forelse($reviews as $review)
            <article class="rounded-xl border border-surface-200 p-4">
                <p class="flex items-center gap-2 font-semibold text-surface-900"><x-heroicon-s-star class="h-4 w-4 text-amber-500" />{{ $review->customer_name }} · {{ $review->rating }}/5</p>
                @if($review->title)<h3 class="mt-2 font-semibold">{{ $review->title }}</h3>@endif
                <p class="mt-2 leading-6 text-surface-700">{{ $review->content }}</p>
            </article>
        @empty
            <p class="rounded-lg bg-surface-50 p-4 text-sm text-surface-600">Hãy là người đầu tiên gửi đánh giá.</p>
        @endforelse
        {{ $reviews->links() }}
    @endif
</div>
