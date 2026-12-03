<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogDossierRelease extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected function casts(): array { return ['counts' => 'array', 'applied_at' => 'datetime']; }
}
