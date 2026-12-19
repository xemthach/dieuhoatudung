<?php

namespace App\Models;

use App\Services\Dealer\DealerCodeGenerator;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Dealer\DealerValidation;
use App\Services\SlugGeneratorService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class Dealer extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    private bool $generatedCode = false;

    private bool $generatedSlug = false;

    public function withGeneratedSlug(): self
    {
        $this->generatedSlug = true;

        return $this;
    }

    public function withGeneratedCode(): self
    {
        $this->generatedCode = true;

        return $this;
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'is_active' => 'boolean',
            'is_featured' => 'boolean', 'is_verified' => 'boolean', 'review_enabled' => 'boolean',
            'reviews_visible' => 'boolean', 'is_indexable' => 'boolean',
        ];
    }

    /** Retry only automatically generated identity after a real unique-key collision. */
    public function save(array $options = [])
    {
        $automaticCode = ! $this->exists && (blank($this->code) || $this->generatedCode);
        $automaticSlug = ! $this->exists && (blank($this->slug) || $this->generatedSlug);
        for ($attempt = 0; ; $attempt++) {
            try {
                return parent::save($options);
            } catch (UniqueConstraintViolationException $error) {
                if ($this->exists || $attempt >= 4) {
                    throw $error;
                }
                // A REPEATABLE READ snapshot may not see the winning insert.
                // Identify the violated identity index instead of querying that snapshot.
                $constraint = (string) ($error->errorInfo[2] ?? $error->getMessage());
                if ($automaticCode && preg_match('/\bdealers_code_unique\b|\bdealers\.code\b/', $constraint)) {
                    $this->code = null;

                    continue;
                }
                if ($automaticSlug && preg_match('/\bdealers_slug_unique\b|\bdealers\.slug\b/', $constraint)) {
                    if ($automaticCode) {
                        $this->code = null;
                    }
                    $this->generatedSlug = true;
                    $this->slug = app(SlugGeneratorService::class)->normalize($this->name, 'dai-ly', 180).'-'.strtolower(bin2hex(random_bytes(4)));

                    continue;
                }
                throw $error;
            }
        }
    }

    protected static function booted(): void
    {
        static::saving(function (Dealer $dealer) {
            $requestedSlug = $dealer->slug;
            if (blank($dealer->code)) {
                if (! app(DealerOnboardingSettings::class)->get('auto_generate_code')) {
                    throw ValidationException::withMessages(['code' => 'Mã đại lý là bắt buộc khi tắt tự sinh mã.']);
                }
                $dealer->code = app(DealerCodeGenerator::class)->generate();
            }
            if (blank($dealer->slug) && ! app(DealerOnboardingSettings::class)->get('auto_generate_slug')) {
                throw ValidationException::withMessages(['slug' => 'Slug là bắt buộc khi tắt tự sinh slug.']);
            }
            if (blank($dealer->slug) || $dealer->isDirty('slug')) {
                $slugs = app(SlugGeneratorService::class);
                if (filled($requestedSlug) && ! $dealer->generatedSlug) {
                    $normalized = $slugs->normalize($requestedSlug, 'dai-ly');
                    if (self::withTrashed()->where('slug', $normalized)->when($dealer->exists, fn ($query) => $query->whereKeyNot($dealer->id))->exists()) {
                        throw ValidationException::withMessages(['slug' => 'Slug đã được sử dụng. Chọn slug khác.']);
                    }
                    $dealer->slug = $normalized;
                } else {
                    $dealer->slug = $slugs->unique(self::class, $dealer->slug ?: $dealer->name, $dealer->id, fallback: 'dai-ly');
                }
            }
            $base = $dealer->slug;
            $suffix = 2;
            while (Redirect::withTrashed()->where('source_url', route('dealers.show', $dealer->slug, false))->exists()) {
                if (filled($requestedSlug) && ! $dealer->generatedSlug) {
                    throw ValidationException::withMessages(['slug' => 'URL lịch sử đã được giữ chỗ. Chọn slug khác.']);
                }
                $dealer->slug = app(SlugGeneratorService::class)->unique(self::class, $base.'-'.$suffix++, $dealer->id, fallback: 'dai-ly');
            }
            app(DealerValidation::class)->validate($dealer->getAttributes());
        });
    }

    public function scopePubliclyListed(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function province()
    {
        return $this->belongsTo(AdministrativeUnit::class, 'province_id');
    }

    public function ward()
    {
        return $this->belongsTo(AdministrativeUnit::class, 'ward_id');
    }

    public function legacyProvince()
    {
        return $this->belongsTo(AdministrativeUnit::class, 'legacy_province_id');
    }

    public function legacyDistrict()
    {
        return $this->belongsTo(AdministrativeUnit::class, 'legacy_district_id');
    }

    public function legacyWard()
    {
        return $this->belongsTo(AdministrativeUnit::class, 'legacy_ward_id');
    }

    public function brands()
    {
        return $this->belongsToMany(Brand::class, 'dealer_brand');
    }

    public function categories()
    {
        return $this->belongsToMany(ProductCategory::class, 'dealer_product_category');
    }

    public function services()
    {
        return $this->belongsToMany(DealerService::class, 'dealer_dealer_service');
    }

    public function reviews()
    {
        return $this->hasMany(DealerReview::class);
    }

    public function publicReviews()
    {
        return $this->reviews()->published();
    }

    public function getFullAddressAttribute(): string
    {
        return implode(', ', array_filter([$this->address_line, $this->ward?->full_name, $this->province?->full_name]));
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo ? media_url($this->logo) : null;
    }

    public function getMapLinksAttribute(): array
    {
        if ($this->latitude === null || $this->longitude === null) {
            return [];
        }
        $pair = $this->latitude.','.$this->longitude;

        return [
            'google' => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($pair),
            'directions' => 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($pair),
            'osm' => 'https://www.openstreetmap.org/?mlat='.$this->latitude.'&mlon='.$this->longitude.'#map=16/'.$this->latitude.'/'.$this->longitude,
        ];
    }
}
