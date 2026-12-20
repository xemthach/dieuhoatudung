<x-filament-panels::page>
    @php
        $sections = [
            'overview' => 'Tổng quan',
            'topics' => 'Chủ đề',
            'analytics' => 'Phân tích tìm kiếm',
            'zero-result' => 'Zero-result',
            'candidates' => 'Ứng viên AI',
            'duplicates' => 'Trùng nội dung',
            'feedback' => 'Phản hồi',
            'settings' => 'Cài đặt',
        ];
    @endphp

    <nav class="flex flex-wrap gap-2" aria-label="FAQ control sections">
        @foreach($sections as $key => $label)
            <x-filament::button
                size="sm"
                :color="$this->section === $key ? 'primary' : 'gray'"
                wire:click="setSection('{{ $key }}')"
                type="button"
            >{{ $label }}</x-filament::button>
        @endforeach
    </nav>

    @if($this->section === 'overview')
        <x-filament::section heading="Tổng quan FAQ" description="Đếm trực tiếp từ bảng faqs. Không phải biểu đồ.">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach($this->overviewCounts() as $label => $count)
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                        <div class="text-sm text-gray-500">{{ $label }}</div>
                        <div class="mt-1 text-2xl font-semibold">{{ number_format($count) }}</div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if($this->section === 'topics')
        <x-filament::section heading="Chủ đề" description="faq_topics / faq_topic. Tạo chủ đề cần faq.create.">
            @if(auth()->user()?->can('faq.create'))
                <form wire:submit="createTopic" class="mb-4 flex gap-2">
                    <input wire:model="topicName" class="fi-input block w-full rounded-lg border-gray-300" placeholder="Tên chủ đề">
                    <x-filament::button type="submit">Thêm</x-filament::button>
                </form>
                @error('topicName') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
            @endif
            <table class="w-full text-sm">
                <thead><tr><th class="text-left">Tên</th><th>Slug</th><th>FAQ</th></tr></thead>
                <tbody>
                @forelse($this->topics() as $topic)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $topic->name }}</td>
                        <td>{{ $topic->slug }}</td>
                        <td>{{ $topic->faqs_count }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Chưa có chủ đề.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'analytics')
        <x-filament::section heading="Phân tích tìm kiếm" description="Bảng faq_search_queries. Không có biểu đồ (cần skill dataviz nếu sau này vẽ chart).">
            <table class="w-full text-sm">
                <thead><tr><th class="text-left">Query</th><th>Searches</th><th>Zero</th></tr></thead>
                <tbody>
                @forelse($this->analyticsRows() as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $row['normalized_query'] }}</td>
                        <td>{{ $row['searches'] }}</td>
                        <td>{{ $row['zero_results'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Chưa có dữ liệu tìm kiếm.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'zero-result')
        <x-filament::section heading="Zero-result" description="Truy vấn không có kết quả từ faq_search_queries.">
            <table class="w-full text-sm">
                <thead><tr><th class="text-left">Ngày</th><th class="text-left">Query</th><th>Zero</th></tr></thead>
                <tbody>
                @forelse($this->zeroResultRows() as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $row['day'] }}</td>
                        <td>{{ $row['normalized_query'] }}</td>
                        <td>{{ $row['zero_results'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Không có zero-result.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'candidates')
        <x-filament::section heading="Ứng viên AI" description="FAQ source_type=ai, status draft/needs_review. Không tự xuất bản.">
            <table class="w-full text-sm">
                <thead><tr><th>ID</th><th class="text-left">Câu hỏi</th><th>Status</th><th>Version</th></tr></thead>
                <tbody>
                @forelse($this->candidates() as $faq)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $faq->id }}</td>
                        <td>{{ $faq->question }}</td>
                        <td>{{ $faq->status }}</td>
                        <td>{{ $faq->version }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Không có ứng viên.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'duplicates')
        <x-filament::section heading="Trùng nội dung" description="Nhóm theo content_fingerprint trên bảng faqs.">
            <table class="w-full text-sm">
                <thead><tr><th>Số</th><th class="text-left">IDs</th><th class="text-left">Câu hỏi</th></tr></thead>
                <tbody>
                @forelse($this->duplicates() as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $row['total'] }}</td>
                        <td>{{ $row['ids'] }}</td>
                        <td>{{ \Illuminate\Support\Str::limit($row['questions'], 160) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Không phát hiện trùng fingerprint.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'feedback')
        <x-filament::section heading="Phản hồi" description="Bảng faq_feedback.">
            <table class="w-full text-sm">
                <thead><tr><th class="text-left">FAQ</th><th>Hữu ích</th><th class="text-left">Lý do</th><th>Ngày</th></tr></thead>
                <tbody>
                @forelse($this->feedbackRows() as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td>{{ $row['question'] }}</td>
                        <td>{{ $row['helpful'] ? 'có' : 'không' }}</td>
                        <td>{{ $row['reason'] }}</td>
                        <td>{{ $row['day'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">Chưa có phản hồi.</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endif

    @if($this->section === 'settings')
        <x-filament::section heading="Cài đặt FAQ" description="Chỉ khóa trong FaqSettings::DEFAULTS. search_driver chỉ database được triển khai; meilisearch/typesense/semantic/AI generation không có adapter — giá trị lưu sẽ bị ép về khả năng thực tế.">
            @unless(auth()->user()?->can('settings.view') || auth()->user()?->can('faq.edit'))
                <p>Không có quyền xem cài đặt.</p>
            @else
                <div class="mb-4">
                    <label class="text-sm">Module</label>
                    <select wire:model.live="settingsModule" class="fi-input block rounded-lg border-gray-300">
                        <option value="global">global</option>
                        <option value="product">product</option>
                        <option value="blog">blog</option>
                    </select>
                </div>
                <table class="mb-4 w-full text-sm">
                    <thead><tr><th class="text-left">Key</th><th>Configured</th><th>Effective</th><th>Source</th></tr></thead>
                    <tbody>
                    @foreach($this->settingsExplain() as $key => $row)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td>{{ $key }}</td>
                            <td>{{ is_bool($row['configured']) ? ($row['configured'] ? 'true' : 'false') : $row['configured'] }}</td>
                            <td>{{ is_bool($row['effective']) ? ($row['effective'] ? 'true' : 'false') : $row['effective'] }}</td>
                            <td>{{ $row['source'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @if(auth()->user()?->can('settings.edit'))
                    <form wire:submit="saveSettings" class="grid gap-3 md:grid-cols-2">
                        @foreach(['enabled','first_open','search_enabled','highlight_enabled','feedback_enabled','schema_enabled','zero_result_logging'] as $boolKey)
                            <label class="flex items-center gap-2">
                                <input type="checkbox" wire:model="settingsForm.{{ $boolKey }}"> {{ $boolKey }}
                            </label>
                        @endforeach
                        <label>page_size <input type="number" wire:model="settingsForm.page_size" class="fi-input block w-full rounded-lg border-gray-300"></label>
                        <label>initial_limit <input type="number" wire:model="settingsForm.initial_limit" class="fi-input block w-full rounded-lg border-gray-300"></label>
                        <label>debounce_ms <input type="number" wire:model="settingsForm.debounce_ms" class="fi-input block w-full rounded-lg border-gray-300"></label>
                        <label>sort
                            <select wire:model="settingsForm.sort" class="fi-input block w-full rounded-lg border-gray-300">
                                <option value="relevance">relevance</option>
                                <option value="featured">featured</option>
                                <option value="newest">newest</option>
                                <option value="editorial">editorial</option>
                            </select>
                        </label>
                        <p class="md:col-span-2 text-sm text-gray-500">search_driver luôn database. typo_tolerance, semantic_qa, semantic_dedup, ai_generation bị tắt vì chưa có adapter.</p>
                        <x-filament::button type="submit">Lưu faq.{{ $this->settingsModule }}</x-filament::button>
                    </form>
                @else
                    <p class="text-sm text-gray-500">Cần settings.edit để ghi SettingService.</p>
                @endif
            @endunless
        </x-filament::section>
    @endif
</x-filament-panels::page>
