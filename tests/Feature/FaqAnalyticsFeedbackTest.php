<?php

namespace Tests\Feature;

use App\Models\Faq;
use App\Models\User;
use App\Services\Faq\FaqAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FaqAnalyticsFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private function published(string $question, string $answer = 'Nội dung đã xác minh'): Faq
    {
        $faq = Faq::factory()->create(compact('question', 'answer'));
        $user = User::factory()->create();
        DB::table('faqs')->where('id', $faq->id)->update([
            'status' => 'published',
            'is_active' => true,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
            'published_at' => now(),
        ]);

        return $faq->refresh();
    }

    public function test_search_logs_anonymous_query_and_skips_contact_details(): void
    {
        $this->published('Máy lạnh inverter là gì?');

        $this->get('/faq?q=inverter')->assertOk();
        $this->assertDatabaseHas('faq_search_queries', [
            'normalized_query' => 'inverter',
            'searches' => 1,
            'zero_results' => 0,
        ]);

        $this->get('/faq?q=khong-co-ket-qua-xyz')->assertOk();
        $this->assertDatabaseHas('faq_search_queries', [
            'normalized_query' => 'khong-co-ket-qua-xyz',
            'zero_results' => 1,
        ]);

        $before = DB::table('faq_search_queries')->count();
        $this->get('/faq?q=lien%20he%20email@example.com')->assertOk();
        $this->assertSame($before, DB::table('faq_search_queries')->count());
        $this->assertSame('', app(FaqAnalytics::class)->anonymousText('gọi 0901234567 ngay'));
    }

    public function test_feedback_accepts_published_faq_and_rejects_draft(): void
    {
        $live = $this->published('Câu hỏi công khai?');
        $draft = Faq::factory()->create([
            'question' => 'Bản nháp FAQ không được công khai',
            'answer' => 'Nháp',
        ]);
        $this->assertSame('draft', $draft->status);

        $this->from('/faq')->post('/faq/'.$live->id.'/feedback', ['helpful' => '1'])
            ->assertRedirect('/faq');
        $this->assertDatabaseHas('faq_feedback', ['faq_id' => $live->id, 'helpful' => 1]);

        DB::table('faq_feedback')->insertOrIgnore([
            'faq_id' => $live->id,
            'helpful' => false,
            'reason' => null,
            'session_hash' => DB::table('faq_feedback')->where('faq_id', $live->id)->value('session_hash'),
            'day' => today()->toDateString(),
            'created_at' => now(),
        ]);
        $this->assertSame(1, DB::table('faq_feedback')->where('faq_id', $live->id)->count());

        $this->post('/faq/'.$draft->id.'/feedback', ['helpful' => '1'])->assertNotFound();
        $this->get('/faq')->assertDontSee('Bản nháp FAQ không được công khai', false);
    }
}
