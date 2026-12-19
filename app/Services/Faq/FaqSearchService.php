<?php

namespace App\Services\Faq;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface FaqSearchService
{
    public function search(array $criteria, array $settings): LengthAwarePaginator;
}
