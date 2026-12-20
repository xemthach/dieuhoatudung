<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class MiscController extends Controller
{
    /**
     * /kien-thuc/{slug}
     * Chưa có view riêng. 301 về trang landing chính cho đến khi có content.
     */
    public function knowledge($slug)
    {
        return redirect()->route('landing', [], 301);
    }

    /**
     * /so-sanh/{slug}
     * 301 về trang so sánh sản phẩm.
     */
    public function comparison($slug)
    {
        return redirect()->route('compare.index', [], 301);
    }

    /**
     * /huong-dan-chon-mua/{slug}
     * 301 về landing page cho đến khi có view riêng.
     */
    public function buyingGuide($slug)
    {
        return redirect()->route('landing', [], 301);
    }

    /**
     * /lap-dat-bao-tri/{slug}
     * 301 về trang dự án/case studies.
     */
    public function maintenance($slug)
    {
        return redirect()->route('case-studies.index', [], 301);
    }

    public function faq(Request $request, \App\Services\Faq\FaqSearchService $search)
    {
        $criteria = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'topic' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:relevance,featured,newest,editorial'],
            'context' => ['nullable', 'in:product,blog,category,brand'],
            'context_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $faqSettings = app(\App\Services\Faq\FaqSettings::class)->forModule('global');
        if (! $faqSettings['search_enabled']) {
            unset($criteria['q']);
        }
        $faqs = $search->search($criteria, $faqSettings);
        abort_if($faqs->currentPage() > $faqs->lastPage(), 404);
        $schemaReady = app(\App\Services\Faq\FaqSchema::class)->ready();
        if ($schemaReady && $faqSettings['zero_result_logging'] && ! empty($criteria['q']) && ($criteria['page'] ?? 1) == 1) {
            app(\App\Services\Faq\FaqAnalytics::class)->search($criteria['q'], $faqs->total());
        }
        $topics = $schemaReady ? \App\Models\FaqTopic::query()->orderBy('name')->limit(100)->get() : collect();
        $page = $faqs->currentPage();
        $canonical = route('faq.dieu-hoa', $page > 1 ? ['page' => $page] : []);
        $robots = collect($criteria)->except('page')->filter()->isNotEmpty() ? 'noindex,follow' : 'index,follow';
        return view('pages.faq', compact('faqs', 'criteria', 'faqSettings', 'topics', 'canonical', 'robots'));
    }
}
