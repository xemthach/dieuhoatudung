<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogDossierBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['preview_json' => 'array', 'errors_json' => 'array', 'finished_at' => 'datetime'];
    }
}
