<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class FaqTopic extends Model
{
    protected $guarded = [];

    public function faqs(): BelongsToMany
    {
        return $this->belongsToMany(Faq::class, 'faq_topic');
    }
}
