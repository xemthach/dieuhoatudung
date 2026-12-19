<?php

namespace App\Filament\Pages;

use App\Models\MediaFile;
use App\Services\Dealer\DealerMediaService;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Media\MediaDiskService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

final class DealerCoverLibrary extends Page
{
    use WithFileUploads;

    protected string $view = 'filament.pages.dealer-cover-library';

    public string $path = '';

    public string $disk = 'public';

    public string $permission = '';

    public string $source = '';

    public string $alt = '';

    public string $tags = '';

    public bool $active = true;

    /** @var array<int, TemporaryUploadedFile> */
    public array $uploads = [];

    public static function getNavigationGroup(): ?string
    {
        return 'Đại lý';
    }

    public static function getNavigationLabel(): string
    {
        return 'Thư viện ảnh bìa đại lý';
    }

    public function getTitle(): string
    {
        return 'Ảnh bìa đại lý (cover wallpaper)';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->can('dealer.edit') || $user?->can('dealer.create'));
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->disk = app(MediaDiskService::class)->getUploadDisk();
    }

    public function register(): void
    {
        abort_unless(auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create'), 403);
        $this->validate([
            'path' => ['required', 'string', 'max:255'],
            'disk' => ['required', Rule::in(['public', 'r2'])],
            'permission' => ['required', Rule::in(['owned', 'licensed'])],
            'source' => ['required', 'string', 'max:2000'],
            'alt' => ['required', 'string', 'max:255'],
            'tags' => ['nullable', 'string', 'max:500'],
            'active' => ['boolean'],
        ]);
        app(DealerMediaService::class)->registerExisting(
            $this->path,
            $this->disk,
            $this->permission,
            $this->source,
            $this->alt,
            $this->active,
            $this->tagList(),
        );
        Notification::make()->success()->title('Đã đăng ký ảnh bìa')->send();
        $this->path = '';
    }

    public function saveUploads(): void
    {
        abort_unless(auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create'), 403);
        $this->validate([
            'uploads' => ['required', 'array', 'min:1', 'max:20'],
            'uploads.*' => ['file'],
            'permission' => ['required', Rule::in(['owned', 'licensed'])],
            'source' => ['required', 'string', 'max:2000'],
        ]);
        app(DealerMediaService::class)->storeUploads($this->uploads, $this->permission, $this->source, $this->active, $this->tagList());
        $this->uploads = [];
        Notification::make()->success()->title('Đã tải ảnh bìa')->send();
    }

    public function toggleActive(int $id): void
    {
        abort_unless(auth()->user()?->can('dealer.edit'), 403);
        $media = MediaFile::findOrFail($id);
        $active = ! filter_var(data_get($media->content_evidence_json, 'active'), FILTER_VALIDATE_BOOLEAN);
        app(DealerMediaService::class)->setActive($media, $active);
    }

    public function media()
    {
        return MediaFile::query()
            ->where('content_evidence_json->classification', DealerMediaService::CLASSIFICATION)
            ->latest()
            ->limit(100)
            ->get();
    }

    public function snapshot(): array
    {
        $settings = app(DealerOnboardingSettings::class);
        $keys = ['logo_default_mode', 'logo_initials_rule', 'logo_background', 'logo_foreground', 'logo_size', 'logo_radius', 'logo_palette', 'default_logo', 'cover_collection', 'random_cover_enabled', 'default_cover'];
        $out = [];
        foreach ($keys as $key) {
            $row = $settings->describe($key);
            $out[$key] = ['value' => $row['effective'], 'source' => $row['source']];
        }

        return $out;
    }

    /** @return list<string> */
    private function tagList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->tags))));
    }
}
