<x-filament-panels::page>
    <x-filament::section heading="Product Data Governance">
        <p class="mb-3 text-sm text-gray-600">Taxonomy verification and commercial marketing-capacity approvals are managed in the same governance architecture.</p>
        <x-filament::button tag="a" href="{{ \App\Filament\Pages\ProductDataGovernancePage::getUrl() }}">Open Product Taxonomy & Capacity Review</x-filament::button>
    </x-filament::section>
    <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">Giá trị hiệu lực chỉ áp dụng trong phạm vi của từng policy. Bật một policy không bỏ qua quyền truy cập, checksum, đối chiếu catalogue hoặc policy độc lập khác. Chính sách AI Fact Check được quản lý riêng.</p>
    <div class="space-y-4">
        @foreach($this->policies() as $policy)
            <x-filament::section>
                <div class="governance-policy-grid grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                    <div class="md:col-span-2"><div class="font-semibold">{{ $policy['key'] }}</div><div class="text-sm text-gray-500">{{ $policy['description'] }}</div></div>
                    <div><div class="text-xs text-gray-500">Phạm vi</div>{{ $policy['module'] }}</div>
                    <div><div class="text-xs text-gray-500">Risk / Default</div>{{ $policy['risk'] }} / {{ $policy['default'] }}</div>
                    <div><div class="text-xs text-gray-500">Last change</div>{{ $policy['last_changed_by'] ?? 'Never' }}<div class="text-xs text-gray-500">{{ $policy['last_changed_at'] }} {{ $policy['last_reason'] }}</div></div>
                    <div>
                        <div class="mb-2 text-xs text-gray-500">Cấu hình: {{ $policy['current'] }} · Nguồn: {{ $policy['source'] }}</div>
                        @if($policy['system_locked'] ?? false)
                            <x-filament::badge color="danger">LOCKED — SYSTEM INTEGRITY</x-filament::badge>
                            <p class="mt-2 text-xs text-gray-600" style="text-wrap: balance">Hiệu lực: {{ $policy['current'] }} · Bắt buộc để bảo vệ dữ&nbsp;liệu.</p>
                        @elseif(! $policy['active'])
                            <x-filament::badge color="warning">Chưa áp dụng</x-filament::badge>
                            <p class="mt-2 text-xs text-gray-600" style="text-wrap: balance">Luồng hiện tại không đọc policy này. Giá trị đã lưu chỉ là cấu hình lịch sử và không mở thao tác Import/Export.</p>
                        @else
                            <div class="mb-2 text-xs text-gray-500">Hiệu lực: {{ $policy['current'] }} trong phạm vi {{ $policy['module'] }}</div>
                            @php($stateKey = $this->stateKey($policy['key']))
                            <select wire:model="modes.{{ $stateKey }}" aria-label="Chế độ {{ $policy['key'] }}" class="w-full rounded-lg border-gray-300 dark:bg-gray-900" data-policy-mode="{{ $policy['key'] }}">
                                @foreach($policy['modes'] as $mode)<option value="{{ $mode }}">{{ $mode }}</option>@endforeach
                            </select>
                            @error('modes.'.$stateKey)<p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                            <label for="reason-{{ $stateKey }}" class="mt-2 block text-sm">Lý do thay đổi <span aria-hidden="true">*</span></label>
                            <input id="reason-{{ $stateKey }}" wire:model="reasons.{{ $stateKey }}" aria-required="true" aria-invalid="{{ $errors->has('reasons.'.$stateKey) ? 'true' : 'false' }}" aria-describedby="reason-error-{{ $stateKey }}" class="governance-reason mt-1 w-full rounded-lg border-gray-300 dark:bg-gray-900" placeholder="Nhập lý do để ghi nhật ký" data-policy-reason="{{ $policy['key'] }}">
                            <p id="reason-error-{{ $stateKey }}" role="alert" class="mt-1 text-sm text-red-600">@error('reasons.'.$stateKey){{ $message }}@enderror</p>
                        @endif
                    </div>
                    <div>
                        @if(!($policy['system_locked'] ?? false) && $policy['active'])
                            <x-filament::button wire:click="savePolicy('{{ $policy['key'] }}')" wire:confirm="Confirm this governance policy change?" data-policy-save="{{ $policy['key'] }}">Save</x-filament::button>
                        @endif
                    </div>
                </div>
            </x-filament::section>
        @endforeach
    </div>
    <x-filament::section heading="Recent high-risk governance changes">
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th>Policy</th><th>Old</th><th>New</th><th>Operator</th><th>Time</th><th>Reason</th></tr></thead><tbody>
        @foreach($this->recentAudits() as $audit)<tr><td>{{ $audit->policy_key }}</td><td>{{ $audit->old_mode }}</td><td>{{ $audit->new_mode }}</td><td>{{ $audit->operator?->name ?? '#'.$audit->changed_by }}</td><td>{{ $audit->changed_at }}</td><td>{{ $audit->reason }}</td></tr>@endforeach
        </tbody></table></div>
    </x-filament::section>
</x-filament-panels::page>
