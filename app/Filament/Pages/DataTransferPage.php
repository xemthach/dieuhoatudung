<?php

namespace App\Filament\Pages;

use App\Models\DataExportJob;
use App\Models\DataImportJob;
use App\Services\DataTransfer\DataExportService;
use App\Services\DataTransfer\DataImportService;
use App\Services\DataTransfer\DealerTemplateService;
use App\Services\DataTransfer\ModuleRegistry;
use App\Services\DataTransfer\ProductDataImportContract;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class DataTransferPage extends Page
{
    protected string $view = 'filament.pages.data-transfer';

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-arrows-right-left';
    }

    public static function getNavigationLabel(): string
    {
        return 'Nhập / Xuất dữ liệu';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Hệ thống';
    }

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return 'Import / Export Dữ liệu';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }

        // Check if user has any import/export permission
        $permissions = [
            'product.import', 'product.export',
            'dealer.import', 'dealer.export',
            'lead.import', 'lead.export',
            'quote_request.import', 'quote_request.export',
            'btu_calculation.import', 'btu_calculation.export',
        ];

        foreach ($permissions as $perm) {
            if ($user->can($perm)) {
                return true;
            }
        }

        return false;
    }

    public function getTitle(): string
    {
        return 'Nhập / Xuất dữ liệu';
    }

    // ─── Header Actions ──────────────────────────────────────────────

    protected function getHeaderActions(): array
    {
        return [
            $this->getTemplateAction(),
            $this->getProductTemplateAction(),
            $this->getExportAction(),
            $this->getImportAction(),
        ];
    }

    protected function getProductTemplateAction(): Action
    {
        return Action::make('product_template')
            ->label('Template sản phẩm CSV')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->visible(fn () => (bool) (auth()->user()?->isSuperAdmin() || auth()->user()?->can('product.import')))
            ->action(function () {
                $this->authorizeTransfer('product', 'import');

                return response()->streamDownload(function (): void {
                    $stream = fopen('php://output', 'wb');
                    fputcsv($stream, ProductDataImportContract::fields(), escape: '');
                    fclose($stream);
                }, 'product-business-edit-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }

    protected function getTemplateAction(): Action
    {
        return Action::make('dealer_template')->label('Template Đại lý')->icon('heroicon-o-document-arrow-down')
            ->visible(fn () => (bool) auth()->user()?->can('dealer.import'))
            ->color('gray')->form([
                Select::make('format')->label('Định dạng')->options(['xlsx' => 'Excel XLSX + Instructions', 'csv' => 'CSV UTF-8', 'json' => 'JSON contract'])->required()->default('xlsx'),
            ])->action(function (array $data) {
                abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->can('dealer.import'), 403);
                [$path, $name] = app(DealerTemplateService::class)->create($data['format']);

                return response()->download($path, $name, ['Content-Type' => $this->getMimeType($data['format'])]);
            });
    }

    // ─── Export Action ───────────────────────────────────────────────

    protected function getExportAction(): Action
    {
        return Action::make('export')
            ->label('Export Dữ liệu')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('success')
            ->form([
                Select::make('module')
                    ->label('Module')
                    ->options($this->getExportableModules())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, $set): void {
                        $set('field_groups', []);
                        $set('export_intent', $state === 'product' ? 'business_edit' : 'normal');
                    }),

                Select::make('file_type')
                    ->label('Định dạng file')
                    ->options(fn ($get): array => $get('module') === 'product'
                        ? match ($get('export_intent') ?? 'normal') {
                            'business_edit' => ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)'],
                            'product_transfer', 'system_backup' => ['xlsx' => 'Excel (XLSX) có manifest'],
                            default => ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)', 'xml' => 'XML', 'json' => 'JSON'],
                        }
                        : ($get('module') === 'dealer' ? ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)', 'json' => 'JSON'] : ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)', 'xml' => 'XML', 'json' => 'JSON']))
                    ->default('xlsx')
                    ->required(),

                Select::make('export_intent')
                    ->label('Mục đích xuất Product')
                    ->helperText('Để chỉnh sửa tên, giá và nội dung rồi nhập lại, chọn File chỉnh sửa. Product Transfer và System Backup là file bảo toàn dữ liệu: không chỉnh sửa ô, cột hoặc sheet sau khi xuất. Thông số kỹ thuật dùng quy trình Catalog riêng.')
                    ->options([
                        'normal' => 'Normal Export — tham khảo dữ liệu',
                        'business_edit' => 'File chỉnh sửa sản phẩm — sửa và nhập lại',
                        'product_transfer' => 'Product Transfer — chuyển môi trường, không chỉnh sửa file',
                        'system_backup' => 'System Backup — khôi phục toàn bộ có manifest',
                    ])
                    ->default('normal')
                    ->live()
                    ->afterStateUpdated(fn ($set) => $set('file_type', 'xlsx'))
                    ->visible(fn ($get) => $get('module') === 'product')
                    ->required(fn ($get) => $get('module') === 'product'),

                CheckboxList::make('field_groups')
                    ->label('Nhóm dữ liệu (bỏ trống = export tất cả)')
                    ->options(function ($get) {
                        $module = $get('module');
                        if (! $module) {
                            return [];
                        }
                        $groups = ModuleRegistry::fieldGroups($module);

                        return collect($groups)->mapWithKeys(fn ($g, $k) => [$k => $g['label']])->toArray();
                    })
                    ->columns(3)
                    ->visible(fn ($get): bool => ($get('export_intent') ?? 'normal') === 'normal'),
            ])
            ->action(function (array $data) {
                $this->authorizeTransfer($data['module'] ?? '', 'export');
                $intent = $data['export_intent'] ?? 'normal';
                if ($intent === 'product_transfer') {
                    $this->authorizeNamed('product_transfer.run');
                }
                if ($intent === 'system_backup') {
                    $this->authorizeNamed('system_restore.run');
                }

                $service = app(DataExportService::class);

                try {
                    $job = $service->export(
                        module: $data['module'],
                        fileType: $data['file_type'],
                        fieldGroups: $data['field_groups'] ?? [],
                        intent: $data['export_intent'] ?? 'normal',
                    );

                    if ($job->status === 'completed') {
                        $downloadPath = $service->getDownloadPath($job);

                        Notification::make()
                            ->success()
                            ->title('Export thành công!')
                            ->body("Đã export {$job->total_rows} dòng.")
                            ->send();

                        return response()->download(
                            $downloadPath,
                            $job->file_name,
                            ['Content-Type' => $this->getMimeType($data['file_type'])]
                        );
                    }
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Export thất bại')
                        ->body($e->getMessage())
                        ->send();
                }
            });
    }

    // ─── Import Action ───────────────────────────────────────────────

    protected function getImportAction(): Action
    {
        return Action::make('import')
            ->label('Import Dữ liệu')
            ->modalSubmitActionLabel('Xem trước dữ liệu')
            ->modalWidth('4xl')->stickyModalHeader()->stickyModalFooter()
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->form([
                Select::make('module')
                    ->label('Module')
                    ->options($this->getImportableModules())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, $set, $get): void {
                        $set('matching_key', $state === 'product' ? 'sku' : ($state === 'dealer' ? 'code' : 'id'));
                        if (! $get('mode')) {
                            $set('mode', $state === 'product' ? 'update' : 'create');
                        }
                    }),

                Select::make('file_type')
                    ->label('Định dạng file')
                    ->options(fn ($get): array => $get('module') === 'product'
                        ? (in_array($get('import_intent') ?? 'business', ['business', 'detect'], true)
                            ? ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)']
                            : ['xlsx' => 'Excel (XLSX) có manifest'])
                        : ['xlsx' => 'Excel (XLSX)', 'csv' => 'CSV (UTF-8)', 'json' => 'JSON'])
                    ->default('xlsx')
                    ->required(),

                Select::make('import_intent')->label('Mục đích nhập Product')
                    ->helperText('Chọn File chỉnh sửa cho Excel/CSV thông thường. Ô trống và cột không có trong file đều giữ nguyên; không dùng ô trống để xóa dữ liệu. Product Transfer và System Restore yêu cầu file gốc chưa chỉnh sửa, kèm manifest và checksum hợp lệ.')
                    ->options(['business' => 'File nghiệp vụ chỉnh sửa', 'detect' => 'Tự nhận diện contract', 'product_transfer' => 'Product Transfer', 'system_restore' => 'System Restore'])
                    ->default('business')->required(fn ($get) => $get('module') === 'product')
                    ->live()->afterStateUpdated(fn ($set) => $set('file_type', 'xlsx'))
                    ->visible(fn ($get) => $get('module') === 'product'),
                KeyValue::make('column_mapping')->label('Mapping cột (tùy chọn)')
                    ->keyLabel('Tên cột trong file')->valueLabel('Tên trường hệ thống')
                    ->helperText('Ví dụ: Giá bán → regular_price. Dùng _skip để bỏ cột. Đối chiếu theo SKU. Brand/category dùng brand_slug hoặc category_slug.')
                    ->visible(fn ($get) => $get('module') === 'product' && in_array($get('import_intent') ?? 'business', ['business', 'detect'], true)),

                Select::make('mode')
                    ->label('Chế độ import')
                    ->options([
                        'create' => 'Chỉ tạo mới (Create only)',
                        'update' => 'Chỉ cập nhật (Update existing)',
                        'upsert' => 'Tạo mới + Cập nhật (Upsert)',
                    ])
                    ->required()
                    ->live()
                    ->visible(fn ($get): bool => $get('module') !== 'product' || in_array($get('import_intent') ?? 'business', ['business', 'detect'], true)),

                Select::make('matching_key')
                    ->label('Trường khóa để match (cho Update/Upsert)')
                    ->options(function ($get) {
                        $module = $get('module');
                        if (! $module) {
                            return ['id' => 'ID'];
                        }

                        return $module === 'product' ? ['sku' => 'SKU'] : ModuleRegistry::matchingKeys($module);
                    })
                    ->default(fn ($get): string => $get('module') === 'product' ? 'sku' : ($get('module') === 'dealer' ? 'code' : 'id'))
                    ->required()
                    ->visible(fn ($get): bool => in_array($get('mode'), ['update', 'upsert'], true)
                        && ($get('module') !== 'product' || in_array($get('import_intent') ?? 'business', ['business', 'detect'], true))),

                FileUpload::make('import_file')
                    ->label('Chọn file')
                    ->required()
                    ->acceptedFileTypes(DataImportService::allowedMimeTypes())
                    ->maxSize(DataImportService::maxFileSizeKb())
                    ->storeFiles(false),
            ])
            ->action(function (array $data) {
                $this->authorizeTransfer($data['module'] ?? '', 'import');

                $service = app(DataImportService::class);
                $intent = $data['module'] === 'product' ? ($data['import_intent'] ?? 'business') : 'auto';
                if ($intent === 'product_transfer') {
                    $this->authorizeNamed('product_transfer.run');
                }
                if ($intent === 'system_restore') {
                    $this->authorizeNamed('system_restore.run');
                }

                $upload = $data['import_file'] ?? null;
                try {
                    if (! $upload instanceof TemporaryUploadedFile) {
                        throw new \InvalidArgumentException('Cần chọn file import mới.');
                    }

                    $job = $service->uploadAndPreview(
                        module: $data['module'],
                        filePath: $upload->getRealPath(),
                        originalName: $upload->getClientOriginalName(),
                        fileType: $data['file_type'],
                        mode: $data['mode'] ?? 'create',
                        matchingKey: $data['matching_key'] ?? ($data['module'] === 'product' ? 'sku' : ($data['module'] === 'dealer' ? 'code' : 'id')),
                        intent: $intent,
                        columnMapping: $data['column_mapping'] ?? [],
                    );
                    if ($job->mode === 'product_transfer') {
                        $this->authorizeNamed('product_transfer.run');
                    }
                    if ($job->mode === 'system_restore') {
                        $this->authorizeNamed('system_restore.run');
                    }

                    $page = $job->status === 'previewing'
                        ? ImportPreviewPage::class
                        : ImportResultPage::class;
                    $this->redirect($page::getUrl(['job' => $job->id]));
                } catch (\Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('Import thất bại')
                        ->body($e->getMessage())
                        ->send();
                } finally {
                    if ($upload instanceof TemporaryUploadedFile) {
                        $upload->delete();
                    }
                }
            });
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    public function importJobsQuery(): Builder
    {
        $query = DataImportJob::query();

        return auth()->user()?->isSuperAdmin() ? $query
            : $query->where('created_by', auth()->id())->whereIn('module', array_keys($this->getImportableModules()));
    }

    public function exportJobsQuery(): Builder
    {
        $query = DataExportJob::query();

        return auth()->user()?->isSuperAdmin() ? $query
            : $query->where('created_by', auth()->id())->whereIn('module', array_keys($this->getExportableModules()));
    }

    protected function getExportableModules(): array
    {
        $user = auth()->user();
        $modules = [];

        foreach (ModuleRegistry::modules() as $key => $label) {
            $perm = "{$key}.export";
            if ($user->isSuperAdmin() || $user->can($perm)) {
                $modules[$key] = $label;
            }
        }

        return $modules;
    }

    protected function getImportableModules(): array
    {
        $user = auth()->user();
        $modules = [];

        foreach (ModuleRegistry::modules() as $key => $label) {
            $perm = "{$key}.import";
            if ($user->isSuperAdmin() || $user->can($perm)) {
                $modules[$key] = $label;
            }
        }

        return $modules;
    }

    protected function getMimeType(string $fileType): string
    {
        return match ($fileType) {
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'csv' => 'text/csv; charset=UTF-8',
            'xml' => 'application/xml',
            'json' => 'application/json',
            default => 'application/octet-stream',
        };
    }

    protected function authorizeTransfer(string $module, string $action): void
    {
        $permission = "{$module}.{$action}";

        abort_unless(
            auth()->user()?->isSuperAdmin() || auth()->user()?->can($permission),
            403
        );
    }

    protected function authorizeNamed(string $permission): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->can($permission), 403);
    }
}
