<x-filament-panels::page>
    <div class="space-y-6">
        @if($completedBatchId)
            <p role="status">Đã nhập hồ sơ catalogue · Lô #{{ $completedBatchId }}</p>
        @endif
        <x-filament::section heading="Kho hồ sơ và bằng chứng" description="Dữ liệu catalogue được lưu riêng, có nguồn và trang. Các dòng mới ở trạng thái cần xem xét; không tự tạo hoặc sửa Product bán hàng.">
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach($this->counts() as $label => $count)
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                        <div class="text-sm text-gray-500">{{ ['sources' => 'Nguồn', 'models' => 'Model', 'statements' => 'Thông tin', 'pages' => 'Trang PDF'][$label] }}</div>
                        <div class="mt-1 text-2xl font-semibold">{{ number_format($count) }}</div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section heading="Đối chiếu và duyệt nguồn" description="Liên kết Product phải được chọn rõ ràng. Chỉ duyệt khi PDF còn truy cập được và SHA-256 khớp; Product công khai chỉ đọc dòng đã duyệt.">
            @if(auth()->user()?->isSuperAdmin() || auth()->user()?->can('catalogue_dossier.review'))
                <form wire:submit="linkProduct" class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                    <div class="min-w-0">
                    <label for="dossier-model" class="sr-only">Model catalogue</label>
                    <select id="dossier-model" wire:model="linkModelId" required class="fi-input block w-full rounded-lg border-gray-300" @error('linkModelId') aria-invalid="true" aria-describedby="dossier-model-error" @enderror>
                        <option value="">Chọn model catalogue</option>
                        @foreach($this->dossierModelOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('linkModelId') <p id="dossier-model-error" role="alert" class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="min-w-0">
                    <label for="dossier-product" class="sr-only">Product</label>
                    <select id="dossier-product" wire:model="linkProductId" required class="fi-input block w-full rounded-lg border-gray-300" @error('linkProductId') aria-invalid="true" aria-describedby="dossier-product-error" @enderror>
                        <option value="">Chọn Product (tối đa 1.000 đầu tiên)</option>
                        @foreach($this->productOptions() as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('linkProductId') <p id="dossier-product-error" role="alert" class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="min-w-0">
                    <label for="dossier-review-reason" class="sr-only">Lý do đối chiếu</label>
                    <input id="dossier-review-reason" wire:model="reviewReason" required minlength="12" maxlength="2000" placeholder="Lý do đối chiếu" class="fi-input block w-full rounded-lg border-gray-300" @error('reviewReason') aria-invalid="true" aria-describedby="dossier-reason-error" @enderror>
                    </div>
                    <x-filament::button type="submit">Lưu liên kết chờ duyệt</x-filament::button>
                </form>
                @error('reviewReason') <p id="dossier-reason-error" role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p> @enderror
                <p class="mt-2 text-sm text-gray-500">Danh sách liên kết gồm các model đã xác định vai trò. Chuỗi OCR/ứng viên cần đối chiếu mã và trang PDF nguồn trước khi sử dụng.</p>
                <div class="mt-5 space-y-3">
                    @foreach($this->dossierModels() as $model)
                        <article class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 break-words">
                                    <div class="font-semibold">{{ $model->model_raw }} <span class="font-normal text-gray-500">· {{ $model->role }} · {{ $model->source?->source_code }}</span></div>
                                    <div class="mt-1 text-xs text-gray-500">{{ $model->source?->filename }} · {{ $model->statements->count() }} thông tin · trạng thái {{ $model->review_state }} · Product: {{ $model->product?->name ?? 'chưa liên kết' }}</div>
                                    @if($model->role === 'unresolved_mention')
                                        <p class="mt-2 text-sm text-warning-600">Ứng viên cần xác minh mã và vai trò trên PDF nguồn. Chọn model đã xác định vai trò để liên kết Product.</p>
                                    @endif
                                </div>
                                @if($model->product_id && $model->review_state !== 'approved')
                                    <x-filament::button size="sm" color="success" wire:click="approveModel({{ $model->id }})" wire:confirm="Duyệt liên kết này? Cần PDF đúng checksum và lý do review.">Duyệt liên kết</x-filament::button>
                                @endif
                            </div>
                            <div class="mt-3 grid gap-2 md:grid-cols-2">
                                @foreach($model->statements as $statement)
                                    <div class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-gray-800">
                                        <div class="font-medium">{{ $statement->label ?: $statement->field_key }} · {{ $statement->raw_value ?? $statement->feature_state ?? $statement->target_model }}</div>
                                        <div class="mt-1 text-xs text-gray-500">{{ $statement->condition_text }} · {{ $statement->unit }} · tr. {{ $statement->pdf_page }} · {{ $statement->review_state }}</div>
                                        @if($model->review_state === 'approved' && $statement->review_state !== 'approved')
                                            <button type="button" wire:click="approveStatement({{ $statement->id }})" wire:confirm="Duyệt đúng dòng thông tin này? PDF và lý do sẽ được kiểm tra." class="mt-2 text-xs font-semibold text-primary-600">Duyệt thông tin</button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </article>
                    @endforeach
                </div>
                <x-filament::pagination :paginator="$this->dossierModels()" />
            @else
                <p class="text-sm text-gray-500">Tài khoản chỉ có quyền xem; thao tác gắn Product và duyệt cần catalogue_dossier.review.</p>
            @endif
        </x-filament::section>

        <x-filament::section heading="Xuất hồ sơ" description="Ba định dạng tuân theo cùng schema_version=1. Mã Product nội bộ và người duyệt không được dùng làm khóa chuyển môi trường.">
            <div class="flex flex-wrap gap-3">
                <x-filament::button wire:click="export('csv')" icon="heroicon-o-arrow-down-tray">Xuất CSV</x-filament::button>
                <x-filament::button wire:click="export('xlsx')" icon="heroicon-o-arrow-down-tray">Xuất XLSX</x-filament::button>
                <x-filament::button wire:click="export('json')" icon="heroicon-o-arrow-down-tray">Xuất JSON</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section heading="Nhập hồ sơ có preview" description="Tối đa 10 MB. Kiểm tra hash, schema, khóa và tham chiếu trước khi ghi; mọi dòng ghi trong một transaction. Không xóa dòng hiện có. Trạng thái duyệt và liên kết Product nội bộ không được chuyển sang môi trường khác.">
            <div class="space-y-4" x-data="{ uploading: false }" x-on:livewire-upload-start="uploading = true" x-on:livewire-upload-finish="uploading = false" x-on:livewire-upload-error="uploading = false" x-on:livewire-upload-cancel="uploading = false">
                <input type="file" wire:model="importFile" accept=".csv,.xlsx,.json" class="block w-full text-sm">
                @error('importFile') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                <p x-show="uploading" x-cloak role="status">Đang tải tệp lên…</p>
                <x-filament::button wire:click="previewImport" x-bind:disabled="uploading" icon="heroicon-o-eye">Tải lên và xem trước</x-filament::button>
                <div wire:loading wire:target="previewImport" class="text-sm text-gray-500">Đang kiểm tra tệp…</div>
                @if($preview)
                    <div class="rounded-xl border p-4 {{ $preview['valid'] ? 'border-success-300' : 'border-danger-300' }}">
                        <div class="font-semibold">{{ $preview['valid'] ? 'Preview hợp lệ' : 'Preview có lỗi' }}</div>
                        <div class="mt-2 text-xs text-gray-500">SHA-256: {{ $preview['checksum'] }} · Schema: {{ $preview['schema_version'] }}</div>
                        <dl class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                            @foreach($preview['counts'] as $type => $count)
                                <div><dt class="text-xs text-gray-500">{{ $type }}</dt><dd>{{ number_format($count) }} dòng</dd></div>
                            @endforeach
                        </dl>
                        @if($preview['errors'])
                            <ul class="mt-3 list-disc pl-5 text-sm text-danger-600">@foreach($preview['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                        @endif
                        @if($preview['valid'])
                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <x-filament::button color="success" wire:click="commitImport" wire:confirm="Nhập bổ sung hồ sơ? Dữ liệu hiện có sẽ không bị xóa.">Xác nhận nhập</x-filament::button>
                                <span class="text-xs text-gray-500">Thêm mới: {{ $preview['changes']['insert'] }} · Không đổi: {{ $preview['changes']['unchanged'] }}</span>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
