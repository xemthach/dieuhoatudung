<?php

namespace App\Filament\Pages;

use App\Models\MediaFile;
use App\Models\Product;
use App\Services\AI\AITechnicalLogger;
use App\Services\Settings\UploadSettingService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ContentMediaLibrary extends Page
{
    protected string $view = 'filament.pages.content-media-library';

    public ?int $productId = null;

    public string $path = '';

    public string $disk = 'public';

    public string $classification = 'product_photo';

    public string $unitRole = 'general';

    public string $permission = '';

    public string $source = '';

    public string $alt = '';

    public static function getNavigationGroup(): ?string
    {
        return 'Nội dung';
    }

    public static function getNavigationLabel(): string
    {
        return 'Thư viện ảnh nội dung';
    }

    public function getTitle(): string
    {
        return 'Ảnh và nguồn cho bài viết';
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isSuperAdmin();
    }

    public function register(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->validate([
            'path' => ['required', 'string', 'max:255'], 'disk' => ['required', Rule::in(['public', 'r2'])],
            'classification' => ['required', Rule::in(['product_photo', 'illustration', 'installation'])],
            'productId' => ['nullable', 'required_if:classification,product_photo', 'integer', 'exists:products,id'],
            'unitRole' => ['required', Rule::in(['indoor', 'outdoor', 'set', 'general'])],
            'permission' => ['required', Rule::in(['owned', 'licensed'])],
            'source' => ['required', 'string', 'max:2000'], 'alt' => ['required', 'string', 'max:255'],
        ]);
        if (str_contains($this->path, '..') || str_starts_with($this->path, '/') || str_contains($this->path, '\\')) {
            throw ValidationException::withMessages(['path' => 'Cần đường dẫn tương đối trong storage đã cấu hình.']);
        }
        $product = $this->classification === 'product_photo' ? Product::findOrFail($this->productId) : null;
        if ($product && ! in_array($this->path, array_merge([$product->main_image], (array) $product->gallery_json), true)) {
            throw ValidationException::withMessages(['path' => 'Ảnh cần có trong ảnh chính hoặc gallery của đúng Product đã chọn.']);
        }
        $disk = Storage::disk($this->disk);
        if (! $disk->exists($this->path)) {
            throw ValidationException::withMessages(['path' => 'Không tìm thấy tệp.']);
        }
        $bytes = $disk->size($this->path);
        if ($bytes > app(UploadSettingService::class)->imageMaxSizeKb() * 1024) {
            throw ValidationException::withMessages(['path' => 'Tệp vượt giới hạn ảnh.']);
        }
        $image = $disk->get($this->path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($image);
        if (! in_array($mime, app(UploadSettingService::class)->allowedImageTypes(), true) || ! @getimagesizefromstring($image)) {
            throw ValidationException::withMessages(['path' => 'Tệp cần là ảnh hợp lệ theo cấu hình MIME.']);
        }
        $media = MediaFile::updateOrCreate(['path' => $this->path], [
            'disk' => $this->disk, 'mime_type' => $mime, 'size' => $bytes, 'original_name' => basename($this->path),
            'source_type' => $product ? Product::class : 'editorial', 'source_id' => $product?->id,
            'content_evidence_json' => ['classification' => $this->classification, 'permission' => $this->permission,
                'source' => $this->source, 'alt' => $this->alt, 'unit_role' => $this->unitRole,
                'model_code' => $product?->model_code, 'sku' => $product?->sku, 'brand_id' => $product?->brand_id,
                'identity_status' => $product ? 'verified' : 'illustration', 'sha256' => hash('sha256', $image),
                'reviewed_by' => auth()->id(), 'reviewed_at' => now()->toIso8601String()],
        ]);
        app(AITechnicalLogger::class)->event('content_media', 'content_media_registered', 'Image evidence registered by an administrator.', [
            'actor_id' => auth()->id(), 'media_id' => $media->id, 'product_id' => $product?->id,
            'classification' => $this->classification, 'evidence_sha256' => hash('sha256', json_encode($media->content_evidence_json)),
        ]);
        Notification::make()->success()->title('Đã đăng ký ảnh và bằng chứng sử dụng')->send();
    }

    public function products(): array
    {
        return Product::orderBy('model_code')->get(['id', 'model_code', 'name'])
            ->mapWithKeys(fn ($product) => [$product->id => $product->model_code ?: ($product->name ?: 'Product #'.$product->id)])->all();
    }

    public function media()
    {
        return MediaFile::whereNotNull('content_evidence_json')->latest()->limit(100)->get();
    }
}
