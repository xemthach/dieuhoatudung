<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogDossierPage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['pdf_page' => 'integer', 'native_chars' => 'integer',
            'ocr_attempted' => 'boolean', 'candidate_strings' => 'integer',
            'image_count' => 'integer', 'regions_json' => 'array'];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CatalogDossierSource::class, 'catalog_dossier_source_id');
    }
}
