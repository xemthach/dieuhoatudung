<x-filament-panels::page>
    <x-filament::section heading="Đăng ký ảnh đã có trong storage">
        <form wire:submit="register" class="grid gap-4 md:grid-cols-2">
            <label>Product<select wire:model="productId" class="block w-full"><option value="">Ảnh minh họa chung</option>@foreach($this->products() as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Storage<select wire:model="disk" class="block w-full"><option value="public">Local public</option><option value="r2">R2</option></select></label>
            <label>Đường dẫn ảnh<input wire:model="path" class="block w-full" placeholder="products/example.png">@error('path')<span role="alert">{{ $message }}</span>@enderror</label>
            <label>Phân loại<select wire:model="classification" class="block w-full"><option value="product_photo">Ảnh đúng sản phẩm</option><option value="illustration">Minh họa</option><option value="installation">Lắp đặt có nguồn</option></select></label>
            <label>Vai trò<select wire:model="unitRole" class="block w-full"><option value="general">Chung</option><option value="indoor">Dàn lạnh</option><option value="outdoor">Dàn nóng</option><option value="set">Bộ máy</option></select></label>
            <label>Quyền sử dụng<select wire:model="permission" class="block w-full"><option value="">Chọn quyền đã xác minh</option><option value="owned">Nội bộ sở hữu</option><option value="licensed">Được cấp phép</option></select></label>
            <label>Nguồn và bằng chứng quyền<input wire:model="source" class="block w-full"></label>
            <label>Alt text<input wire:model="alt" class="block w-full"></label>
            <div class="md:col-span-2">@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach</div>
            <x-filament::button type="submit">Xác nhận ảnh, danh tính và quyền sử dụng</x-filament::button>
        </form>
    </x-filament::section>
    <x-filament::section heading="Ảnh đã đăng ký">
        <div class="grid gap-4 md:grid-cols-3">
            @foreach($this->media() as $media)<article class="min-w-0 break-words">
                <img src="{{ media_url($media->path) }}" alt="{{ data_get($media->content_evidence_json, 'alt') }}" class="h-32 w-full object-contain" loading="lazy">
                <p>#{{ $media->id }} · {{ $media->original_name }}</p><p>{{ data_get($media->content_evidence_json, 'classification') }} · {{ data_get($media->content_evidence_json, 'unit_role') }}</p>
            </article>@endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
