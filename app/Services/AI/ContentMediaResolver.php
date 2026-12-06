<?php

namespace App\Services\AI;

use App\Models\MediaFile;
use App\Models\Product;
use App\Services\Media\R2ConnectionService;
use App\Services\Settings\UploadSettingService;
use Illuminate\Support\Facades\Storage;

/** Only explicit ownership/identity evidence can produce an automatic article image. */
final class ContentMediaResolver
{
    public function candidates(array $products, array $mediaIds = []): array
    {
        $query = MediaFile::query()->whereNotNull('content_evidence_json');
        if ($mediaIds !== []) {
            $query->whereKey($mediaIds);
        }
        $query->where(function ($query) use ($products) {
            $query->whereIn('content_evidence_json->classification', ['illustration', 'generated_illustration', 'installation'])
                ->orWhere(fn ($query) => $query->where('source_type', Product::class)->whereIn('source_id', collect($products)->map->getKey()->all()));
        });
        $items = [];
        foreach ($query->latest('id')->limit(32)->get() as $media) {
            $evidence = $media->content_evidence_json;
            if (! in_array($evidence['permission'] ?? '', ['owned', 'licensed'], true)) {
                continue;
            }
            if (! in_array($media->mime_type, app(UploadSettingService::class)->allowedImageTypes(), true)) {
                continue;
            }
            if ($media->size > app(UploadSettingService::class)->imageMaxSizeKb() * 1024) {
                continue;
            }
            $product = null;
            if (($evidence['classification'] ?? '') === 'product_photo') {
                $product = collect($products)->firstWhere('id', (int) $media->source_id);
                if (! $product || $media->source_type !== Product::class
                    || ($evidence['identity_status'] ?? '') !== 'verified'
                    || ($evidence['model_code'] ?? null) !== $product->model_code
                    || (int) ($evidence['brand_id'] ?? 0) !== (int) $product->brand_id
                    || ($evidence['sku'] ?? null) !== $product->sku) {
                    continue;
                }
                if (! in_array($media->path, array_merge([$product->main_image], (array) $product->gallery_json), true)) {
                    continue;
                }
            } elseif (! in_array($evidence['classification'] ?? '', ['illustration', 'generated_illustration', 'installation'], true)) {
                continue;
            }
            if (! in_array($media->disk, ['public', 'r2'], true)) {
                continue;
            }
            if (! Storage::disk($media->disk)->exists($media->path)) {
                continue;
            }
            $sha = hash_init('sha256');
            $stream = Storage::disk($media->disk)->readStream($media->path);
            if (! is_resource($stream)) {
                continue;
            }
            hash_update_stream($sha, $stream);
            fclose($stream);
            if (! hash_equals($evidence['sha256'] ?? '', hash_final($sha))) {
                continue;
            }
            $url = $media->disk === 'public' ? Storage::disk('public')->url($media->path)
                : app(R2ConnectionService::class)->publicUrlForKey($media->path);
            if (! $url) {
                continue;
            }
            $items[] = [
                'media_id' => $media->id, 'product_id' => $product?->id, 'path' => $media->path,
                'url' => $url, 'classification' => $evidence['classification'],
                'unit_role' => $evidence['unit_role'] ?? 'general',
                'source' => $evidence['source'] ?? 'internal',
                'permission' => $evidence['permission'], 'sha256' => $evidence['sha256'],
                'alt' => $product ? 'Ảnh '.$product->model_code : ($evidence['alt'] ?? 'Hình minh họa HVAC'),
                'caption' => $product ? $product->model_code : ($evidence['classification'] === 'generated_illustration' ? 'Hình minh họa tạo bằng AI' : 'Hình minh họa'),
            ];
        }

        return $items;
    }

    public function select(array $section, array $candidates, array $usedIds = []): ?array
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate['media_id'], $usedIds, true)) {
                continue;
            }
            $productId = $section['product_id'] ?? null;
            if ($productId && $candidate['product_id'] !== (int) $productId) {
                continue;
            }
            if (! $productId && $candidate['product_id'] !== null) {
                continue;
            }
            if (($section['image_role'] ?? 'general') !== $candidate['unit_role']) {
                continue;
            }

            return $candidate;
        }

        return null;
    }
}
