<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\QuoteRequest;
use App\Services\Mail\MailDispatchService;
use App\Services\Product\ProductTechnicalFactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class QuickQuoteCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_without_display_capacity_is_saved_with_null_btu(): void
    {
        $product = Product::factory()->create();
        $this->mock(ProductTechnicalFactResolver::class)
            ->shouldReceive('getDisplay')
            ->withArgs(fn (Product $selected, string $field): bool => $selected->is($product) && $field === 'marketing_capacity_btu')
            ->once()
            ->andReturnNull();

        $payload = $this->payload(['product_id' => $product->id, 'product_capacity_btu' => '']);
        $response = $this->postJson(route('quote.quick'), $payload);

        $response->assertOk()->assertJsonPath('success', true);
        $quote = QuoteRequest::findOrFail($response->json('quote_id'));
        $this->assertSame($product->id, $quote->product_id);
        $this->assertNull($quote->product_capacity_btu);
        $this->assertNull($quote->selected_product_snapshot['btu']);
        $this->assertDatabaseHas('leads', [
            'quote_request_id' => $quote->id,
            'interested_product_id' => $product->id,
        ]);
    }

    public function test_product_snapshot_capacity_is_used_when_input_is_missing(): void
    {
        $product = Product::factory()->create(['marketing_capacity_btu' => 24000]);
        $before = $product->fresh()->getRawOriginal();

        $response = $this->postJson(route('quote.quick'), $this->payload(['product_id' => $product->id]));

        $response->assertOk()->assertJsonPath('success', true);
        $quote = QuoteRequest::findOrFail($response->json('quote_id'));
        $this->assertSame(24000, $quote->product_capacity_btu);
        $this->assertEquals(24000, $quote->selected_product_snapshot['btu']);
        $this->assertSame($before, $product->fresh()->getRawOriginal());
    }

    public function test_valid_explicit_capacity_takes_precedence_over_snapshot(): void
    {
        $product = Product::factory()->create(['marketing_capacity_btu' => 24000]);

        $response = $this->postJson(route('quote.quick'), $this->payload([
            'product_id' => $product->id,
            'product_capacity_btu' => '18000',
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $quote = QuoteRequest::findOrFail($response->json('quote_id'));
        $this->assertSame(18000, $quote->product_capacity_btu);
        $this->assertEquals(24000, $quote->selected_product_snapshot['btu']);
    }

    public function test_without_product_the_same_token_creates_one_quote_and_general_lead(): void
    {
        $payload = $this->payload();

        $response = $this->postJson(route('quote.quick'), $payload);
        $response->assertOk()->assertJsonPath('success', true);
        $quote = QuoteRequest::findOrFail($response->json('quote_id'));
        $this->assertNull($quote->product_id);
        $this->assertNull($quote->product_capacity_btu);
        $this->assertNull($quote->selected_product_snapshot);

        $this->postJson(route('quote.quick'), $payload)
            ->assertOk()
            ->assertJsonPath('quote_id', $quote->id)
            ->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('quote_requests', 1);
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseHas('leads', [
            'quote_request_id' => $quote->id,
            'interested_product_id' => null,
            'lead_type' => 'general',
        ]);
    }

    public function test_invalid_product_capacity_and_contact_data_create_no_records(): void
    {
        foreach (['18k BTU', '18000.5', -1, 4294967296] as $value) {
            $this->postJson(route('quote.quick'), $this->payload(['product_capacity_btu' => $value]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('product_capacity_btu');
        }

        $this->postJson(route('quote.quick'), $this->payload([
            'product_id' => 999999,
            'full_name' => '',
            'phone' => 'abc',
            'email' => 'bad-email',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id', 'full_name', 'phone', 'email']);

        $this->assertDatabaseCount('quote_requests', 0);
        $this->assertDatabaseCount('leads', 0);
        $this->assertSame(0, RateLimiter::attempts('quote_quick:127.0.0.1'));
    }

    public function test_failure_before_submission_creates_no_records(): void
    {
        $product = Product::factory()->create();
        $this->mock(ProductTechnicalFactResolver::class)
            ->shouldReceive('getDisplay')
            ->once()
            ->andThrow(new RuntimeException('Quick Quote test resolver failure'));

        $this->postJson(route('quote.quick'), $this->payload(['product_id' => $product->id]))
            ->assertInternalServerError();

        $this->assertDatabaseCount('quote_requests', 0);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_mail_exception_after_submission_preserves_success_and_does_not_resend_on_replay(): void
    {
        $mail = $this->mock(MailDispatchService::class);
        $mail->shouldReceive('sendEvent')->once()->andThrow(new RuntimeException('Test admin mail failure'));
        $mail->shouldReceive('sendCustomerEvent')->once()->andThrow(new RuntimeException('Test customer mail failure'));
        $payload = $this->payload(['email' => 'quick-quote@example.test']);

        $response = $this->postJson(route('quote.quick'), $payload);
        $response->assertOk()->assertJsonPath('success', true);
        $this->postJson(route('quote.quick'), $payload)
            ->assertOk()
            ->assertJsonPath('quote_id', $response->json('quote_id'))
            ->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('quote_requests', 1);
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_rate_limited_request_creates_no_records(): void
    {
        RateLimiter::increment('quote_quick:127.0.0.1', 3600, 10);

        $this->postJson(route('quote.quick'), $this->payload())
            ->assertTooManyRequests()
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('quote_requests', 0);
        $this->assertDatabaseCount('leads', 0);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'submission_token' => (string) Str::uuid(),
            'full_name' => 'Quick Quote Test',
            'phone' => '0900000101',
        ], $overrides);
    }
}
