<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\CaseStudy;
use App\Models\Dealer;
use App\Models\HeroSlide;
use App\Models\HomeBenefitItem;
use App\Models\MediaFile;
use App\Models\Post;
use App\Models\ProductCategory;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductReview;
use App\Models\QuoteCommitmentItem;
use App\Models\SiteCampaign;
use App\Models\SiteSetting;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MediaAudit extends Command
{
    protected $signature = 'media:audit
                            {--model= : Audit a specific model (e.g., Product, Brand)}
                            {--fix : Show repair suggestions}';

    protected $description = 'Audit known media references against local files and MediaFile metadata without contacting R2.';

    private int $totalFields = 0;
    private int $okCount = 0;
    private int $missingLocal = 0;
    private int $untrackedCdnUrls = 0;
    private int $fullUrls = 0;
    private int $emptyPaths = 0;
    private int $syncedToR2 = 0;

    /**
     * Map of model class => [field => directory_hint].
     */
    private function getModelsToAudit(): array
    {
        return [
            SiteSetting::class => [
                '_filter' => fn ($query) => $query->where('group', 'branding')->whereIn('key', [
                    'logo_image', 'logo_dark_image', 'logo_mobile_image', 'favicon', 'apple_touch_icon',
                ])->orWhere(fn ($query) => $query->where('group', 'product_detail')->where('key', 'default_product_image')),
                '_field' => 'value',
                '_label_field' => 'key',
            ],
            Product::class => [
                'main_image' => 'products',
                'og_image' => 'products/seo',
                'gallery_json' => 'products',
                'documents_json' => 'products/documents',
            ],
            ProductCategory::class => [
                'image' => 'categories',
            ],
            Brand::class => [
                'logo' => 'brands',
            ],
            Post::class => [
                'cover_image' => 'posts',
                'og_image' => 'posts/seo',
            ],
            CaseStudy::class => [
                'cover_image' => 'case-studies',
                'og_image' => 'case-studies/seo',
                'gallery_json' => 'case-studies',
            ],
            Dealer::class => [
                'logo' => 'dealers',
                'cover_image' => 'dealers',
            ],
            HeroSlide::class => [
                'background_image' => 'banners',
                'background_video' => 'banners',
            ],
            HomeBenefitItem::class => [
                'icon_image' => 'benefits',
            ],
            QuoteCommitmentItem::class => [
                'icon_image' => 'quote-commitments',
            ],
            SiteCampaign::class => [
                'content_json' => 'campaigns',
            ],
            ProductDocument::class => [
                'file_path' => 'products/documents',
            ],
            Testimonial::class => [
                'avatar' => 'testimonials',
                'image' => 'testimonials',
            ],
            ProductReview::class => [
                'images_json' => 'reviews',
            ],
            User::class => [
                'avatar_url' => 'avatars',
            ],
        ];
    }

    public function handle(): int
    {
        $this->info('');
        $this->info('');
        $this->info('        MEDIA REFERENCE AUDIT        ');
        $this->info('');
        $this->info('');

        $r2Enabled = setting('r2_storage.r2_enabled', false);
        $publicUrl = setting('r2_storage.r2_public_url');
        $this->info("R2 Status: " . ($r2Enabled ? ' Enabled' : ' Disabled'));
        $this->info("R2 Public URL: " . ($publicUrl ?: '(not set)'));
        $this->warn('This command checks local files and MediaFile metadata only; it does not contact R2 or verify CDN delivery.');
        $this->info("MediaFile records: " . MediaFile::count());
        $this->info("MediaFile rows marked synced: " . MediaFile::where('is_synced_to_r2', true)->count());
        $this->info('');

        $models = $this->getModelsToAudit();
        $filterModel = $this->option('model');

        foreach ($models as $modelClass => $config) {
            $shortName = class_basename($modelClass);

            if ($filterModel && strtolower($shortName) !== strtolower($filterModel)) {
                continue;
            }

            // Special handling for SiteSetting (audit specific keys)
            if ($modelClass === SiteSetting::class) {
                $this->auditSiteSettings($config);
                continue;
            }

            $this->info(" {$shortName} ");
            $records = $modelClass::all();

            if ($records->isEmpty()) {
                $this->line("   (no records)");
                $this->info('');
                continue;
            }

            $rows = [];
            foreach ($records as $record) {
                foreach ($config as $field => $directory) {
                    $value = $record->getRawOriginal($field);
                    if ($modelClass === SiteCampaign::class && $field === 'content_json') {
                        $content = is_array($value) ? $value : json_decode((string) $value, true);
                        $image = data_get($content, 'image');
                        $image = is_array($image) ? collect($image)->first() : $image;
                        if (is_string($image) && filled($image)) {
                            $this->auditField($rows, $shortName, $record->id, 'content_json.image', $image);
                        } else {
                            $this->emptyPaths++;
                        }
                        continue;
                    }
                    $this->auditField($rows, $shortName, $record->id, $field, $value);
                }
            }

            if (!empty($rows)) {
                $this->table(
                    ['ID', 'Field', 'DB Value', 'Local?', 'R2 metadata?', 'Status'],
                    $rows
                );
            }
            $this->info('');
        }

        $this->printSummary();

        return 0;
    }

    private function auditSiteSettings(array $config): void
    {
        $this->info(" SiteSetting (Branding) ");

        $filter = $config['_filter'];
        $field = $config['_field'];
        $labelField = $config['_label_field'];

        $records = SiteSetting::query()->tap($filter)->get();
        $rows = [];

        foreach ($records as $record) {
            $value = $record->$field;
            $label = $record->$labelField;
            $this->auditField($rows, 'Branding', $label, $label, $value);
        }

        if (!empty($rows)) {
            $this->table(
                ['ID', 'Field', 'DB Value', 'Local?', 'R2 metadata?', 'Status'],
                $rows
            );
        }
        $this->info('');
    }

    private function auditField(array &$rows, string $model, mixed $id, string $field, mixed $value): void
    {
        $this->totalFields++;

        // Handle JSON arrays (gallery, images_json)
        if (is_array($value) || $this->isJson($value)) {
            $paths = is_array($value) ? $value : json_decode($value, true);
            if (!is_array($paths)) {
                $this->emptyPaths++;
                return;
            }
            foreach ($paths as $i => $path) {
                if (is_string($path) && filled($path)) {
                    $this->auditSinglePath($rows, $model, $id, "{$field}[{$i}]", $path);
                }
            }
            return;
        }

        if (empty($value) || in_array($value, ['{}', '[]'], true)) {
            $this->emptyPaths++;
            return;
        }

        $this->auditSinglePath($rows, $model, $id, $field, $value);
    }

    private function auditSinglePath(array &$rows, string $model, mixed $id, string $field, string $path): void
    {
        $isFullUrl = filter_var($path, FILTER_VALIDATE_URL);

        if ($isFullUrl) {
            $this->fullUrls++;

            // Check whether the CDN URL has matching sync metadata. Remote
            // object existence is intentionally not requested by this command.
            $publicUrl = setting('r2_storage.r2_public_url');
            if ($publicUrl && str_starts_with($path, $publicUrl)) {
                $relativePath = substr($path, strlen(rtrim($publicUrl, '/') . '/'));
                $defaultFolder = setting('r2_storage.r2_default_folder');
                if ($defaultFolder && str_starts_with($relativePath, trim($defaultFolder, '/') . '/')) {
                    $relativePath = substr($relativePath, strlen(trim($defaultFolder, '/') . '/'));
                }

                $synced = MediaFile::where('path', $relativePath)->where('is_synced_to_r2', true)->exists();
                if (!$synced) {
                    $this->untrackedCdnUrls++;
                    $rows[] = [$id, $field, $this->truncate($path), '-', '', ' CDN URL untracked; remote unverified'];
                    return;
                }
                $this->syncedToR2++;
                $rows[] = [$id, $field, $this->truncate($path), '-', 'marked synced', 'CDN URL; remote unverified'];
                return;
            }

            $rows[] = [$id, $field, $this->truncate($path), '-', '-', ' External URL'];
            return;
        }

        // Relative path
        $relativePath = ltrim($path, '/');
        if (str_starts_with($relativePath, 'storage/')) {
            $relativePath = substr($relativePath, strlen('storage/'));
        }

        $localExists = Storage::disk('public')->exists($relativePath);
        $synced = MediaFile::where('path', $relativePath)->where('is_synced_to_r2', true)->exists();

        if ($synced) $this->syncedToR2++;

        if ($localExists) $this->okCount++;
        else $this->missingLocal++;

        $syncLabel = $synced ? 'marked synced' : 'not marked synced';
        $status = match (true) {
            $localExists && $synced => 'Local exists; R2 metadata marked synced',
            $localExists => 'Local exists; R2 metadata not marked synced',
            $synced => 'Local missing; R2 metadata marked synced, remote unverified',
            default => 'Local missing; R2 remote unverified',
        };
        $rows[] = [
            $id,
            $field,
            $this->truncate($relativePath),
            $localExists ? '' : '',
            $syncLabel,
            $status,
        ];
    }

    private function printSummary(): void
    {
        $this->info('');
        $this->info('              AUDIT SUMMARY                   ');
        $this->info('');
        $this->info('');
        $this->info("  Total fields scanned:   {$this->totalFields}");
        $this->info("  Empty/null paths:       {$this->emptyPaths}");
        $this->info("   OK (local exists):   {$this->okCount}");
        $this->info("   References marked synced in metadata: {$this->syncedToR2}");
        $this->info("   External URLs:       {$this->fullUrls}");
        $this->info("   Missing local:       {$this->missingLocal}");
        $this->info("   Untracked CDN URLs:  {$this->untrackedCdnUrls}");
        $this->info("   R2 objects checked:  0");
        $this->info('');

        if ($this->untrackedCdnUrls > 0) {
            $this->warn(" Found {$this->untrackedCdnUrls} CDN URL(s) without a matching synced MediaFile row; remote existence is unverified.");
            if ($this->option('fix')) {
                $this->warn("   Run: php artisan media:repair-paths");
            }
        }

        if ($this->missingLocal > 0) {
            $this->warn(" Found {$this->missingLocal} path(s) with missing local files.");
        }

        if ($this->untrackedCdnUrls === 0 && $this->missingLocal === 0) {
            $this->info(' No local or metadata issues were found; this does not verify R2 objects or CDN delivery.');
        }
    }

    private function truncate(string $value, int $max = 60): string
    {
        return strlen($value) > $max ? '' . substr($value, -($max - 1)) : $value;
    }

    private function isJson(mixed $value): bool
    {
        if (!is_string($value)) return false;
        return str_starts_with($value, '[') || str_starts_with($value, '{');
    }
}
