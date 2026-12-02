<?php

namespace App\Services\Media;

use App\Models\MediaFile;
use App\Services\Settings\SettingService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Central service for all media storage operations.
 *
 * Determines the active disk (R2 or local public) and provides
 * helper methods for URL resolution, path normalization, and
 * file existence checks.
 *
 * R2 enablement, credential validation, and disk selection use the canonical
 * R2 connection service. Invalid enabled R2 settings select local storage and
 * produce an explicit error log plus status for the Admin screens.
 */
class MediaDiskService
{
    public function __construct(
        private SettingService $settingService,
        private R2ConnectionService $r2Connection,
    ) {}

    /**
     * Check the canonical R2 setting.
     */
    public function isR2Enabled(): bool
    {
        return $this->r2Connection->isEnabled();
    }

    /**
     * Check if R2 configuration is complete and valid.
     * This validates structure only. The diagnostic verifies S3 API access.
     */
    public function r2ConfigValid(): bool
    {
        return $this->r2Connection->configurationStatus()['valid'];
    }

    /** @return array{disk:string,r2_enabled:bool,r2_valid:bool,error_code:?string,cdn:string} */
    public function uploadStatus(): array
    {
        $status = $this->r2Connection->configurationStatus();
        $disk = $status['valid'] ? 'r2' : 'public';
        return [
            'disk' => $disk,
            'r2_enabled' => $status['enabled'],
            'r2_valid' => $status['valid'],
            'error_code' => $status['valid'] || ! $status['enabled'] ? null : $status['code'],
            'cdn' => $status['checks']['public_cdn'],
        ];
    }

    /**
     * Get the active upload disk name.
     *
     * - R2 enabled + config valid → 'r2'
     * - R2 enabled but config invalid → 'public' (with warning log)
     * - R2 disabled → 'public' (local storage)
     */
    public function getUploadDisk(): string
    {
        $status = $this->uploadStatus();
        if ($status['error_code'] !== null) {
            Log::warning('r2_upload_disk_fallback', ['error_code' => $status['error_code'], 'fallback_disk' => $status['disk']]);
        }
        return $status['disk'];
    }

    /**
     * Resolve a public URL for a media path.
     * Delegates to the media_url() helper which checks R2 sync status.
     */
    public function getPublicUrl(?string $path, ?string $fallback = null): ?string
    {
        return media_url($path, $fallback);
    }

    /**
     * Normalize a path: strip leading/trailing slashes, remove /storage/ prefix.
     * Also extracts relative path from full URLs if they match known base URLs.
     */
    public function normalizePath(?string $path): string
    {
        if (empty($path)) return '';

        // If it's a full URL, try to extract relative path
        if ($this->isFullUrl($path)) {
            $path = $this->toRelativePath($path) ?? $path;
        }

        // Strip leading /storage/
        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        }

        return trim($path, '/');
    }

    /**
     * Check if a value is a full URL (external or CDN).
     */
    public function isFullUrl(?string $value): bool
    {
        return !empty($value) && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Convert a full URL to a relative path by stripping known base URLs.
     * Returns null if the URL doesn't match any known base.
     */
    public function toRelativePath(?string $urlOrPath): ?string
    {
        if (empty($urlOrPath)) return null;

        // Already relative
        if (!$this->isFullUrl($urlOrPath)) {
            $path = $urlOrPath;
            if (str_starts_with($path, '/storage/')) {
                $path = substr($path, strlen('/storage/'));
            }
            return ltrim($path, '/');
        }

        // Try to strip known base URLs
        $baseUrls = [];

        // APP_URL/storage
        $appUrl = config('app.url');
        if ($appUrl) {
            $baseUrls[] = rtrim($appUrl, '/') . '/storage';
        }

        // R2 CDN URL
        $r2PublicUrl = $this->settingService->get('r2_storage.r2_public_url');
        if ($r2PublicUrl) {
            $defaultFolder = $this->settingService->get('r2_storage.r2_default_folder');
            if ($defaultFolder) {
                $baseUrls[] = rtrim($r2PublicUrl, '/') . '/' . trim($defaultFolder, '/');
            }
            $baseUrls[] = rtrim($r2PublicUrl, '/');
        }

        foreach ($baseUrls as $base) {
            $baseWithSlash = rtrim($base, '/') . '/';
            if (str_starts_with($urlOrPath, $baseWithSlash)) {
                return substr($urlOrPath, strlen($baseWithSlash));
            }
        }

        // Not a recognized URL — return null
        return null;
    }

    /**
     * Check if a file exists on the active disk.
     */
    public function exists(?string $path): bool
    {
        $path = $this->normalizePath($path);
        if (empty($path)) return false;

        return Storage::disk($this->getUploadDisk())->exists($path);
    }

    /**
     * Delete a file from the active disk.
     */
    public function delete(?string $path): bool
    {
        $path = $this->normalizePath($path);
        if (empty($path)) return false;

        return Storage::disk($this->getUploadDisk())->delete($path);
    }

    /**
     * Store an uploaded file to the active disk.
     *
     * When R2 is enabled but upload fails, throws an exception
     * to prevent saving a fake/empty path to the database.
     *
     * @param  \Illuminate\Http\UploadedFile  $file
     * @param  string  $directory
     * @return string  The stored path
     * @throws \RuntimeException  If upload fails on R2 or local disk
     */
    public function putUploadedFile($file, string $directory): string
    {
        // Refresh only on the write path. getUploadDisk() is also used by
        // Filament table columns and must stay inexpensive during rendering.
        // This reload protects uploads performed by long-lived queue workers.
        $this->r2Connection->refreshFilesystemConfiguration(reloadSettings: true);
        $disk = $this->getUploadDisk();

        try {
            $path = $file->store($directory, [
                'disk' => $disk,
                'visibility' => 'public',
            ]);

            if (!$path) {
                throw new \RuntimeException("Upload returned empty path on disk '{$disk}'.");
            }

            Log::info("[MediaDiskService] Uploaded to disk '{$disk}': {$path}");

            return $path;
        } catch (\Throwable $e) {
            $code = $disk === 'r2' ? $this->r2Connection->failureCode($e) : 'LOCAL_UPLOAD_FAILED';
            Log::error('media_upload_failed', ['disk' => $disk, 'error_code' => $code]);

            // Do NOT return false silently — this prevents saving fake paths to DB
            throw new \RuntimeException(
                "Upload failed on disk '{$disk}' ({$code}).",
                0,
                $e
            );
        }
    }

    /**
     * @deprecated R2 disk is now configured at boot time by AppServiceProvider.
     *             This method is kept for backward compatibility but is a no-op.
     */
    public function configureR2Disk(): void
    {
        // No-op: R2 disk credentials are configured globally in
        // AppServiceProvider::boot() from database settings.
        // Keeping this method to avoid breaking existing callers.
    }
}
