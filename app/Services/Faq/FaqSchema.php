<?php

namespace App\Services\Faq;

use Illuminate\Support\Facades\Schema;

class FaqSchema
{
    private ?bool $ready = null;

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasColumn('faqs', 'status')
            && Schema::hasTable('faq_topics')
            && Schema::hasTable('faq_topic')
            && Schema::hasTable('faq_revisions')
            && Schema::hasTable('faq_feedback')
            && Schema::hasTable('faq_search_queries');
    }
}
