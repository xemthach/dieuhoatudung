<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogDossierSource extends Model
{
    protected $guarded = [];

    public function models(): HasMany
    {
        return $this->hasMany(CatalogDossierModel::class);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(CatalogDossierPage::class);
    }
}
