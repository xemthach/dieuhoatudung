<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiGenerationSession extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['result_json' => 'array'];
    }

    public function provider()
    {
        return $this->belongsTo(AiProvider::class, 'provider_id');
    }
}
