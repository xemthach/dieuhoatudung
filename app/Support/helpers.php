<?php

if (! function_exists('setting')) {
    /**
     * Get a site setting value from database via SettingService.
     * Safe to call anywhere — never throws, always returns $default on error.
     */
    function setting(string $key, mixed $default = null): mixed
    {
        try {
            // Guard: app container phải sẵn sàng
            if (! app()->bound(\App\Services\Settings\SettingService::class)) {
                return $default;
            }

            return app(\App\Services\Settings\SettingService::class)->get($key, $default);
        } catch (\Throwable $e) {
            // Không bao giờ làm chết app — trả default nếu có bất kỳ lỗi nào
            return $default;
        }
    }
}

if (! function_exists('media_url')) {
    /**
     * Get URL for a media file.
     *
     * Priority:
     * 1. Full external URL → return as-is
     * 2. R2 enabled + file exists on R2 → CDN URL
     * 3. Local file → local storage URL
     * 4. Fallback
     *
     * Checks both media_files sync table AND actual R2 disk existence
     * to support files uploaded directly via Filament (bypassing sync flow).
     */
    function media_url(mixed $path = null, ?string $fallback = null): ?string
    {
        // Handle arrays that may come from setting() when type=json
        if (is_array($path)) {
            $path = collect($path)->first();
        }

        if (empty($path) || $path === '{}' || $path === '[]') {
            return $fallback;
        }

        // Full URL → return as-is (external images, already-resolved CDN URLs, etc.)
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        // Normalize: strip leading /storage/ to get relative path
        $relativePath = $path;
        if (str_starts_with($relativePath, '/storage/')) {
            $relativePath = substr($relativePath, strlen('/storage/'));
        }
        $relativePath = ltrim($relativePath, '/');

        $r2Enabled = setting('r2_storage.r2_enabled', false);
        $publicUrl = setting('r2_storage.r2_public_url');
        $defaultFolder = trim((string) setting('r2_storage.r2_default_folder', ''), '/');
        $r2Connection = app(\App\Services\Media\R2ConnectionService::class);

        // R2 enabled: return CDN URL if file is confirmed on R2
        if ($r2Enabled && $r2Connection->isValidPublicUrl($publicUrl)) {
            $objectKey = \Illuminate\Support\Facades\Cache::remember(
                'media_r2_object_key_v3_'.md5($relativePath),
                600,
                function () use ($relativePath, $defaultFolder): ?string {
                    $trackedKey = \App\Models\MediaFile::query()
                        ->where('path', $relativePath)
                        ->where('is_synced_to_r2', true)
                        ->whereNotNull('r2_key')
                        ->value('r2_key');
                    try {
                        $disk = \Illuminate\Support\Facades\Storage::disk('r2');
                        if (is_string($trackedKey) && $trackedKey !== '' && $disk->exists($trackedKey)) {
                            return $trackedKey;
                        }
                        if ($disk->exists($relativePath)) return $relativePath;
                        $legacyKey = $defaultFolder === '' ? '' : $defaultFolder.'/'.$relativePath;
                        if ($legacyKey !== '' && $disk->exists($legacyKey)) return $legacyKey;
                    } catch (\Throwable) {
                        return null;
                    }

                    return null;
                }
            );
            if (is_string($objectKey) && $objectKey !== '') {
                return $r2Connection->publicUrlForKey($objectKey);
            }
        }

        // Fallback: only return a local URL when the file is actually present.
        // Missing catalog media must not become a broken <img> URL.
        try {
            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($relativePath)) {
                return \Illuminate\Support\Facades\Storage::disk('public')->url($relativePath);
            }
        } catch (\Throwable) {
            // Fall through to the caller-provided fallback.
        }

        return $fallback;
    }
}

if (! function_exists('media_disk')) {
    /**
     * Get the active media disk name.
     * Shorthand for MediaDiskService::getUploadDisk().
     */
    function media_disk(): string
    {
        try {
            return app(\App\Services\Media\MediaDiskService::class)->getUploadDisk();
        } catch (\Throwable $e) {
            return 'public';
        }
    }
}
