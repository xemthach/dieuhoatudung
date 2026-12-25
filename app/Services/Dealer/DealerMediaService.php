<?php

namespace App\Services\Dealer;

use App\Models\Dealer;
use App\Models\MediaFile;
use App\Services\Media\MediaDiskService;
use App\Services\Settings\UploadSettingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class DealerMediaService
{
    public const CLASSIFICATION = 'dealer_cover';

    /** @var list<string> */
    private array $generatedInitialsPaths = [];

    public function __construct(
        private DealerOnboardingSettings $onboarding,
        private MediaDiskService $media,
        private UploadSettingService $uploads,
    ) {}

    public function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $words = array_values(array_filter($words, static fn (string $w): bool => $w !== ''));
        if ($words === []) {
            return '??';
        }
        if (count($words) === 1) {
            return mb_strtoupper(mb_substr($words[0], 0, 2));
        }
        $rule = (string) $this->onboarding->get('logo_initials_rule');
        $pair = $rule === 'last_two' ? array_slice($words, -2) : array_slice($words, 0, 2);

        return mb_strtoupper(mb_substr($pair[0], 0, 1).mb_substr($pair[1], 0, 1));
    }

    public function generateInitialsLogo(string $name): string
    {
        if (! function_exists('imagecreatetruecolor')
            || ! function_exists('imagettftext')
            || ! function_exists('imagettfbbox')
            || ! function_exists('imagepng')) {
            throw new \RuntimeException('GD_UNAVAILABLE');
        }
        $font = $this->trueTypeFont();
        $size = (int) $this->onboarding->get('logo_size');
        $radius = min((int) $this->onboarding->get('logo_radius'), intdiv($size, 2));
        $letters = $this->initials($name);
        $bgHex = $this->backgroundFor($name);
        $fgHex = (string) $this->onboarding->get('logo_foreground');
        $im = imagecreatetruecolor($size, $size);
        if (! $im instanceof \GdImage) {
            throw new \RuntimeException('GD_UNAVAILABLE');
        }
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        [$br, $bg, $bb] = $this->hexRgb($bgHex);
        [$fr, $fg, $fb] = $this->hexRgb($fgHex);
        $this->fillRounded($im, $size, $radius, imagecolorallocate($im, $br, $bg, $bb));
        $this->drawCenteredText($im, $letters, $font, $size, imagecolorallocate($im, $fr, $fg, $fb));
        ob_start();
        $encoded = imagepng($im);
        $png = (string) ob_get_clean();
        imagedestroy($im);
        if (! $encoded || $png === '') {
            throw new \RuntimeException('INITIALS_LOGO_ENCODE_FAILED');
        }
        $relative = 'dealer-onboarding/initials/'.hash('sha256', implode('|', [$letters, $bgHex, $fgHex, $size, $radius, $font, $name])).'.png';
        $disk = $this->media->getUploadDisk();
        if (Storage::disk($disk)->exists($relative)) {
            return $relative;
        }
        if (! Storage::disk($disk)->put($relative, $png, 'public') || ! Storage::disk($disk)->exists($relative)) {
            throw new \RuntimeException('INITIALS_LOGO_STORE_FAILED');
        }
        $this->generatedInitialsPaths[] = $relative;

        return $relative;
    }

    public function generatedInitialsLogoPath(mixed $value = null): ?string
    {
        $path = $this->filledPath($value);
        if ($path !== null && in_array($path, $this->generatedInitialsPaths, true)) {
            return $path;
        }

        return null;
    }

    public function cleanupGeneratedInitialsLogo(?string $path): void
    {
        if ($path === null || ! in_array($path, $this->generatedInitialsPaths, true)) {
            return;
        }

        $this->generatedInitialsPaths = array_values(array_filter(
            $this->generatedInitialsPaths,
            static fn (string $candidate): bool => $candidate !== $path,
        ));
        try {
            if (! Dealer::query()->where('logo', $path)->exists()) {
                Storage::disk($this->media->getUploadDisk())->delete($path);
            }
        } catch (\Throwable $error) {
            Log::warning('dealer_initials_logo_cleanup_failed', [
                'path' => $path,
                'error_code' => $error::class,
            ]);
        }
    }

    public function projectDefaultLogo(): ?string
    {
        foreach ([$this->onboarding->get('default_logo'), setting('branding.logo_image')] as $path) {
            $normalized = $this->safeRelativePath(is_array($path) ? (string) collect($path)->first() : (string) $path);
            if ($normalized !== null && $this->fileExists($normalized)) {
                return $normalized;
            }
        }

        return null;
    }

    public function chooseCover(?string $excludePath = null): ?string
    {
        $exclude = $this->safeRelativePath((string) $excludePath);
        $paths = array_keys($this->coverOptions());
        if ($exclude !== null) {
            $paths = array_values(array_filter($paths, static fn (string $p): bool => $p !== $exclude));
        }
        $configured = $this->safeRelativePath((string) $this->onboarding->get('default_cover'));
        if (! $this->onboarding->get('random_cover_enabled')) {
            return $configured && $this->fileExists($configured) ? $configured : null;
        }
        if ($paths === []) {
            return $configured && $this->fileExists($configured) ? $configured : null;
        }

        return $paths[random_int(0, count($paths) - 1)];
    }

    /** @return array<string, string> */
    public function coverOptions(): array
    {
        $collection = (string) $this->onboarding->get('cover_collection');
        $options = [];
        $rows = MediaFile::query()
            ->where('content_evidence_json->classification', self::CLASSIFICATION)
            ->where('content_evidence_json->collection', $collection)
            ->whereIn('content_evidence_json->permission', ['owned', 'licensed'])
            ->where('content_evidence_json->active', true)
            ->orderBy('path')
            ->get();
        foreach ($rows as $media) {
            $path = $this->safeRelativePath((string) $media->path);
            if ($path === null || ! in_array($media->disk, ['public', 'r2'], true)) {
                continue;
            }
            if (! Storage::disk($media->disk)->exists($path)) {
                continue;
            }
            $evidence = is_array($media->content_evidence_json) ? $media->content_evidence_json : [];
            $label = (string) ($evidence['alt'] ?? $media->original_name ?? $path);
            $options[$path] = $label !== '' ? $label : $path;
        }

        return $options;
    }

    public function selectionSignature(string $field, string $path): string
    {
        return hash_hmac('sha256', (auth()->id() ?? 'guest').'|'.$field.'|'.$path, (string) config('app.key'));
    }

    public function isSignedSelection(string $field, string $path, ?string $signature): bool
    {
        return filled($signature) && hash_equals($this->selectionSignature($field, $path), $signature);
    }

    public function prepare(array $attributes, ?string $logoMode = null): array
    {
        $logo = $this->filledPath($attributes['logo'] ?? null);
        if ($logo === null) {
            $mode = $logoMode ?? (string) $this->onboarding->get('logo_default_mode');
            $name = (string) ($attributes['name'] ?? '');
            $attributes['logo'] = match ($mode) {
                'INITIALS_LOGO' => $name !== '' ? $this->generateInitialsLogo($name) : null,
                'PROJECT_DEFAULT' => $this->projectDefaultLogo(),
                default => null,
            };
        } else {
            $attributes['logo'] = $logo;
        }

        $cover = $this->filledPath($attributes['cover_image'] ?? null);
        if ($cover === null) {
            $attributes['cover_image'] = $this->chooseCover();
        } else {
            $attributes['cover_image'] = $cover;
        }

        return $attributes;
    }

    public function registerExisting(string $path, string $disk, string $permission, string $source, string $alt, bool $active = true, array $tags = [], ?string $collection = null): MediaFile
    {
        $this->authorizeLibraryWrite();
        $disk = $disk === 'r2' ? 'r2' : 'public';
        $relative = $this->assertReadableImage($path, $disk);
        $existing = MediaFile::query()->where('path', $relative)->first();
        if ($existing) {
            $class = data_get($existing->content_evidence_json, 'classification');
            if ($class !== null && $class !== self::CLASSIFICATION) {
                throw ValidationException::withMessages(['path' => 'Đường dẫn đã thuộc thư viện nội dung khác.']);
            }
        }
        $bytes = Storage::disk($disk)->get($relative);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $this->assertAllowedImage($mime, strlen($bytes));
        if (! in_array($permission, ['owned', 'licensed'], true)) {
            throw ValidationException::withMessages(['permission' => 'Quyền sử dụng cần owned hoặc licensed.']);
        }

        return MediaFile::updateOrCreate(['path' => $relative], [
            'disk' => $disk,
            'mime_type' => $mime,
            'size' => strlen($bytes),
            'original_name' => basename($relative),
            'source_type' => 'dealer_cover',
            'public_url' => media_url($relative),
            'is_synced_to_r2' => (bool) ($existing?->is_synced_to_r2),
            'r2_key' => $existing?->r2_key,
            'content_evidence_json' => [
                'classification' => self::CLASSIFICATION,
                'permission' => $permission,
                'source' => $source,
                'alt' => $alt,
                'active' => $active,
                'tags' => array_values(array_filter($tags, 'is_string')),
                'collection' => $collection ?: (string) $this->onboarding->get('cover_collection'),
                'sha256' => hash('sha256', $bytes),
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function storeUploads(array $files, string $permission, string $source, bool $active = true, array $tags = []): array
    {
        $this->authorizeLibraryWrite();
        $directory = 'dealer-onboarding/covers';
        $stored = [];
        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $this->assertAllowedImage($file->getMimeType(), (int) $file->getSize());
            $path = $this->media->putUploadedFile($file, $directory);
            $stored[] = $this->registerExisting(
                $path,
                $this->media->getUploadDisk(),
                $permission,
                $source,
                pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) ?: basename($path),
                $active,
                $tags
            );
        }

        return $stored;
    }

    public function setActive(MediaFile $media, bool $active): void
    {
        $this->authorizeLibraryWrite();
        $evidence = is_array($media->content_evidence_json) ? $media->content_evidence_json : [];
        if (($evidence['classification'] ?? '') !== self::CLASSIFICATION) {
            throw ValidationException::withMessages(['media' => 'Không phải ảnh bìa đại lý.']);
        }
        $evidence['active'] = $active;
        $media->update(['content_evidence_json' => $evidence]);
    }

    public function safeRelativePath(?string $path): ?string
    {
        if ($path === null || $path === '' || $path === '{}' || $path === '[]') {
            return null;
        }
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, ':')) {
            return null;
        }
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $this->media->toRelativePath($path);
        }

        return $this->media->normalizePath($path) ?: null;
    }

    private function authorizeLibraryWrite(): void
    {
        abort_unless((bool) (auth()->user()?->can('dealer.edit') || auth()->user()?->can('dealer.create')), 403);
    }

    private function trueTypeFont(): string
    {
        $candidates = [
            storage_path('app/private/fonts/DejaVuSans.ttf'),
            base_path('vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf'),
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }
        throw new \RuntimeException('TTF_FONT_UNAVAILABLE');
    }

    private function drawCenteredText(\GdImage $im, string $text, string $font, int $canvas, int $color): void
    {
        $maxWidth = (int) ($canvas * 0.72);
        $fontSize = max(12, (int) ($canvas * 0.38));
        $box = imagettfbbox($fontSize, 0, $font, $text);
        while ($fontSize > 12 && ($box[2] - $box[0]) > $maxWidth) {
            $fontSize--;
            $box = imagettfbbox($fontSize, 0, $font, $text);
        }
        $textWidth = $box[2] - $box[0];
        $textHeight = $box[1] - $box[7];
        $x = (int) (($canvas - $textWidth) / 2 - $box[0]);
        $y = (int) (($canvas - $textHeight) / 2 - $box[7]);
        imagettftext($im, $fontSize, 0, $x, $y, $color, $font, $text);
    }

    private function assertReadableImage(string $path, string $disk): string
    {
        $relative = $this->safeRelativePath($path);
        if ($relative === null) {
            throw ValidationException::withMessages(['path' => 'Đường dẫn không hợp lệ.']);
        }
        if (! Storage::disk($disk)->exists($relative)) {
            throw ValidationException::withMessages(['path' => 'Không tìm thấy tệp trên disk đã chọn.']);
        }

        return $relative;
    }

    private function assertAllowedImage(?string $mime, int $bytes): void
    {
        if (! in_array($mime, $this->uploads->allowedImageTypes(), true)) {
            throw ValidationException::withMessages(['path' => 'Định dạng ảnh không được phép.']);
        }
        if ($bytes <= 0 || $bytes > $this->uploads->imageMaxSizeKb() * 1024) {
            throw ValidationException::withMessages(['path' => 'Tệp vượt giới hạn ảnh.']);
        }
    }

    private function filledPath(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = collect($value)->first();
        }

        return $this->safeRelativePath(is_string($value) ? $value : null);
    }

    private function fileExists(string $path): bool
    {
        try {
            return Storage::disk($this->media->getUploadDisk())->exists($path) || Storage::disk('public')->exists($path);
        } catch (\Throwable) {
            return false;
        }
    }

    private function backgroundFor(string $name): string
    {
        $palette = $this->onboarding->get('logo_palette');
        if (is_array($palette) && $palette !== []) {
            return $palette[(int) sprintf('%u', crc32($name)) % count($palette)];
        }

        return (string) $this->onboarding->get('logo_background');
    }

    /** @return array{0:int,1:int,2:int} */
    private function hexRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (! preg_match('/^[0-9A-Fa-f]{6}$/', $hex)) {
            $hex = '0F766E';
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    private function fillRounded(\GdImage $im, int $size, int $radius, int $color): void
    {
        if ($radius <= 0) {
            imagefilledrectangle($im, 0, 0, $size - 1, $size - 1, $color);

            return;
        }
        imagefilledrectangle($im, $radius, 0, $size - $radius - 1, $size - 1, $color);
        imagefilledrectangle($im, 0, $radius, $size - 1, $size - $radius - 1, $color);
        imagefilledellipse($im, $radius, $radius, $radius * 2, $radius * 2, $color);
        imagefilledellipse($im, $size - $radius - 1, $radius, $radius * 2, $radius * 2, $color);
        imagefilledellipse($im, $radius, $size - $radius - 1, $radius * 2, $radius * 2, $color);
        imagefilledellipse($im, $size - $radius - 1, $size - $radius - 1, $radius * 2, $radius * 2, $color);
    }
}
