<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogDossierModel extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['aliases_json' => 'array'];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CatalogDossierSource::class, 'catalog_dossier_source_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function statements(): HasMany
    {
        return $this->hasMany(CatalogDossierStatement::class);
    }

    public function approvedStatements(): HasMany
    {
        return $this->statements()->where('review_state', 'approved');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CatalogDossierReview::class, 'catalog_dossier_model_id');
    }
}
