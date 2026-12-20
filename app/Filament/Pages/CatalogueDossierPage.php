<?php

namespace App\Filament\Pages;

use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierPage;
use App\Models\CatalogDossierReview;
use App\Models\CatalogDossierSource;
use App\Models\CatalogDossierStatement;
use App\Models\Product;
use App\Services\Catalogue\CatalogueProductExchange;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class CatalogueDossierPage extends Page
{
    use WithFileUploads;
    use WithPagination;

    protected string $view = 'filament.pages.catalogue-dossier';

    protected static ?string $slug = 'catalogue-dossier';

    protected static ?int $navigationSort = 12;

    public $importFile = null;

    #[Locked]
    public ?array $preview = null;

    #[Locked]
    public ?string $previewDigest = null;

    public int|string|null $linkModelId = null;

    public int|string|null $linkProductId = null;

    public string $reviewReason = '';

    #[Locked]
    public ?int $completedBatchId = null;

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-book-open';
    }

    public static function getNavigationLabel(): string
    {
        return 'Hồ sơ catalogue';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Sản phẩm';
    }

    public function getTitle(): string
    {
        return 'Hồ sơ catalogue sản phẩm';
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        abort_unless(Schema::hasTable('catalog_dossier_reviews'), 503, 'Hồ sơ catalogue cần hoàn tất migration sau backup.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && ($user->isSuperAdmin() || $user->can('catalogue_dossier.view')
            || $user->can('catalogue_dossier.import') || $user->can('catalogue_dossier.export')
            || $user->can('catalogue_dossier.review')));
    }

    public function export(string $format): BinaryFileResponse
    {
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->can('catalogue_dossier.export'), 403);
        $path = app(CatalogueProductExchange::class)->export($format);

        return response()->download($path)->deleteFileAfterSend();
    }

    public function previewImport(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->can('catalogue_dossier.import'), 403);
        $this->validate(['importFile' => ['required', 'file', 'max:10240', 'extensions:csv,json,xlsx']]);
        $format = strtolower($this->importFile->getClientOriginalExtension());
        try {
            $this->preview = app(CatalogueProductExchange::class)->preview($this->importFile->getRealPath(), $format);
            $this->previewDigest = $this->preview['database_digest'];
            Notification::make()->title($this->preview['valid'] ? 'Preview đã sẵn sàng' : 'Tệp có lỗi cần xử lý')
                ->body($this->preview['valid'] ? 'Chưa thay đổi dữ liệu. Xem số bản ghi và xác nhận trước khi nhập.' : implode(' ', $this->preview['errors']))
                ->color($this->preview['valid'] ? 'success' : 'danger')->send();
        } catch (\Throwable $exception) {
            $this->preview = null;
            $this->previewDigest = null;
            Notification::make()->title('Không đọc được tệp catalogue')->body($this->safeError($exception))->danger()->send();
        }
    }

    public function commitImport(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->can('catalogue_dossier.import'), 403);
        if (! $this->preview || ! ($this->preview['valid'] ?? false) || ! $this->previewDigest || ! $this->importFile) {
            throw new RuntimeException('Cần có preview hợp lệ trước khi ghi.');
        }
        try {
            $batch = app(CatalogueProductExchange::class)->commit(
                $this->importFile->getRealPath(),
                strtolower($this->importFile->getClientOriginalExtension()),
                $this->previewDigest,
                $this->preview['checksum'],
                auth()->id(),
            );
            $this->reset(['importFile', 'preview', 'previewDigest']);
            $this->completedBatchId = $batch->id;
            Notification::make()->title('Đã nhập hồ sơ catalogue')->body('Mã lô: '.$batch->id.' · trạng thái '.$batch->status)->success()->send();
        } catch (\Throwable $exception) {
            Notification::make()->title('Lô nhập đã bị hủy an toàn')->body($this->safeError($exception))->danger()->send();
        }
    }

    public function counts(): array
    {
        return [
            'sources' => CatalogDossierSource::query()->count(),
            'models' => CatalogDossierModel::query()->count(),
            'statements' => CatalogDossierStatement::query()->count(),
            'pages' => CatalogDossierPage::query()->count(),
        ];
    }

    public function dossierModels()
    {
        return CatalogDossierModel::query()->with(['source', 'product', 'statements'])->latest('id')->paginate(30);
    }

    public function productOptions(): array
    {
        return Product::query()->orderBy('brand_id')->orderBy('model_code')->limit(1000)
            ->get(['id', 'name', 'model_code', 'sku'])
            ->mapWithKeys(fn (Product $product) => [$product->id => trim(($product->model_code ?: $product->sku ?: '').' · '.$product->name)])
            ->all();
    }

    public function dossierModelOptions(): array
    {
        return CatalogDossierModel::query()->where('role', '!=', 'unresolved_mention')
            ->with('source')->orderBy('model_raw')->get()
            ->mapWithKeys(fn (CatalogDossierModel $model) => [$model->id => $model->model_raw.' · '.$model->source?->source_code.' · '.$model->role])
            ->all();
    }

    public function linkProduct(): void
    {
        abort_unless($this->canReview(), 403);
        $data = $this->validate([
            'linkModelId' => ['required', 'integer', 'exists:catalog_dossier_models,id'],
            'linkProductId' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'reviewReason' => ['required', 'string', 'min:12', 'max:2000'],
        ]);
        DB::transaction(function () use ($data): void {
            $model = CatalogDossierModel::query()->lockForUpdate()->findOrFail($data['linkModelId']);
            if ($model->role === 'unresolved_mention') {
                throw ValidationException::withMessages([
                    'linkModelId' => 'Chuỗi ứng viên chưa được xác minh. Chọn model đã được xác định vai trò; đối chiếu mã ứng viên với trang PDF nguồn trước khi sử dụng.',
                ]);
            }
            $model->update(['product_id' => $data['linkProductId'], 'review_state' => 'needs_review']);
            $model->statements()->update(['review_state' => 'needs_review', 'reviewed_by' => null, 'reviewed_at' => null, 'review_reason' => null]);
            $this->recordReview($model, null, 'link_product', $data['reviewReason']);
        });
        $this->reviewReason = '';
        Cache::increment('search:rated:revision');
        Notification::make()->title('Đã lưu liên kết ở trạng thái chờ duyệt')->success()->send();
    }

    public function approveModel(int $modelId): void
    {
        abort_unless($this->canReview(), 403);
        $reason = $this->validate(['reviewReason' => ['required', 'string', 'min:12', 'max:2000']])['reviewReason'];
        DB::transaction(function () use ($modelId, $reason): void {
            $model = CatalogDossierModel::query()->with('source')->lockForUpdate()->findOrFail($modelId);
            if ($model->role === 'unresolved_mention') {
                throw ValidationException::withMessages(['reviewReason' => 'Chuỗi ứng viên cần được xác minh danh tính trước khi duyệt. Đối chiếu trang PDF nguồn và chọn model đã xác định vai trò.']);
            }
            if (! $model->product()->exists()) {
                throw ValidationException::withMessages(['reviewReason' => 'Cần chọn một Product còn tồn tại và lưu liên kết trước khi duyệt.']);
            }
            $this->verifySourceFile($model->source);
            $model->update(['review_state' => 'approved']);
            $this->recordReview($model, null, 'approve_model_link', $reason);
        });
        $this->reviewReason = '';
        Cache::increment('search:rated:revision');
        Notification::make()->title('Liên kết Product đã duyệt')->success()->send();
    }

    public function approveStatement(int $statementId): void
    {
        abort_unless($this->canReview(), 403);
        $reason = $this->validate(['reviewReason' => ['required', 'string', 'min:12', 'max:2000']])['reviewReason'];
        DB::transaction(function () use ($statementId, $reason): void {
            $statement = CatalogDossierStatement::query()->with(['model.source'])->lockForUpdate()->findOrFail($statementId);
            if ($statement->kind === 'mention') {
                throw ValidationException::withMessages(['reviewReason' => 'Chuỗi OCR/ứng viên cần được xác minh từ trang PDF trước khi có thể công bố.']);
            }
            if (! $statement->model->product()->exists() || $statement->model->review_state !== 'approved') {
                throw ValidationException::withMessages(['reviewReason' => 'Cần lưu và duyệt liên kết model với Product còn tồn tại trước khi duyệt thông tin.']);
            }
            $this->verifySourceFile($statement->model->source);
            $statement->update(['review_state' => 'approved', 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_reason' => $reason]);
            $this->recordReview($statement->model, $statement, 'approve_statement', $reason);
        });
        $this->reviewReason = '';
        Cache::increment('search:rated:revision');
        Notification::make()->title('Thông tin catalogue đã duyệt')->success()->send();
    }

    private function canReview(): bool
    {
        return (bool) (auth()->user()?->isSuperAdmin() || auth()->user()?->can('catalogue_dossier.review'));
    }

    private function verifySourceFile($source): void
    {
        $relative = ltrim((string) $source?->relative_path, '/\\');
        if ($relative === '') {
            throw ValidationException::withMessages(['reviewReason' => 'Nguồn PDF chưa có đường dẫn để đối chiếu. Hãy bổ sung đúng tệp nguồn trước khi duyệt.']);
        }
        $root = realpath(config('catalogue.source_root'));
        $path = $root ? realpath($root.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative)) : false;
        if (! $root || ! $path || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw ValidationException::withMessages(['reviewReason' => 'Không tìm thấy PDF trong kho nguồn catalogue. Hãy kiểm tra tệp nguồn và CATALOGUE_SOURCE_ROOT.']);
        }
        if (! is_readable($path) || ! hash_equals($source->sha256, hash_file('sha256', $path))) {
            throw ValidationException::withMessages(['reviewReason' => 'PDF không đọc được hoặc SHA-256 không khớp. Hãy cung cấp đúng bản PDF đã đăng ký trước khi duyệt.']);
        }
    }

    private function recordReview(CatalogDossierModel $model, ?CatalogDossierStatement $statement, string $action, string $reason): void
    {
        CatalogDossierReview::query()->create([
            'catalog_dossier_model_id' => $model->id, 'catalog_dossier_statement_id' => $statement?->id,
            'actor_id' => auth()->id(), 'action' => $action, 'reason' => $reason,
            'evidence_digest' => hash('sha256', json_encode([$model->model_key, $statement?->fingerprint, $action, $reason], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ]);
    }

    private function safeError(\Throwable $exception): string
    {
        return mb_substr(preg_replace('/[\r\n]+/', ' ', $exception->getMessage()) ?: 'Lỗi xử lý tệp.', 0, 300);
    }
}
