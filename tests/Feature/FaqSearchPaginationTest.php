<?php

namespace Tests\Feature;

use App\Models\Faq;
use App\Models\User;
use App\Services\Faq\DatabaseFaqSearch;
use App\Services\Faq\FaqHighlighter;
use App\Services\Faq\FaqPublicationService;
use App\Services\Faq\FaqSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FaqSearchPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function published(string $question, string $answer = 'Nội dung đã xác minh'): Faq
    {
        $faq = Faq::factory()->create(compact('question', 'answer'));
        $user = User::factory()->create();
        DB::table('faqs')->where('id', $faq->id)->update([
            'status' => 'published', 'is_active' => true,
            'reviewed_by' => $user->id, 'reviewed_at' => now(), 'published_at' => now(),
        ]);
        return $faq->refresh();
    }

    public function test_server_pagination_and_search_cover_rows_beyond_first_page(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->published('Máy lạnh số '.$i, $i === 25 ? 'Nội dung riêng biệt cuối corpus' : 'Câu trả lời');
        }
        $search = app(DatabaseFaqSearch::class);
        $settings = app(FaqSettings::class)->forModule();
        $first = $search->search([], $settings);
        $second = $search->search(['page' => 2, 'q' => 'may lanh'], $settings);
        $this->assertCount(12, $first);
        $this->assertCount(12, $second);
        $this->assertSame(25, $second->total());
        $this->assertStringContainsString('q=may', $second->url(3));
        $this->assertCount(1, $search->search(['q' => 'riêng biệt'], $settings));
        $this->assertCount(1, $search->search(['q' => 'rieng biet'], $settings));
        $this->assertCount(1, $search->search(['page' => 3], $settings));
        $this->get('/faq?page=4')->assertNotFound();
        $this->get('/faq?q=may%20lanh&page=2')->assertOk()
            ->assertSee('noindex,follow', false)
            ->assertSee('page=2', false);
    }

    public function test_missing_governance_schema_fails_closed_without_querying_new_columns(): void
    {
        $schema = \Mockery::mock(\App\Services\Faq\FaqSchema::class);
        $schema->shouldReceive('ready')->andReturnFalse();
        $this->app->instance(\App\Services\Faq\FaqSchema::class, $schema);
        $settings = app(FaqSettings::class)->forModule();
        DB::enableQueryLog();
        $result = app(DatabaseFaqSearch::class)->search(['q' => 'may', 'topic' => 'test'], $settings);
        $this->assertSame(0, $result->total());
        $this->assertTrue(app(\App\Services\Faq\FaqContextResolver::class)->global()->isEmpty());
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->get('/faq?q=may')->assertOk();
    }

    public function test_backfill_is_dry_run_by_default_and_apply_is_idempotent(): void
    {
        $faq = Faq::factory()->create(['question' => 'Máy lạnh?', 'answer' => 'Nội dung gốc']);
        DB::table('faqs')->where('id', $faq->id)->update(['content_fingerprint' => null, 'normalized_search_text' => null]);
        $before = (array) DB::table('faqs')->where('id', $faq->id)->first();
        $this->artisan('faq:backfill')->assertSuccessful();
        $this->assertSame($before, (array) DB::table('faqs')->where('id', $faq->id)->first());
        $this->artisan('faq:backfill', ['--apply' => true])->assertSuccessful();
        $after = (array) DB::table('faqs')->where('id', $faq->id)->first();
        $this->assertNotEmpty($after['content_fingerprint']);
        $this->assertSame('draft', $after['status']);
        $this->assertSame($before['answer'], $after['answer']);
        $this->artisan('faq:backfill', ['--apply' => true])->assertSuccessful();
        $this->assertSame($after, (array) DB::table('faqs')->where('id', $faq->id)->first());
    }

    public function test_new_and_edited_faq_never_bypass_review(): void
    {
        $faq = Faq::factory()->create(['status' => 'published', 'is_active' => true]);
        $this->assertSame('draft', $faq->status);
        $this->assertSame(0, Faq::published()->count());
        $public = $this->published('Câu hỏi đã duyệt');
        $public->update(['answer' => 'Đáp án đã thay đổi']);
        $this->assertSame('needs_review', $public->status);
        $this->assertNull($public->reviewed_at);
        $this->assertSame(0, Faq::published()->count());
    }

    public function test_candidate_exact_dedup_and_safe_accent_highlight(): void
    {
        $service = app(FaqPublicationService::class);
        $a = $service->candidate(['question' => 'Máy lạnh?', 'answer' => 'An toàn']);
        $b = $service->candidate(['question' => 'may lanh?', 'answer' => 'an toan']);
        $this->assertSame($a->id, $b->id);
        $this->assertFalse($a->is_active);
        $html = app(FaqHighlighter::class)->highlight('Máy lạnh <img src=x onerror=alert(1)> & tốt', 'may lanh');
        $this->assertStringContainsString('<mark>Máy</mark> <mark>lạnh</mark>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&amp;', $html);
    }
}
