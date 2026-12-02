<?php

namespace App\Services\Media;

use App\Models\MediaFile;
use App\Models\R2SyncJob;
use App\Models\R2SyncItem;
use App\Support\EncodingGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Model;

class MediaUrlReplaceService
{
    private array $modelsToScan = [
        \App\Models\Product::class => ['main_image', 'gallery_json', 'documents_json', 'short_description', 'long_description', 'og_image'],
        \App\Models\Brand::class => ['logo', 'content'],
        \App\Models\Post::class => ['cover_image', 'content', 'og_image'],
        \App\Models\CaseStudy::class => ['cover_image', 'gallery_json', 'problem', 'solution', 'result', 'og_image'],
        \App\Models\ProductDocument::class => ['file_path'],
        \App\Models\Testimonial::class => ['avatar', 'image'],
        \App\Models\SiteSetting::class => ['value'],
        \App\Models\LandingSection::class => ['content', 'settings_json'],
        \App\Models\PolicyPage::class => ['content'],
    ];

    /** Cache of confirmed-synced local paths to their exact remote object keys. */
    private array $syncedPathsCache = [];

    public function __construct(
        private R2ConnectionService $r2Connection,
        private R2SyncService $r2Sync,
    ) {}

    /**
     * Replace old base URLs with new CDN base URL in all media fields.
     *
     * SAFETY: Only replaces URLs for files that are confirmed synced to R2
     * (tracked in media_files table with is_synced_to_r2 = true).
     * Unsynced file references are skipped and logged.
     */
    public function replaceUrls(R2SyncJob $job): void
    {
        $oldUrls = $job->old_base_urls;
        $newBaseUrl = $job->new_base_url;

        if (empty($oldUrls) || empty($newBaseUrl)) {
            $job->update(['status' => 'failed', 'error_message' => 'Thiếu old_urls hoặc new_base_url.']);
            return;
        }
        if (! $this->r2Connection->isValidPublicUrl($newBaseUrl)) {
            $job->update(['status' => 'failed', 'error_message' => 'R2_PUBLIC_URL_UNAVAILABLE', 'finished_at' => now()]);
            return;
        }

        $job->update(['status' => 'replacing']);

        // Pre-load all synced paths into cache for performance
        $this->warmSyncedPathsCache();

        $replacedRecords = 0;
        $replacedOccurrences = 0;
        $skippedOccurrences = 0;

        foreach ($this->modelsToScan as $modelClass => $fields) {
            if (!class_exists($modelClass)) continue;

            $records = $modelClass::all();

            foreach ($records as $record) {
                $recordChanged = false;
                $recordOccurrences = 0;
                $recordSkipped = 0;

                foreach ($fields as $field) {
                    $originalValue = $record->getRawOriginal($field);
                    if (empty($originalValue)) continue;

                    $newValue = $originalValue;
                    
                    // Arrays/JSON
                    if (is_array($originalValue)) {
                        $newValueJson = EncodingGuard::jsonEncode($originalValue);
                        $result = $this->replaceInString($newValueJson, $oldUrls, $newBaseUrl);
                        $recordSkipped += $result['skipped'];
                        if ($result['replaced'] > 0) {
                            $recordOccurrences += $result['replaced'];
                            $newValue = json_decode($result['value'], true);
                        }
                    } 
                    // Strings (text, html, urls)
                    elseif (is_string($originalValue)) {
                        $result = $this->replaceInString($originalValue, $oldUrls, $newBaseUrl);
                        $recordSkipped += $result['skipped'];
                        if ($result['replaced'] > 0) {
                            $recordOccurrences += $result['replaced'];
                            $newValue = $result['value'];
                        }
                    }

                    if ($recordOccurrences > 0 && !$job->dry_run) {
                        $record->{$field} = $newValue;
                        $recordChanged = true;
                    }
                }

                $skippedOccurrences += $recordSkipped;
                if ($recordOccurrences > 0) {
                    $replacedOccurrences += $recordOccurrences;
                    $replacedRecords++;
                    if (!$job->dry_run && $recordChanged) {
                        $record->saveQuietly();
                    }
                }
            }
        }

        $status = $skippedOccurrences > 0 ? 'completed_with_errors' : 'completed';
        $errorMessage = $skippedOccurrences > 0
            ? "Đã bỏ qua {$skippedOccurrences} URL vì file chưa được đồng bộ lên R2."
            : null;

        $job->update([
            'replaced_records' => $replacedRecords,
            'replaced_occurrences' => $replacedOccurrences,
            'skipped_files' => $skippedOccurrences,
            'status' => $status,
            'error_message' => $errorMessage,
            'finished_at' => now(),
        ]);

        if ($skippedOccurrences > 0) {
            Log::warning("[MediaUrlReplace] Job #{$job->id}: Skipped {$skippedOccurrences} URL(s) — files not confirmed synced to R2.");
        }
    }

