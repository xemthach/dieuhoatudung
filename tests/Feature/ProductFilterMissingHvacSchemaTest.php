<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Product\ProductFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductFilterMissingHvacSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_detail_renders_without_hvac_taxonomy_table(): void
    {
        $product = Product::factory()->create(['is_active' => true]);
        Schema::drop('hvac_product_taxonomies');

        $view = app(\App\Services\Catalogue\HvacProductView::class)->forProduct($product);
        $this->assertNull($view['taxonomy']);
        $this->assertNull($view['bundle']);
        $this->assertNull($view['item_stock']);
        foreach (['attributes', 'configuration', 'relations', 'warranties'] as $key) {
            $this->assertTrue($view[$key]->isEmpty());
        }
        $this->get(route('product.show', $product->slug))->assertOk();
    }

    public function test_filters_fail_closed_without_taxonomy_table_while_plain_listing_still_works(): void
    {
        $product = Product::factory()->create(['is_active' => true, 'technical_capacity_btu' => 12000]);
        Schema::drop('hvac_product_taxonomies');
        $service = app(ProductFilterService::class);

        $counts = $service->capacityCounts(Product::query());
        $this->assertSame(array_fill_keys(array_keys(ProductFilterService::CAPACITY_FILTER_OPTIONS), 0), $counts);
        $this->assertTrue($service->apply(Product::query(), Request::create('/'))->whereKey($product->id)->exists());
        foreach ([['btu' => ['9000-12000']], ['product_family' => 'air_conditioning'], ['form_factor' => 'wall_mounted']] as $filters) {
            $this->assertSame(0, $service->apply(Product::query(), Request::create('/', 'GET', $filters))->count());
        }
        $this->assertTrue($service->apply(Product::query(), Request::create('/', 'GET', ['sort' => 'btu_asc']))->whereKey($product->id)->exists());
    }
}
