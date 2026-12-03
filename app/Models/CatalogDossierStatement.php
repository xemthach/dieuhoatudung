<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogDossierStatement extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'region_json' => 'array',
            'quantity' => 'integer',
            'pdf_page' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function model(): BelongsTo
    {
        return $this->belongsTo(CatalogDossierModel::class, 'catalog_dossier_model_id');
    }
}
