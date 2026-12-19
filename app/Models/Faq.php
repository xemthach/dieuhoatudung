<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

class Faq extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    private bool $publicationAuthorized = false;

    public function authorizePublication(User $reviewer): void
    {
        \Illuminate\Support\Facades\Gate::forUser($reviewer)->authorize('faq.publish');
        $this->publicationAuthorized = true;
    }

    protected function casts(): array
    {
        return [
            'is_active'   => 'boolean',
            'sort_order'  => 'integer',
            'is_global' => 'boolean',
            'is_featured' => 'boolean',
            'version' => 'integer',
            'provenance' => 'array',
            'evidence' => 'array',
            'reviewed_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Faq $faq): void {
            $fingerprint = hash('sha256', static::normalizeSearchText((string) $faq->question)."\0".static::normalizeSearchText(strip_tags((string) $faq->answer)));
            if ($faq->exists && $faq->isDirty(['question', 'answer', 'evidence'])) {
                $faq->status = 'needs_review';
                $faq->reviewed_by = null;
                $faq->reviewed_at = null;
                $faq->published_at = null;
                $faq->version = ((int) $faq->getOriginal('version') ?: 1) + 1;
            }
            $faq->content_fingerprint = $fingerprint;
            if (! $faq->exists) {
                $faq->status = 'draft';
                $faq->reviewed_by = null;
                $faq->reviewed_at = null;
                $faq->published_at = null;
            }
            if ($faq->status === 'published' && $faq->isDirty('status') && ! $faq->publicationAuthorized) {
                throw new \LogicException('Use FaqPublicationService to publish FAQ content.');
            }
            $faq->publicationAuthorized = false;
            if ($faq->status === 'published' && (! $faq->reviewed_by || ! $faq->reviewed_at)) {
                throw new \LogicException('FAQ publication requires a recorded human review.');
            }
            $faq->normalized_search_text = static::normalizeSearchText(
                trim(implode(' ', array_filter([
                    $faq->group,
                    $faq->question,
                    strip_tags((string) $faq->answer),
                ])))
            );
        });
    }

    public static function normalizeSearchText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', Str::ascii(Str::lower($text))) ?? '');
    }

    public function scopePublished(\Illuminate\Database\Eloquent\Builder $query): void
    {
        if (! app(\App\Services\Faq\FaqSchema::class)->ready()) {
            $query->whereRaw('1 = 0');
            return;
        }
        $query->where('is_active', true)->where('status', 'published')
            ->whereNotNull('reviewed_by')->whereNotNull('reviewed_at');
    }

    public function topics(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(FaqTopic::class, 'faq_topic');
    }

    public function brands(): MorphToMany
    {
        return $this->morphedByMany(Brand::class, 'faqable')->withPivot('sort_order')->withTimestamps();
    }

    //  Inverse polymorphic relations 

    public function products(): MorphToMany
    {
        return $this->morphedByMany(Product::class, 'faqable')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(Post::class, 'faqable')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function productCategories(): MorphToMany
    {
        return $this->morphedByMany(ProductCategory::class, 'faqable')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function postCategories(): MorphToMany
    {
        return $this->morphedByMany(PostCategory::class, 'faqable')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function caseStudies(): MorphToMany
    {
        return $this->morphedByMany(CaseStudy::class, 'faqable')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }
}
