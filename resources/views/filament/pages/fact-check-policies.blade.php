<x-filament-panels::page>
    @php($summary = $this->summary())
    <div class="grid grid-cols-2 gap-4 md:grid-cols-5">
        @foreach(['total'=>'Tổng quy tắc','configurable'=>'Có thể chỉnh','system'=>'Bắt buộc','configured'=>'Đã tùy chỉnh','review'=>'Cần duyệt'] as $key=>$label)
            <x-filament::section><span class="text-sm text-gray-500">{{ $label }}</span><strong class="block text-xl">{{ $summary[$key] }}</strong></x-filament::section>
        @endforeach
    </div>
    <x-filament::section heading="Global và Module Overrides">
        <p>Chính sách nội dung không thay đổi quyền, protected fields, provenance, hash hoặc transaction. Quy tắc kỹ thuật bắt buộc được ghi rõ SYSTEM.</p>
        <label>Phạm vi<select wire:model.live="scope"><option value="global">Global</option>@foreach(config('ai_fact_policies.modules') as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
        <label>Lý do thay đổi<input wire:model="reason" maxlength="2000" class="w-full rounded-lg border" aria-required="true"></label>
        @error('reason')<p role="alert">{{ $message }}</p>@enderror
        <details><summary class="text-xs">Phiên bản {{ substr($version, 0, 20) }}…</summary><code class="break-all text-xs">{{ $version }}</code></details>
        <x-filament::button wire:click="saveChanges" wire:loading.attr="disabled">Lưu thay đổi ({{ count($this->changes()) }})</x-filament::button>
        <x-filament::button color="gray" wire:click="reloadPolicy" wire:confirm="Bỏ các thay đổi chưa lưu?">Bỏ thay đổi</x-filament::button>
        @if($saveResult)<p role="status" class="mt-2 text-sm text-success-600">{{ $saveResult }}</p>@endif
        <label class="mt-3 block">Nội dung kiểm tra <textarea wire:model="sampleContent" maxlength="5000" class="w-full rounded-lg border-gray-300"></textarea></label>
        @error('sampleContent')<p role="alert">{{ $message }}</p>@enderror
        <x-filament::button wire:click="testPolicy">Test fixture BTU/m²</x-filament::button>
        @if($fixtureResult)<div role="status"><p>{{ $fixtureResult['status'] }} · {{ $fixtureResult['text'] }}</p><p class="break-all text-xs">{{ $fixtureResult['version'] }}</p>@foreach($fixtureResult['decisions'] as $decision)<p>{{ $decision['rule'] }} · {{ $decision['disposition'] }} · {{ $decision['source'] }} · {{ $decision['resolution'] }}</p>@endforeach @foreach(array_merge($fixtureResult['warnings'],$fixtureResult['blocked']) as $issue)<p>{{ $issue }}</p>@endforeach</div>@endif
    </x-filament::section>
    <x-filament::section heading="Danh sách quy tắc">
        <p class="mb-3 text-sm text-gray-600">Giá trị hiệu lực lấy từ cấu hình đã lưu. Đổi các lựa chọn rồi nhấn Lưu thay đổi. Khôi phục mặc định xóa override của phạm vi hiện tại. Job đang chạy giữ snapshot lúc bắt đầu.</p>
        <div class="mb-4 grid gap-4 md:grid-cols-4">
            <label>Tìm rule <input wire:model.live.debounce.300ms="search" class="w-full rounded-lg border-gray-300"></label>
            <label>Nhóm <select wire:model.live="category" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option>@foreach(collect(config('ai_fact_policies.rules'))->pluck('category')->unique() as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach</select></label>
            <label>Hiệu lực <select wire:model.live="filterMode" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option>@foreach(\App\Services\AI\AiGuardPolicy::FACT_MODES as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select></label>
            <label>Loại <select wire:model.live="filterSource" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option><option value="SYSTEM">Bắt buộc</option><option value="CONFIGURABLE">Có thể chỉnh</option></select></label>
        </div>
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th class="px-3 py-3 text-left">Rule / nhóm</th><th class="px-3 py-3 text-left">Đã lưu</th><th class="px-3 py-3 text-left">Hiệu lực / nguồn</th><th class="px-3 py-3 text-left">Thay đổi</th></tr></thead><tbody>
        @foreach($this->filteredRules() as $key=>$rule)
            @php($effective=$this->effective($key))
            <tr wire:key="fact-policy-{{ $scope }}-{{ $key }}" class="border-t border-gray-200 dark:border-white/10">
                <td class="px-3 py-3"><strong>{{ $rule['label'] }}</strong><div class="text-xs text-gray-500">{{ $key }} · {{ $rule['category'] }}</div></td>
                <td class="px-3 py-3">{{ ($rule['mandatory'] ?? false) ? 'Bắt buộc' : (($savedModes[$key] ?? 'INHERIT') === 'INHERIT' ? 'Chưa tùy chỉnh' : $savedModes[$key]) }}</td>
                <td class="px-3 py-3">{{ $effective['mode'] }} · {{ $effective['source'] }}</td>
                @if($rule['mandatory'] ?? false)
                    <td class="px-3 py-3" colspan="2">SYSTEM — kiểm tra bắt buộc với dữ kiện kỹ thuật.</td>
                @else
                    <td class="px-3 py-3"><select wire:model.live="modes.{{ $key }}" aria-label="Mode {{ $key }}" class="rounded-lg border-gray-300"><option value="INHERIT">{{ $scope==='global'?'Dùng mặc định (xóa tùy chỉnh)':'Kế thừa Global' }}</option>@foreach(\App\Services\AI\AiGuardPolicy::FACT_MODES as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select>
                        @if(($modes[$key] ?? '') === 'AUTO_REWRITE')<label class="block text-xs">Nếu viết lại không thành công <select wire:model.live="fallbacks.{{ $key }}" aria-label="Fallback {{ $key }}" class="rounded-lg border-gray-300">@foreach(['WARN','REVIEW_REQUIRED','BLOCK'] as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select></label>@endif</td>
                @endif
            </tr>
        @endforeach
        </tbody></table></div>
    </x-filament::section>
    <x-filament::section heading="Lịch sử policy">
        @forelse($this->audits() as $audit)<p class="break-words text-sm">{{ $audit->created_at }} · {{ data_get($audit->context_json,'scope', 'Không rõ') }} · {{ data_get($audit->context_json,'rule', 'Không rõ') }} · Người #{{ data_get($audit->context_json,'actor_id', '?') }} · {{ data_get($audit->context_json,'old.mode', 'Kế thừa') }} → {{ data_get($audit->context_json,'new.mode', 'Kế thừa') }} · {{ data_get($audit->context_json,'reason', 'Không có chứng cứ') }}</p>@empty<p>Chưa có lịch sử thay đổi.</p>@endforelse
    </x-filament::section>
    <x-filament::section heading="Quyết định gần đây">
        @foreach($this->decisions() as $audit)
            <div class="mb-3"><p>{{ $audit->created_at }} · {{ data_get($audit->context_json,'module') }}</p>
            @foreach(data_get($audit->context_json,'decisions',[]) as $decision)<p class="break-words">{{ $decision['rule'] }} · {{ $decision['disposition'] }} · {{ $decision['claim'] }} · {{ $decision['source'] }}</p>@endforeach</div>
        @endforeach
    </x-filament::section>
</x-filament-panels::page>
