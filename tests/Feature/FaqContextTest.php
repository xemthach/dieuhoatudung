<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Faq;
use App\Models\FaqTopic;
use App\Models\Post;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Faq\FaqContextResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FaqContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_always_starts_as_draft(): void
    {
        $faq = Faq::create([
            'question' => 'Draft question?',
            'answer' => 'Draft answer.',
            'is_active' => true,
            'status' => 'published',
        ]);

        $this->assertSame('draft', $faq->status);
        $this->assertNull($faq->reviewed_by);
        $this->assertNull($faq->reviewed_at);
        $this->assertNull($faq->published_at);
    }

    public function test_unpublished_faqs_are_hidden_from_all_context_queries(): void
    {
        $product = Product::factory()->create(['is_active' => true]);
        $draft = Faq::factory()->create(['question' => 'Draft Q?', 'answer' => 'A', 'is_global' => true]);
        $product->faqs()->attach($draft->id);

        $resolver = app(FaqContextResolver::class);
        $this->assertTrue($resolver->forProduct($product)->isEmpty());
        $this->assertTrue($resolver->global()->isEmpty());
        $this->assertSame(0, Faq::query()->published()->count());
    }

    public function test_product_prefers_direct_then_category_then_global(): void
    {
        $category = ProductCategory::factory()->create(['is_active' => true]);
        $product = Product::factory()->create(['is_active' => true, 'product_category_id' => $category->id]);

        $global = $this->publishFaq(['question' => 'Global?', 'answer' => 'G', 'is_global' => true, 'sort_order' => 1]);
        $categoryFaq = $this->publishFaq(['question' => 'Category?', 'answer' => 'C', 'sort_order' => 1]);
        $direct = $this->publishFaq(['question' => 'Direct?', 'answer' => 'D', 'sort_order' => 1]);
        $category->faqs()->attach($categoryFaq->id);
        $product->faqs()->attach($direct->id);

        $resolver = app(FaqContextResolver::class);
        $this->assertSame(['Direct?', 'Category?', 'Global?'], $resolver->forProduct($product)->pluck('question')->all());

        $product->faqs()->detach();
        $this->assertSame(['Category?', 'Global?'], $resolver->forProduct($product->fresh('category'))->pluck('question')->all());

        $category->faqs()->detach();
        $this->assertSame(['Global?'], $resolver->forProduct($product->fresh('category'))->pluck('question')->all());
        $this->assertSame($global->id, $resolver->global()->first()->id);
    }

    public function test_product_ranked_fill_direct_category_global_without_duplicates(): void
    {
        $category = ProductCategory::factory()->create(['is_active' => true]);
        $product = Product::factory()->create(['is_active' => true, 'product_category_id' => $category->id]);

        $direct = $this->publishFaq(['question' => 'Direct?', 'answer' => 'D', 'sort_order' => 1, 'is_global' => true]);
        $categoryFaq = $this->publishFaq(['question' => 'Category?', 'answer' => 'C', 'sort_order' => 2, 'is_global' => true]);
        $global = $this->publishFaq(['question' => 'Global?', 'answer' => 'G', 'sort_order' => 3, 'is_global' => true]);
        $product->faqs()->attach($direct->id);
        $category->faqs()->attach([$direct->id, $categoryFaq->id]);

        $questions = app(FaqContextResolver::class)->forProduct($product->fresh('category'))->pluck('question')->all();
        $this->assertSame(['Direct?', 'Category?', 'Global?'], $questions);
        $this->assertCount(3, array_unique($questions));
        $this->assertContains($global->question, $questions);
    }

    public function test_blog_uses_explicit_or_topic_only_not_global(): void
    {
        $post = Post::factory()->create();
        $this->publishFaq(['question' => 'Global blog?', 'answer' => 'G', 'is_global' => true]);
        $topic = FaqTopic::query()->create(['name' => 'Inverter', 'slug' => 'inverter']);
        $topicFaq = $this->publishFaq(['question' => 'Topic?', 'answer' => 'T']);
        $topicFaq->topics()->attach($topic->id);
        $explicit = $this->publishFaq(['question' => 'Post FAQ?', 'answer' => 'P']);
        $post->faqs()->attach($explicit->id);

        $resolver = app(FaqContextResolver::class);
        $this->assertSame(['Post FAQ?'], $resolver->forPost($post, 'inverter')->pluck('question')->all());

        $post->faqs()->detach();
        $this->assertSame(['Topic?'], $resolver->forPost($post->fresh(), 'inverter')->pluck('question')->all());
        $this->assertTrue($resolver->forPost($post->fresh())->isEmpty());
    }

    public function test_category_does_not_fall_back_to_global(): void
    {
        $category = ProductCategory::factory()->create(['is_active' => true]);
        $this->publishFaq(['question' => 'Global cat?', 'answer' => 'G', 'is_global' => true]);

        $this->assertTrue(app(FaqContextResolver::class)->forCategory($category)->isEmpty());
    }

    public function test_brand_uses_explicit_published_only(): void
    {
        $brand = Brand::factory()->create(['is_active' => true]);
        $this->publishFaq(['question' => 'Global brand?', 'answer' => 'G', 'is_global' => true]);
        $faq = $this->publishFaq(['question' => 'Brand FAQ?', 'answer' => 'B']);
        $draft = Faq::factory()->create(['question' => 'Draft brand?', 'answer' => 'D']);
        $brand->faqs()->attach([$faq->id, $draft->id]);

        $this->assertSame(['Brand FAQ?'], app(FaqContextResolver::class)->forBrand($brand)->pluck('question')->all());
    }

    public function test_queries_are_bounded_by_initial_limit(): void
    {
        $product = Product::factory()->create(['is_active' => true]);
        for ($i = 1; $i <= 8; $i++) {
            $faq = $this->publishFaq(['question' => "Q{$i}?", 'answer' => "A{$i}", 'sort_order' => $i, 'is_global' => true]);
            $product->faqs()->attach($faq->id, ['sort_order' => $i]);
        }

        $resolver = app(FaqContextResolver::class);
        $this->assertSame(6, $resolver->limit());
        $this->assertCount(6, $resolver->forProduct($product));
        $this->assertCount(6, $resolver->global());
        $this->assertSame(['Q1?', 'Q2?', 'Q3?', 'Q4?', 'Q5?', 'Q6?'], $resolver->forProduct($product)->pluck('question')->all());
    }

    public function test_inline_arrays_are_capped_without_status(): void
    {
        $items = collect(range(1, 10))->map(fn ($i) => (object) ['question' => "I{$i}", 'answer' => "A{$i}"]);
        $capped = app(FaqContextResolver::class)->capInline($items, 'btu');
        $this->assertCount(6, $capped);
        $this->assertFalse(isset($capped->first()->status));
    }

    private function publishFaq(array $attributes): Faq
    {
        $faq = Faq::factory()->create($attributes);
        $reviewer = User::factory()->create();
        DB::table('faqs')->where('id', $faq->id)->update([
            'status' => 'published',
            'is_active' => true,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'published_at' => now(),
        ]);

        return $faq->fresh();
    }
}
