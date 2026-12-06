<x-filament-panels::page>
    <x-filament::section heading="Global và Module Overrides">
        <p>Chính sách nội dung không thay đổi quyền, protected fields, provenance, hash hoặc transaction. Quy tắc kỹ thuật bắt buộc được ghi rõ SYSTEM.</p>
        <label>Phạm vi<select wire:model.live="scope"><option value="global">Global</option>@foreach(config('ai_fact_policies.modules') as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
        <label>Lý do thay đổi<input wire:model="reason" maxlength="2000" class="w-full rounded-lg border" aria-required="true"></label>
        @error('reason')<p role="alert">{{ $message }}</p>@enderror
        <p class="break-all text-xs">Version: {{ $version }}</p>
        <x-filament::button wire:click="reloadPolicy">Tải lại cấu hình hiệu lực</x-filament::button>
        <x-filament::button wire:click="testPolicy">Test fixture BTU/m²</x-filament::button>
        @if($fixtureResult)<div role="status"><p>{{ $fixtureResult['status'] }} · {{ $fixtureResult['text'] }}</p>@foreach(array_merge($fixtureResult['warnings'],$fixtureResult['blocked']) as $issue)<p>{{ $issue }}</p>@endforeach</div>@endif
    </x-filament::section>
    <x-filament::section heading="Danh sách quy tắc">
        <p class="mb-3 text-sm text-gray-600">Giá trị trên bảng là cấu hình đã lưu. Sau khi đổi lựa chọn, nhấn Lưu; khôi phục mặc định xóa override của phạm vi hiện tại. Job đang chạy giữ snapshot lúc bắt đầu.</p>
        <div class="mb-4 grid gap-2 md:grid-cols-4">
            <label>Tìm rule <input wire:model.live.debounce.300ms="search" class="w-full rounded-lg border-gray-300"></label>
            <label>Nhóm <select wire:model.live="category" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option>@foreach(collect(config('ai_fact_policies.rules'))->pluck('category')->unique() as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach</select></label>
            <label>Hiệu lực <select wire:model.live="filterMode" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option>@foreach(\App\Services\AI\AiGuardPolicy::FACT_MODES as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select></label>
            <label>Loại <select wire:model.live="filterSource" class="w-full rounded-lg border-gray-300"><option value="">Tất cả</option><option value="SYSTEM">Bắt buộc</option><option value="CONFIGURABLE">Có thể chỉnh</option></select></label>
        </div>
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th class="p-2 text-left">Rule / nhóm</th><th class="p-2 text-left">Giá trị đã lưu / nguồn</th><th class="p-2 text-left">Chỉnh chính sách</th><th class="p-2 text-left">Hành động</th></tr></thead><tbody>
        @foreach($this->filteredRules() as $key=>$rule)
            @php($effective=$this->effective($key))
            <tr wire:key="fact-policy-{{ $scope }}-{{ $key }}" class="border-t border-gray-200 dark:border-white/10">
                <td class="p-2"><strong>{{ $rule['label'] }}</strong><div class="text-xs text-gray-500">{{ $key }} · {{ $rule['category'] }}</div></td>
                <td class="p-2">{{ $effective['mode'] }} · {{ $effective['source'] }}</td>
                @if($rule['mandatory'] ?? false)
                    <td class="p-2" colspan="2">SYSTEM — kiểm tra bắt buộc với dữ kiện kỹ thuật.</td>
                @else
                    <td class="p-2"><select wire:model="modes.{{ $key }}" aria-label="Mode {{ $key }}" class="rounded-lg border-gray-300"><option value="INHERIT">{{ $scope==='global'?'Khôi phục mặc định':'Kế thừa Global' }}</option>@foreach(\App\Services\AI\AiGuardPolicy::FACT_MODES as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select>
                        <label class="block text-xs">Fallback AUTO_REWRITE <select wire:model="fallbacks.{{ $key }}" aria-label="Fallback {{ $key }}" class="rounded-lg border-gray-300">@foreach(['WARN','REVIEW_REQUIRED','BLOCK'] as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach</select></label></td>
                    <td class="p-2"><x-filament::button wire:click="saveRule('{{ $key }}')" wire:loading.attr="disabled">Lưu {{ $rule['label'] }}</x-filament::button></td>
                @endif
            </tr>
        @endforeach
        </tbody></table></div>
    </x-filament::section>
    <x-filament::section heading="Lịch sử policy">
        @foreach($this->audits() as $audit)<p>{{ $audit->created_at }} · {{ data_get($audit->context_json,'scope') }} · {{ data_get($audit->context_json,'rule') }} · {{ data_get($audit->context_json,'reason') }}</p>@endforeach
    </x-filament::section>
    <x-filament::section heading="Quyết định gần đây">
        @foreach($this->decisions() as $audit)
            <div class="mb-3"><p>{{ $audit->created_at }} · {{ data_get($audit->context_json,'module') }}</p>
            @foreach(data_get($audit->context_json,'decisions',[]) as $decision)<p class="break-words">{{ $decision['rule'] }} · {{ $decision['disposition'] }} · {{ $decision['claim'] }} · {{ $decision['source'] }}</p>@endforeach</div>
        @endforeach
    </x-filament::section>
</x-filament-panels::page>