    /**
     * Replace old URLs in a string, but only for paths confirmed synced to R2.
     *
     * @return array{value: string, replaced: int, skipped: int}
     */
    private function replaceInString(string $value, array $oldUrls, string $newBaseUrl): array
    {
        $replaced = 0;
        $skipped = 0;
        $newValue = $value;

        foreach ($oldUrls as $oldUrl) {
            $oldUrlTrimmed = rtrim($oldUrl, '/');
            if ($oldUrlTrimmed === '') continue;

            $relativeAuthority = str_starts_with($oldUrlTrimmed, '/')
                ? '(?:(?:https?:)?//[^/"<>[:space:]]+)?'
                : '';
            $pattern = '~'.$relativeAuthority.preg_quote($oldUrlTrimmed, '~').'/([^?"\'<>]+?\\.[A-Za-z0-9]{1,12})~u';
            $newValue = preg_replace_callback($pattern, function (array $match) use ($newBaseUrl, &$replaced, &$skipped): string {
                $relativePath = $this->decodeUrlPath($match[1]);
                $key = $this->r2KeyForPath($relativePath);
                $url = $key === null ? null : $this->r2Connection->publicUrlForKeyAtBase($newBaseUrl, $key);
                if ($url === null) {
                    $skipped++;
                    return $match[0];
                }
                $replaced++;
                return $url;
            }, $newValue) ?? $newValue;

            $oldUrlEscaped = str_replace('/', '\\/', $oldUrlTrimmed);
            $escapedAuthority = str_starts_with($oldUrlTrimmed, '/')
                ? '(?:(?:https?:)?\\\\/\\\\/[^\\\\/"<>[:space:]]+)?'
                : '';
            $patternEscaped = '~'.$escapedAuthority.preg_quote($oldUrlEscaped, '~').'\\\\/([^?"\'<>]+?\\.[A-Za-z0-9]{1,12})~u';
            $newValue = preg_replace_callback($patternEscaped, function (array $match) use ($newBaseUrl, &$replaced, &$skipped): string {
                $relativePath = $this->decodeUrlPath(str_replace('\\/', '/', $match[1]));
                $key = $this->r2KeyForPath($relativePath);
                $url = $key === null ? null : $this->r2Connection->publicUrlForKeyAtBase($newBaseUrl, $key);
                if ($url === null) {
                    $skipped++;
                    return $match[0];
                }
                $replaced++;
                return str_replace('/', '\\/', $url);
            }, $newValue) ?? $newValue;
        }

        return ['value' => $newValue, 'replaced' => $replaced, 'skipped' => $skipped];
    }

    private function decodeUrlPath(string $path): string
    {
        return implode('/', array_map('rawurldecode', explode('/', ltrim($path, '/'))));
    }

    private function r2KeyForPath(string $relativePath): ?string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (array_key_exists($relativePath, $this->syncedPathsCache)) {
            return $this->syncedPathsCache[$relativePath] ?: null;
        }

        $media = MediaFile::query()->where('path', $relativePath)
            ->where('is_synced_to_r2', true)->first(['r2_key']);
        if (! $media) return null;

        try {
            $key = filled($media->r2_key) ? (string) $media->r2_key : $this->r2Sync->buildR2Key($relativePath);
        } catch (\Throwable) {
            $key = '';
        }
        $this->syncedPathsCache[$relativePath] = $key;
        return $key !== '' ? $key : null;
    }

    /**
     * Pre-load all synced paths from media_files table.
     */
    private function warmSyncedPathsCache(): void
    {
        $this->syncedPathsCache = [];
        foreach (MediaFile::query()->where('is_synced_to_r2', true)->get(['path', 'r2_key']) as $media) {
            try {
                $key = filled($media->r2_key) ? (string) $media->r2_key : $this->r2Sync->buildR2Key((string) $media->path);
                $this->syncedPathsCache[(string) $media->path] = $key;
            } catch (\Throwable) {
                $this->syncedPathsCache[(string) $media->path] = '';
            }
        }
    }
}
