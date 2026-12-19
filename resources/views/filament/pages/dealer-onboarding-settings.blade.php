<x-filament-panels::page>
    @php($rows = $this->rows())
    @php($form = $this->form)
    <div class="cml-admin-page">
        <header class="cml-admin-page__header">
            <div>
                <div class="cml-admin-page__eyebrow">Đại lý · Cấu hình</div>
                <h1 class="cml-admin-page__title">Cài đặt onboarding đại lý</h1>
                <p class="cml-admin-page__description">Cấu hình mặc định cho code, slug, logo, cover và nội dung AI. Giá trị hiệu lực được đọc lại từ SettingService sau mỗi lần lưu.</p>
            </div>
            <a href="{{ \App\Filament\Pages\DealerCoverLibrary::getUrl() }}" class="inline-flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"><x-heroicon-o-photo class="h-4 w-4"/> Mở thư viện cover</a>
        </header>

        <div class="cml-admin-summary-grid">
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Code prefix</span><strong class="cml-admin-summary-card__value text-base">{{ $form['code_prefix'] ?? '—' }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Độ dài code</span><strong class="cml-admin-summary-card__value">{{ $form['code_length'] ?? '—' }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">Logo mặc định</span><strong class="cml-admin-summary-card__value text-base">{{ $form['logo_default_mode'] ?? '—' }}</strong></div>
            <div class="cml-admin-summary-card"><span class="cml-admin-summary-card__label">AI review</span><strong class="cml-admin-summary-card__value text-base">{{ filter_var($form['ai_draft_review_required'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'Bắt buộc' : '—' }}</strong></div>
        </div>

        <form wire:submit="save" class="space-y-5">
            <x-filament::section heading="Identity" description="Quy tắc định danh mới. Code và slug hiện hữu không bị thay đổi khi sửa Dealer.">
                <div class="grid gap-4 md:grid-cols-3">
                    <label class="block text-sm font-medium">Tiền tố mã<input wire:model="form.code_prefix" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                    <label class="block text-sm font-medium">Độ dài mã<input type="number" wire:model="form.code_length" min="4" max="32" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
                    <div class="rounded-lg bg-teal-50 p-3 text-sm dark:bg-teal-950/30"><span class="cml-admin-muted">Preview</span><strong class="mt-1 block text-teal-900 dark:text-teal-100">{{ $form['code_prefix'] ?? 'DL' }}{{ str_repeat('X', max(1, (int) ($form['code_length'] ?? 6) - strlen((string) ($form['code_prefix'] ?? 'DL')))) }}</strong></div>
                </div>
                <div class="mt-4 grid gap-3 sm:grid-cols-3"><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.auto_generate_code" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Tự tạo code</label><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.manual_code_override" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Cho phép override thủ công</label><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.auto_generate_slug" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Tự tạo slug</label></div>
            </x-filament::section>

            <x-filament::section heading="Logo" description="Logo chữ được tạo nội bộ; không đại diện cho logo chính thức của doanh nghiệp nếu chưa được xác nhận.">
                <div class="grid gap-4 md:grid-cols-3">
                    <label class="block text-sm font-medium">Chế độ logo<select wire:model="form.logo_default_mode" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"><option value="INITIALS_LOGO">Logo chữ cái</option><option value="PROJECT_DEFAULT">Logo mặc định dự án</option><option value="MANUAL_UPLOAD">Tải lên thủ công</option></select></label>
                    <label class="block text-sm font-medium">Quy tắc chữ cái<select wire:model="form.logo_initials_rule" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"><option value="last_two">Hai từ cuối</option><option value="first_two">Hai từ đầu</option></select></label>
                    <div class="flex items-center gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700"><div class="flex h-12 w-12 items-center justify-center rounded-xl text-lg font-bold" style="background: {{ $form['logo_background'] ?? '#075A63' }}; color: {{ $form['logo_foreground'] ?? '#FFFFFF' }}">CM</div><div><strong class="block text-sm">Chọn Máy Lạnh</strong><span class="cml-admin-muted text-xs">Preview initials</span></div></div>
                </div>
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4"><label class="block text-sm font-medium">Màu nền<input wire:model="form.logo_background" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label><label class="block text-sm font-medium">Màu chữ<input wire:model="form.logo_foreground" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label><label class="block text-sm font-medium">Kích thước<input type="number" wire:model="form.logo_size" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label><label class="block text-sm font-medium">Bo góc<input type="number" wire:model="form.logo_radius" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label></div>
                <label class="mt-4 block text-sm font-medium">Bảng màu<span class="cml-admin-muted ml-1 font-normal">mỗi dòng một mã #RRGGBB</span><textarea wire:model="paletteText" rows="3" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></textarea></label>
                <label class="mt-4 block text-sm font-medium">Logo mặc định dự án<span class="cml-admin-muted ml-1 font-normal">path media tương đối</span><input wire:model="form.default_logo" placeholder="branding/logo.png" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label>
            </x-filament::section>

            <x-filament::section heading="Cover wallpaper" description="Chỉ chọn ảnh active và có quyền sử dụng. Random được quyết định khi tạo và giá trị đã chọn được lưu lại.">
                <div class="grid gap-4 md:grid-cols-3"><label class="block text-sm font-medium">Bộ sưu tập<input wire:model="form.cover_collection" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label><label class="block text-sm font-medium">Ảnh mặc định<span class="cml-admin-muted ml-1 font-normal">path media tương đối</span><input wire:model="form.default_cover" placeholder="dealer-onboarding/covers/a.jpg" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900"></label><label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" wire:model="form.random_cover_enabled" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Bật random khi tạo</label></div>
                <div class="mt-4 rounded-lg bg-gray-50 p-3 text-sm dark:bg-gray-900"><span class="font-semibold">Nguồn preview:</span> {{ $form['default_cover'] ?: 'Chưa cấu hình ảnh mặc định' }} <a href="{{ \App\Filament\Pages\DealerCoverLibrary::getUrl() }}" class="ml-2 font-semibold text-teal-700 underline dark:text-teal-300">Quản lý thư viện</a></div>
            </x-filament::section>

            <x-filament::section heading="AI Content" description="AI chỉ tạo draft theo workflow; không tự publish và không bỏ qua fact check.">
                <div class="grid gap-4 md:grid-cols-3"><label class="block text-sm font-medium">Prompt mặc định<select wire:model="form.ai_default_prompt" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900">@foreach($this->promptOptions() as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label><label class="block text-sm font-medium">Giọng<select wire:model="form.ai_default_tone" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900">@foreach($this->toneOptions() as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label><label class="block text-sm font-medium">Độ dài<select wire:model="form.ai_default_length" class="mt-1 block w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-900">@foreach($this->lengthOptions() as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label></div>
                <div class="mt-4 flex flex-wrap gap-5"><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.ai_generate_seo_enabled" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Cho phép tạo SEO</label><label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.ai_draft_review_required" class="rounded border-gray-300 text-teal-700 focus:ring-teal-600"> Bắt buộc review draft</label></div>
            </x-filament::section>

            <x-filament::section heading="Advanced · Effective settings" description="Khu vực kỹ thuật dành cho kiểm tra cấu hình; không phải nơi thao tác hằng ngày.">
                <div class="cml-admin-table-wrap"><table class="cml-admin-table"><thead><tr><th>Setting</th><th>Configured</th><th>Effective</th><th>Source</th></tr></thead><tbody>@foreach($rows as $key => $row)<tr wire:key="row-{{ $key }}"><td><strong>{{ $row['label'] }}</strong><details class="mt-1"><summary class="cml-admin-muted cursor-pointer text-xs">Technical key</summary><code class="text-xs">{{ $key }}</code></details></td><td>{{ is_array($row['configured']) ? json_encode($row['configured'], JSON_UNESCAPED_UNICODE) : var_export($row['configured'], true) }}</td><td>{{ is_array($row['effective']) ? json_encode($row['effective'], JSON_UNESCAPED_UNICODE) : var_export($row['effective'], true) }}</td><td><span class="cml-admin-status cml-admin-status--muted">{{ $row['source'] }}</span></td></tr>@endforeach</tbody></table></div>
            </x-filament::section>

            @foreach($errors->all() as $error)<p role="alert" class="text-sm text-red-600">{{ $error }}</p>@endforeach
            @if(auth()->user()?->can('settings.edit'))<div class="flex justify-end"><x-filament::button type="submit" icon="heroicon-o-check">Lưu và đọc lại cấu hình</x-filament::button></div>@endif
        </form>
    </div>
</x-filament-panels::page>
