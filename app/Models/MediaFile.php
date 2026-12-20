<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MediaFile extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'content_evidence_json' => 'array',
            'is_synced_to_r2' => 'boolean',
            'size' => 'integer',
        ];
    }
}
