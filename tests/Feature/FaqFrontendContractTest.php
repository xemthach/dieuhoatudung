<?php

namespace Tests\Feature;

use App\Models\Faq;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaqFrontendContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_faq_item_exposes_accessible_accordion_without_cloak(): void
    {
        $faq = Faq::factory()->create([
            'question' => 'Câu hỏi kiểm tra',
            'answer' => 'Câu trả lời <script>alert(1)</script>',
            'is_active' => true,
        ]);

        $html = view('components.faq-item', [
            'faq' => $faq,
            'open' => false,
        ])->render();

        $this->assertStringNotContainsString('x-cloak', $html);
        $this->assertStringContainsString('aria-controls="faq-'.$faq->id.'-answer"', $html);
        $this->assertStringContainsString('aria-expanded="true"', $html);
        $this->assertStringContainsString('data-faq-trigger', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_faq_hub_renders_get_search_and_results_panel(): void
    {
        $faq = Faq::factory()->create([
            'question' => 'Máy lạnh inverter là gì?',
            'answer' => 'Máy lạnh inverter điều chỉnh công suất.',
            'is_active' => true,
        ]);
        \Illuminate\Support\Facades\DB::table('faqs')->where('id', $faq->id)->update([
            'status' => 'published',
            'reviewed_by' => \App\Models\User::factory()->create()->id,
            'reviewed_at' => now(),
        ]);

        $html = $this->get(route('faq.dieu-hoa'))->assertOk()->getContent();

        $this->assertStringContainsString('data-faq-hub', $html);
        $this->assertStringContainsString('data-faq-results', $html);
        $this->assertStringContainsString('method="GET"', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertMatchesRegularExpression('/data-faq-results[\s\S]*data-faq-item/', $html);
        $this->assertStringContainsString('Máy lạnh inverter là gì?', $html);
    }
}
