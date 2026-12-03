<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogDossierReview extends Model
{
    protected $guarded = [];

    public function dossierModel(): BelongsTo
    {
        return $this->belongsTo(CatalogDossierModel::class, 'catalog_dossier_model_id');
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(CatalogDossierStatement::class, 'catalog_dossier_statement_id');
    }
}
