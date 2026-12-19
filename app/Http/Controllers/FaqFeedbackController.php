<?php

namespace App\Http\Controllers;

use App\Models\Faq;
use App\Services\Faq\FaqAnalytics;
use App\Services\Faq\FaqSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FaqFeedbackController extends Controller
{
    public function store(Request $request, Faq $faq, FaqAnalytics $analytics)
    {
        abort_unless(app(FaqSettings::class)->forModule()['feedback_enabled'], 404);
        abort_unless(Faq::published()->whereKey($faq->id)->exists(), 404);
        $data = $request->validate([
            'helpful' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $sessionHash = hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
        DB::table('faq_feedback')->insertOrIgnore([
            'faq_id' => $faq->id, 'helpful' => (bool) $data['helpful'],
            'reason' => $analytics->anonymousText($data['reason'] ?? '') ?: null,
            'session_hash' => $sessionHash, 'day' => today()->toDateString(), 'created_at' => now(),
        ]);
        return $request->expectsJson()
            ? response()->json(['message' => 'Cảm ơn phản hồi của bạn.'])
            : back()->with('faq_feedback', 'Cảm ơn phản hồi của bạn.');
    }
}
