<x-filament-panels::page>
    <div class="cml-admin-page">
        <header class="cml-admin-page__header">
            <div>
                <div class="cml-admin-page__eyebrow">Đại lý · Media</div>
                <h1 class="cml-admin-page__title">Thư viện ảnh bìa đại lý</h1>
                <p class="cml-admin-page__description">Quản lý ảnh được phép sử dụng cho cover wallpaper. Ảnh chỉ được chọn khi có quyền sử dụng và trạng thái active.</p>
            </div>
            <x-filament::button tag="a" color="gray" icon="heroicon-o-cog-6-tooth" href="{{ \App\Filament\Pages\DealerOnboardingSettingsPage::getUrl() }}">Cài đặt onboarding</x-filament::button>
        </header>

        @php($snapshot = $this->snapshot())
        <div class="cml-admin-summary-grid">
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Ảnh đã đăng ký</span><strong class="cml-admin-summary-card__value">{{ $this->media()->count() }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Đang active</span><strong class="cml-admin-summary-card__value">{{ $this->media()->filter(fn ($media) => filter_var(data_get($media->content_evidence_json, 'active'), FILTER_VALIDATE_BOOLEAN))->count() }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Bộ sưu tập hiệu lực</span><strong class="cml-admin-summary-card__value text-base">{{ $snapshot['cover_collection']['value'] ?: 'Mặc định' }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Random khi tạo</span><strong class="cml-admin-summary-card__value text-base">{{ filter_var($snapshot['random_cover_enabled']['value'], FILTER_VALIDATE_BOOLEAN) ? 'Bật' : 'Tắt' }}</strong></div>
        </div>

        <x-filament::section heading="Thêm ảnh vào thư viện" description="Tải ảnh mới lên hoặc đăng ký một path đã tồn tại theo storage contract.">
            <div class="grid gap-6 lg:grid-cols-2">
                <form wire:submit="saveUploads" class="space-y-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div><h2 class="font-semibold">Tải nhiều ảnh</h2><p class="cml-admin-muted mt-1 text-sm">Chọn tối đa 20 file ảnh. Quyền sử dụng và nguồn là bắt buộc.</p></div>
                    <label class="block text-sm font-medium">Tệp ảnh<input type="file" wire:model="uploads" multiple accept="image/*" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900"></label>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-medium">Quyền sử dụng<select wire:model="permission" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"><option value="">Chọn quyền</option><option value="owned">Owned</option><option value="licensed">Licensed</option></select></label>
                        <label class="block text-sm font-medium">Nguồn<input wire:model="source" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-medium">Tags<span class="cml-admin-muted ml-1 font-normal">phân tách bằng phẩy</span><input wire:model="tags" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                        <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="active" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Cho phép chọn ngay</label>
                    </div>
                    @error('uploads')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <x-filament::button type="submit" icon="heroicon-o-arrow-up-tray" wire:loading.attr="disabled">Tải ảnh lên</x-filament::button>
                </form>

                <form wire:submit="register" class="space-y-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div><h2 class="font-semibold">Đăng ký path có sẵn</h2><p class="cml-admin-muted mt-1 text-sm">Chỉ path tương đối hợp lệ trên disk public/R2 được chấp nhận.</p></div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-medium">Storage disk<select wire:model="disk" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"><option value="public">Public</option><option value="r2">R2</option></select></label>
                        <label class="block text-sm font-medium">Path tương đối<input wire:model="path" placeholder="dealer-onboarding/covers/a.jpg" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="block text-sm font-medium">Alt text<input wire:model="alt" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                        <label class="block text-sm font-medium">Nguồn<input wire:model="source" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                    </div>
                    <x-filament::button type="submit" color="gray" icon="heroicon-o-link">Đăng ký path</x-filament::button>
                </form>
            </div>
        </x-filament::section>

        <x-filament::section heading="Ảnh trong thư viện" description="Ảnh active, có quyền sử dụng mới đủ điều kiện cho lựa chọn cover.">
            <div class="cml-admin-media-grid">
                @forelse($this->media() as $media)
                    @php($evidence = $media->content_evidence_json ?? [])
                    @php($isActive = filter_var(data_get($evidence, 'active'), FILTER_VALIDATE_BOOLEAN))
                    <article class="cml-admin-media-card">
                        <img src="{{ media_url($media->path) }}" alt="{{ data_get($evidence, 'alt', $media->path) }}" class="cml-admin-media-card__preview" loading="lazy">
                        <div class="cml-admin-media-card__body">
                            <div class="flex items-start justify-between gap-3"><h3 class="min-w-0 truncate font-semibold" title="{{ $media->path }}">{{ basename($media->path) }}</h3><span class="cml-admin-status {{ $isActive ? 'cml-admin-status--success' : 'cml-admin-status--muted' }}">{{ $isActive ? 'Active' : 'Tắt' }}</span></div>
                            <p class="cml-admin-muted mt-1 break-all text-xs">{{ $media->path }}</p>
                            <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-xs"><div><dt class="cml-admin-muted">Disk</dt><dd class="font-medium">{{ $media->disk }}</dd></div><div><dt class="cml-admin-muted">Quyền</dt><dd class="font-medium">{{ data_get($evidence, 'permission', '—') }}</dd></div><div class="col-span-2"><dt class="cml-admin-muted">Tags</dt><dd class="font-medium">{{ implode(', ', (array) data_get($evidence, 'tags', [])) ?: '—' }}</dd></div></dl>
                            <div class="mt-4"><x-filament::button wire:click="toggleActive({{ $media->id }})" size="sm" color="{{ $isActive ? 'gray' : 'primary' }}">{{ $isActive ? 'Tắt active' : 'Kích hoạt' }}</x-filament::button></div>
                        </div>
                    </article>
                @empty
                    <div class="col-span-full rounded-xl border border-dashed border-gray-300 p-8 text-center dark:border-gray-700"><x-heroicon-o-photo class="mx-auto h-10 w-10 text-gray-400"/><p class="mt-3 font-medium">Chưa có ảnh cover được đăng ký</p><p class="cml-admin-muted mt-1 text-sm">Tải ảnh lên hoặc đăng ký path ở phần trên.</p></div>
                @endforelse
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
