<?php

namespace App\Services\Faq;

use App\Models\Faq;
use Illuminate\Support\Facades\DB;

class FaqAnalytics
{
    public function anonymousText(string $text): string
    {
        // Refuse likely personal/contact details rather than retaining a partially redacted query.
        if (preg_match('/@|https?:\/\/|www\.|(?:\+?\d[\s().-]*){7,}|\b(?:dia chi|địa chỉ|cccd|cmnd|email|sdt|số điện thoại)\b/iu', $text)) {
            return '';
        }
        return mb_substr(trim(strip_tags($text)), 0, 200);
    }

    public function search(string $query, int $total): void
    {
        $query = Faq::normalizeSearchText($this->anonymousText($query));
        if ($query === '') {
            return;
        }
        $hash = hash('sha256', $query);
        DB::table('faq_search_queries')->insertOrIgnore([
            'query_hash' => $hash, 'normalized_query' => $query, 'day' => today()->toDateString(),
            'searches' => 0, 'zero_results' => 0,
        ]);
        DB::table('faq_search_queries')->where('query_hash', $hash)->where('day', today()->toDateString())
            ->update(['searches' => DB::raw('searches + 1'), 'zero_results' => DB::raw('zero_results + '.($total === 0 ? 1 : 0))]);
    }
}
