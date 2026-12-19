<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Services\AI\AIContentGovernance;
use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacEvidence;
use App\Services\Catalogue\HvacExchange;
use App\Services\Catalogue\HvacExchangeApply;
use App\Services\Catalogue\HvacLegacyMapping;
use App\Services\Catalogue\HvacOffers;
use App\Services\Catalogue\HvacTaxonomy;
use App\Services\Catalogue\HvacVariants;
use App\Services\Merchant\MerchantFeedService;
use App\Services\Product\ProductComparisonService;
use App\Services\Product\ProductFilterService;
use App\Services\Schema\SchemaService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HvacCatalogueWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;
    private User $reviewer;
    private HvacEvidence $evidence;
    private HvacCatalogue $catalogue;
    private HvacOffers $offers;
    private int $document;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::factory()->create(['slug' => 'test-hvac-manufacturer']);
        $this->reviewer = User::factory()->create(['is_active' => true]);
        $this->reviewer->givePermissionTo(Permission::findOrCreate('catalogue_dossier.review'));
        $this->evidence = app(HvacEvidence::class);
        $this->catalogue = app(HvacCatalogue::class);
        $this->offers = app(HvacOffers::class);
        $this->document = $this->document('VN');
        $this->evidence->verifyDocument($this->document, $this->reviewer);
    }

    public function test_cassette_panel_requires_an_exact_pair_and_revocation_hides_the_relation(): void
    {
        $cassette = $this->item('CASS-4', ['form_factor' => 'cassette_4_way']);
        $panel = $this->accessory('PANEL-A', 'panel');
        $wrong = $this->accessory('PANEL-B', 'panel');
        $fact = $this->relation($panel, $cassette, 'PANEL_FOR', 'REQUIRED_SEPARATE');

        $this->assertSame(['PANEL-A'], $this->catalogue->compatibilities($cassette)->pluck('product.model_code')->all());
        $this->assertSame('REQUIRED_SEPARATE', $this->offers->selectedConfiguration($cassette, [])[0]['requiredness']);
        $this->assertSame('p. 12 / T1', $this->evidence->trace($fact)['page_or_table']);
        $this->assertRejected(fn () => $this->catalogue->recordCompatibility($wrong, $cassette, 'PANEL_FOR', 'REQUIRED_SEPARATE', $fact));
        $this->assertRejected(fn () => $this->offers->selectedConfiguration($cassette, [$wrong->id]));
        $this->get(route('quote.index', ['product' => $cassette->slug, 'configuration_items' => [$wrong->id]]))->assertUnprocessable();

        $schema = app(SchemaService::class)->product($panel);
        $this->assertSame(route('product.show', $cassette->slug), $schema['isAccessoryOrSparePartFor'][0]['url']);
        $this->evidence->revokeFact($fact, $this->reviewer);
        $this->assertCount(0, $this->catalogue->compatibilities($cassette));
    }

    public function test_remote_and_receiver_selection_is_exact_and_saved_by_the_quote_endpoint(): void
    {
        $cassette = $this->item('CASS-360', ['form_factor' => 'cassette_360']);
        $included = $this->accessory('REMOTE-INCLUDED', 'wired_controller');
        $remote = $this->accessory('REMOTE-OPTION', 'wireless_controller');
        $receiver = $this->accessory('RECEIVER-X', 'receiver');
        $this->relation($cassette, $included, 'CONTROLLED_BY', 'INCLUDED');
        $this->relation($cassette, $remote, 'CONTROLLED_BY', 'OPTIONAL');
        $this->relation($receiver, $remote, 'RECEIVER_FOR', 'REQUIRED_SEPARATE');
        $conditional = $this->verified('relation:REQUIRES', HvacCatalogue::compatibilityValue('CONDITIONAL', $remote), $cassette, null, $receiver);
        $this->catalogue->recordCompatibility($cassette, $receiver, 'REQUIRES', 'CONDITIONAL', $conditional, $remote);
        $this->assertEquals(['REMOTE-INCLUDED'], array_column($this->offers->selectedConfiguration($cassette, []), 'model_code'));

        $quoteUrl = route('quote.index', ['product' => $cassette->slug, 'configuration_items' => [$remote->id]]);
        $this->get(route('product.show', $cassette->slug))->assertOk()->assertSee('Chọn cấu hình báo giá')
            ->assertSee('REMOTE-INCLUDED')->assertSee('REMOTE-OPTION')->assertSee('Khi chọn REMOTE-OPTION');
        $this->get($quoteUrl)->assertOk()->assertSee('RECEIVER-X');
        $this->post(route('quote.store'), [
            'product_id' => $cassette->id,
            'entry_context' => 'product',
            'full_name' => 'Catalogue Fixture',
            'phone' => '0900000000',
            'configuration_items' => [$remote->id],
        ])->assertRedirect(route('quote.index'));
        $snapshot = QuoteRequest::sole()->selected_product_snapshot['hvac'];
        $this->assertEqualsCanonicalizing(['REMOTE-INCLUDED', 'REMOTE-OPTION', 'RECEIVER-X'], array_column($snapshot['items'], 'model_code'));
    }

    public function test_fact_ownership_for_ducted_floor_standing_controller_ventilation_and_systems(): void
    {
        $ducted = $this->item('DUCT-150', ['form_factor' => 'ducted_high_static']);
        $outdoor = $this->item('VRF-OUT', ['component_role' => 'outdoor', 'system_family' => 'vrf']);
        $controller = $this->accessory('CENTRAL-A', 'central_controller');
        $floor = $this->item('FLOOR-A', ['product_kind' => 'equipment', 'component_role' => null, 'form_factor' => 'floor_standing']);
        $erv = $this->item('ERV-01', ['product_family' => 'ventilation', 'product_kind' => 'equipment', 'component_role' => 'ventilator', 'system_family' => 'erv']);
        $this->attribute($ducted, 'external_static_pressure', '20–150');
        $this->attribute($outdoor, 'compressor', 'Scroll');
        $this->attribute($controller, 'protocol', 'Fixture bus');
        $this->attribute($erv, 'heat_recovery_efficiency', '78');
        $this->assertSame('floor_standing', $this->catalogue->verifiedTaxonomy($floor)->form_factor);
        $this->assertSame('20–150', $this->catalogue->attributes($ducted)->sole()['value']);
        $this->assertRejected(fn () => $this->attribute($outdoor, 'external_static_pressure', '150'));
        $this->assertRejected(fn () => $this->attribute($controller, 'matched_capacity_btu', 48000));
        $warranty = $this->verified('warranty:compressor', 60, $outdoor);
        $this->catalogue->putWarranty($outdoor, 'compressor', 60, $warranty);
        $this->assertSame('compressor', $this->catalogue->warranties($outdoor)->sole()->scope);
        $this->assertRejected(fn () => $this->catalogue->putWarranty($ducted, 'compressor', 60, $warranty));

        foreach (['multi_split', 'vrf'] as $family) {
            $system = $this->item('SYSTEM-'.$family, ['product_kind' => 'system', 'component_role' => null,
                'system_family' => $family, 'sell_mode' => 'configurable']);
            $systemId = $this->catalogue->createSystem($system, 'system-'.$family, 'Fixture system');
            if ($family === 'vrf') {
                $this->relation($system, $controller, 'CONTROLLED_BY', 'OPTIONAL');
                $this->assertSame('CENTRAL-A', $this->catalogue->compatibilities($system)->sole()['product']->model_code);
            }
            $familyIndoor = $this->item('INDOOR-'.$family, ['system_family' => $family, 'form_factor' => 'wall_mounted']);
            $familyOutdoor = $family === 'vrf' ? $outdoor : $this->item('MULTI-OUT', ['component_role' => 'outdoor', 'system_family' => $family]);
            foreach ([$familyIndoor, $familyOutdoor] as $member) {
                $fact = $this->verified('system_member', ['quantity' => 1, 'requiredness' => 'INCLUDED'], null, $systemId, $member);
                $this->catalogue->addSystemMember($systemId, $member, 1, 'INCLUDED', $fact);
            }
            $capacity = $this->verified('attribute:matched_capacity_btu', 48000, null, $systemId);
            $this->catalogue->putAttribute('matched_capacity_btu', 48000, $capacity, systemId: $systemId);
            $this->assertCount(2, $this->catalogue->systemMembers($systemId));
            $this->assertSame(48000, $this->catalogue->attributes(systemId: $systemId)->sole()['value']);
            $this->assertCount(0, $this->catalogue->attributes($familyIndoor));
        }
    }

    public function test_purifier_filter_and_ai_claims_are_bound_to_the_subject(): void
    {
        $purifier = $this->item('PURIFIER-A', [
            'product_kind' => 'equipment', 'product_family' => 'air_purification',
            'component_role' => 'purifier', 'system_family' => 'air_purifier',
        ], [
            'marketing_capacity_btu' => 18000, 'technical_capacity_btu' => 18000,
            'product_category_id' => \App\Models\ProductCategory::factory()->create(['slug' => 'dieu-hoa-treo-tuong'])->id,
        ]);
        $filter = $this->item('FILTER-101', ['product_family' => 'consumable', 'component_role' => 'filter']);
        $this->attribute($purifier, 'cadr', 350);
        $this->attribute($purifier, 'area_test_basis', 'Fixture chamber A');
        $this->relation($filter, $purifier, 'FILTER_FOR', 'OPTIONAL');
        $this->assertRejected(fn () => $this->attribute($filter, 'cadr', 350));
        $this->get(route('product.show', $purifier->slug))->assertOk()->assertSee('CADR')->assertSee('350')->assertDontSee('Công suất BTU');
        $rated = app(ProductComparisonService::class)->buildGroupedSpecs(collect([$purifier, $filter]));
        $this->assertSame(['350 m³/h', '—'], collect($rated['Thông số theo chủ thể'])->firstWhere('key', 'hvac_cadr')['values']);
        $matches = app(ProductFilterService::class)->apply(Product::query(), Request::create('/san-pham?product_family=air_purification'))->pluck('id')->all();
        $this->assertSame([$purifier->id], $matches);
        $btuMatches = app(ProductFilterService::class)->apply(Product::query(), Request::create('/san-pham?btu=18000'))->pluck('id')->all();
        $this->assertNotContains($purifier->id, $btuMatches);
        $this->get(route('products.index', ['product_family' => 'air_purification']))->assertOk()->assertSee('noindex,follow');
        $schema = app(SchemaService::class)->product($filter);
        $this->assertSame(route('product.show', $purifier->slug), $schema['isConsumableFor'][0]['url']);
        $governance = app(AIContentGovernance::class);
        $context = $governance->buildProductContext($purifier);
        $this->assertSame(350, $context['allowed_facts']['hvac.cadr']['value']);
        $this->assertArrayNotHasKey('product.marketing_capacity_btu', $context['allowed_facts']);
        $audit = $governance->validateText('18.000 BTU. HEPA H13. UV-C và ion âm. Tương thích với FILTER-Z.', $context);
        foreach (['capacity_subject', 'hepa_claim', 'uv', 'ion', 'compatibility_or_inclusion'] as $code) {
            $this->assertContains('hvac_evidence:'.$code, $audit['blocked_claims']);
        }
        $this->assertNotContains('hvac_evidence:compatibility_or_inclusion',
            $governance->validateText('Tương thích với FILTER-101.', $context)['blocked_claims']);
        $this->assertContains('hvac_evidence:compatibility_or_inclusion',
            $governance->validateText('Tương thích với FILTER-101-OTHER.', $context)['blocked_claims']);
        $this->assertContains('hvac_evidence:compatibility_or_inclusion',
            $governance->validateText('Bao gồm FILTER-101.', $context)['blocked_claims']);
    }

    public function test_bundle_price_and_partial_stock_warranty_merchant_and_quote(): void
    {
        $cassette = $this->item('CASS-ONE', ['form_factor' => 'cassette_1_way'], ['regular_price' => 10000000, 'sale_price' => null]);
        $panel = $this->accessory('PANEL-ONE', 'panel', ['regular_price' => 500000, 'sale_price' => null]);
        $bundle = $this->item('SET-ONE', ['product_kind' => 'set', 'component_role' => null, 'sell_mode' => 'complete_set'], [
            'regular_price' => 9900000, 'sale_price' => null, 'main_image' => 'https://example.test/set.jpg',
        ]);
        $this->relation($panel, $cassette, 'PANEL_FOR', 'REQUIRED_SEPARATE');
        $this->offers->putBundle($bundle, $cassette, 'bundle-one', [
            ['product_id' => $cassette->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
            ['product_id' => $panel->id, 'quantity' => 2, 'requiredness' => 'INCLUDED'],
        ], true);
        $this->offers->setInventory($cassette, 5);
        $this->assertNull($this->offers->availability($bundle)['stock']);
        $this->assertStringNotContainsString('<g:is_bundle>', app(MerchantFeedService::class)->generateXml());
        $this->offers->setInventory($panel, 1);
        $this->assertSame(0, $this->offers->availability($bundle)['stock']);
        $this->offers->setInventory($panel, 0);
        $this->assertSame('https://schema.org/OutOfStock', app(SchemaService::class)->product($panel)['offers']['availability']);
        $xml = app(MerchantFeedService::class)->generateXml();
        $this->assertStringContainsString('<g:is_bundle>yes</g:is_bundle>', $xml);
        $this->assertStringContainsString('<g:price>9900000 VND</g:price>', $xml);
        $this->assertStringContainsString('<g:availability>out_of_stock</g:availability>', $xml);
        $warranty = $this->verified('warranty:panel', 12, $panel);
        $this->catalogue->putWarranty($panel, 'panel', 12, $warranty);
        $this->assertCount(1, $this->catalogue->warranties($panel));
        $this->assertCount(0, $this->catalogue->warranties($bundle));
        $this->assertRejected(fn () => $this->catalogue->putWarranty($cassette, 'panel', 12, $warranty));
        $this->get(route('product.show', $bundle->slug))->assertOk()
            ->assertSee('Giá trọn bộ')->assertSee('9,900,000')->assertSee('500,000')->assertSee('Tồn bộ: 0');
        $schema = app(SchemaService::class)->product($bundle);
        $this->assertSame('https://schema.org/OutOfStock', $schema['offers']['availability']);
        $this->assertArrayNotHasKey('isVariantOf', $schema);
        $this->assertSame(9900000.0, $this->offers->quoteSnapshot($bundle, [])['set_price']);
        $this->get(route('quote.index', ['product' => $bundle->slug]))->assertOk()
            ->assertSee('Báo giá trọn bộ')->assertSee('PANEL-ONE × 2');
        $this->post(route('quote.store'), [
            'product_id' => $bundle->id, 'entry_context' => 'product', 'full_name' => 'Bundle Fixture', 'phone' => '0900000000',
        ])->assertRedirect(route('quote.index'));
        $snapshot = QuoteRequest::sole()->selected_product_snapshot['hvac'];
        $this->assertSame('bundle', $snapshot['type']);
        $this->assertEquals(9900000, $snapshot['set_price']);
        $this->assertSame(2, collect($snapshot['items'])->firstWhere('sku', 'PANEL-ONE')['quantity']);
    }

    public function test_bundle_pricing_modes_are_explicit_and_quote_only_has_no_numeric_price(): void
    {
        $main = $this->item('PRICE-MAIN', ['form_factor' => 'cassette_1_way'], ['regular_price' => 1000000, 'sale_price' => null]);
        $panel = $this->accessory('PRICE-PANEL', 'panel', ['regular_price' => 250000, 'sale_price' => null]);
        $bundle = $this->item('PRICE-SET', ['product_kind' => 'set', 'component_role' => null, 'sell_mode' => 'complete_set'], [
            'regular_price' => 9999999, 'sale_price' => null, 'price_includes_vat' => true,
        ]);
        $this->relation($panel, $main, 'PANEL_FOR', 'REQUIRED_SEPARATE');
        $this->offers->putBundle($bundle, $main, 'price-set', [
            ['product_id' => $main->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
            ['product_id' => $panel->id, 'quantity' => 2, 'requiredness' => 'INCLUDED'],
        ], false, null, 'SUM_COMPONENT_PRICES');
        $this->offers->setInventory($main, 2);
        $this->offers->setInventory($panel, 4);

        $snapshot = $this->offers->quoteSnapshot($bundle, []);
        $this->assertSame('SUM_COMPONENT_PRICES', $snapshot['pricing_mode']);
        $this->assertSame(1500000.0, $snapshot['set_price']);
        $this->assertTrue($snapshot['price_includes_vat']);

        $this->offers->putBundle($bundle, $main, 'price-set', [
            ['product_id' => $main->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
            ['product_id' => $panel->id, 'quantity' => 2, 'requiredness' => 'INCLUDED'],
        ], false, null, 'QUOTE_ONLY');
        $snapshot = $this->offers->quoteSnapshot($bundle, []);
        $this->assertSame('QUOTE_ONLY', $snapshot['pricing_mode']);
        $this->assertNull($snapshot['set_price']);
        $this->assertNull($this->offers->availability($bundle)['set_price']);
        $this->assertArrayNotHasKey('offers', app(SchemaService::class)->product($bundle));
        $this->assertStringNotContainsString('PRICE-SET', app(MerchantFeedService::class)->generateXml());
    }

    public function test_true_variants_keep_canonical_urls_and_never_group_components(): void
    {
        $axes = ['product_kind' => 'equipment', 'product_family' => 'air_purification', 'component_role' => 'purifier', 'system_family' => 'air_purifier'];
        $white = $this->item('VAR-WHITE', $axes, ['main_image' => 'https://example.test/white.jpg']);
        $blue = $this->item('VAR-BLUE', $axes, ['main_image' => 'https://example.test/blue.jpg']);
        $panel = $this->accessory('VAR-PANEL', 'panel');
        $rows = [];
        foreach ([[$white, 'White'], [$blue, 'Blue'], [$panel, 'Black']] as [$product, $label]) {
            $rows[] = ['product_id' => $product->id, 'label' => $label,
                'fact_evidence_id' => $this->verified('variant:filter-color', ['axis' => 'color', 'label' => $label], $product)];
        }
        $variants = app(HvacVariants::class);
        $this->assertRejected(fn () => $variants->put('filter-color', 'Fixture group', 'color', $rows));
        $variants->put('filter-color', 'Fixture group', 'color', array_slice($rows, 0, 2));
        $schema = app(SchemaService::class)->product($white);
        $this->assertSame('ProductGroup', $schema['isVariantOf']['@type']);
        $this->assertCount(2, $schema['isVariantOf']['hasVariant']);
        $this->assertSame(route('product.show', $white->slug), $schema['url']);
        $this->get(route('product.show', $white->slug))->assertOk()
            ->assertSee('Fixture group')->assertSee('White')->assertSee('VAR-WHITE');
        $this->assertStringContainsString('<g:item_group_id>filter-color</g:item_group_id>', app(MerchantFeedService::class)->generateXml());
    }

    public function test_foreign_sources_and_unverified_inference_remain_candidates(): void
    {
        $foreign = $this->document('US');
        $this->assertRejected(fn () => $this->evidence->verifyDocument($foreign, $this->reviewer));
        $product = $this->item('LOCAL-ONLY');
        $rawBefore = $product->fresh()->getRawOriginal();
        $this->assertRejected(fn () => $this->catalogue->classify($product, HvacCatalogue::axes($this->catalogue->taxonomy($product))));
        $this->assertSame($rawBefore, $product->fresh()->getRawOriginal());
        $product->update(['model_code' => 'NEW-MODEL']);
        $this->assertNull($this->catalogue->verifiedTaxonomy($product->fresh()));
    }

    public function test_sku_is_unique_but_model_code_is_not_a_sellable_identity(): void
    {
        $a = $this->item('SAME-MODEL', [], ['sku' => 'SKU-FIRST']);
        $b = $this->item('SAME-MODEL', [], ['sku' => 'SKU-SECOND']);
        $this->assertNotSame($a->id, $b->id);
        $this->expectException(UniqueConstraintViolationException::class);
        Product::factory()->create(['sku' => $a->sku]);
    }

    public function test_xlsx_csv_and_json_round_trip_through_a_reviewed_additive_exchange(): void
    {
        $product = $this->item('PROFILE-CASS', ['form_factor' => 'cassette_2_way']);
        $panel = $this->accessory('PROFILE-PANEL', 'panel');
        $this->relation($panel, $product, 'PANEL_FOR', 'REQUIRED_SEPARATE');
        $this->attribute($product, 'airflow', 'Fixture airflow');
        $offer = $this->item('PROFILE-SET', ['product_kind' => 'set', 'component_role' => null, 'sell_mode' => 'complete_set']);
        $this->offers->putBundle($offer, $product, 'profile-set', [
            ['product_id' => $product->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
            ['product_id' => $panel->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
        ], true);
        $this->offers->setInventory($product, 4);
        $this->offers->setInventory($panel, 2);
        $warranty = $this->verified('warranty:panel', 12, $panel);
        $this->catalogue->putWarranty($panel, 'panel', 12, $warranty);
        $engine = app(HvacExchange::class);
        $package = $engine->package();
        $dir = storage_path('framework/testing/'.Str::uuid());
        File::ensureDirectoryExists($dir);
        try {
            foreach (['xlsx', 'csv', 'json'] as $extension) {
                $file = $dir.'/hvac.'.$extension;
                $engine->write($file, $package);
                $read = $engine->read($file);
                $this->assertEquals($package, $read);
                $this->assertSame($engine->stage($package), $engine->stage($read));
            }
            $id = $engine->stage($package);
            $this->assertDatabaseHas('hvac_exchange_packages', ['id' => $id, 'status' => 'CANDIDATE']);
            $before = $product->fresh()->getRawOriginal();
            app(HvacExchangeApply::class)->apply($id, $this->reviewer);
            $this->assertDatabaseHas('hvac_exchange_packages', ['id' => $id, 'status' => 'APPLIED']);
            $this->assertSame($before, $product->fresh()->getRawOriginal());
            $this->assertCount(1, $this->catalogue->compatibilities($product));
            $this->assertSame(2, $this->offers->availability($offer)['stock']);
            $this->assertCount(1, $this->catalogue->warranties($panel));
            $newReference = (string) Str::uuid();
            $changed = $package;
            foreach ($changed['sections']['Facts'] as &$row) {
                if ($row['claim'] === 'warranty:panel') {
                    $row['reference'] = $newReference;
                }
            }
            unset($row);
            $changed['sections']['Warranties'][0]['fact_reference'] = $newReference;
            $changed['sha256'] = hash('sha256', HvacEvidence::json($changed['sections']));
            $target = $engine->stage($changed);
            $this->assertRejected(fn () => app(HvacExchangeApply::class)->apply($target, $this->reviewer));
            $this->assertDatabaseHas('hvac_exchange_packages', ['id' => $target, 'status' => 'CANDIDATE']);
            app(HvacExchangeApply::class)->apply($target, $this->reviewer, [$newReference => $warranty]);
            $this->assertDatabaseHas('hvac_exchange_packages', ['id' => $target, 'status' => 'APPLIED']);
            $package['sections']['Compatibility'][0]['related_sku'] = 'FORGED-SKU';
            $this->assertRejected(fn () => $engine->stage($package));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_legacy_mapping_starts_with_a_read_only_preview_and_preserves_product_fields(): void
    {
        $product = Product::factory()->create(['product_category_id' => \App\Models\ProductCategory::factory()->create([
            'slug' => 'dieu-hoa-am-tran-cassette',
        ])->id]);
        $before = $product->fresh()->getRawOriginal();
        $mapping = app(HvacLegacyMapping::class);
        $this->assertSame(1, $mapping->run($this->catalogue, false)['dieu-hoa-am-tran-cassette']);
        $this->assertNull($this->catalogue->taxonomy($product));
        $mapping->run($this->catalogue, true);
        $this->assertSame('CANDIDATE', $this->catalogue->taxonomy($product)->status);
        $this->assertNull($this->catalogue->verifiedTaxonomy($product));
        $this->assertSame($before, $product->fresh()->getRawOriginal());
    }

    public function test_filament_operator_can_stage_taxonomy_but_review_is_a_separate_permission(): void
    {
        $operator = User::factory()->create(['is_active' => true]);
        $operator->givePermissionTo(Permission::findOrCreate('product.view'), Permission::findOrCreate('product.edit'));
        $this->actingAs($operator);
        $product = Product::factory()->create();

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertActionVisible('hvac_classification')
            ->assertActionHidden('hvac_verify_document')
            ->callAction('hvac_classification', data: [
                'product_family' => 'air_purification', 'product_kind' => 'equipment',
                'component_role' => 'purifier', 'system_family' => 'air_purifier', 'sell_mode' => 'individual', 'market_region' => 'VN',
            ])->assertHasNoActionErrors();

        $this->assertDatabaseHas('hvac_product_taxonomies', [
            'product_id' => $product->id, 'status' => 'CANDIDATE', 'component_role' => 'purifier',
        ]);
    }

    public function test_bundle_builder_is_available_without_taxonomy_and_saves_a_candidate_without_mutating_product(): void
    {
        $operator = User::factory()->create(['is_active' => true]);
        $operator->givePermissionTo(Permission::findOrCreate('product.view'), Permission::findOrCreate('product.edit'));
        $this->actingAs($operator);
        $product = Product::factory()->create(['brand_id' => $this->brand->id, 'sku' => 'BUILDER-ROOT']);
        $outdoor = Product::factory()->create(['brand_id' => $this->brand->id, 'sku' => 'BUILDER-OUTDOOR']);
        $before = $product->fresh()->getRawOriginal();

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertActionVisible('hvac_edit_bundle')
            ->assertActionVisible('hvac_quick_component')
            ->callAction('hvac_edit_bundle', data: [
                'machine_type' => 'cassette', 'sell_mode' => 'complete_set', 'component_role' => 'indoor',
                'code' => 'builder-root-set', 'pricing_mode' => 'QUOTE_ONLY',
                'main_product_id' => $product->id, 'retailer_created' => false,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
                    ['product_id' => $outdoor->id, 'quantity' => 1, 'requiredness' => 'INCLUDED'],
                ],
            ])->assertHasNoActionErrors();

        $this->assertSame($before, $product->fresh()->getRawOriginal());
        $this->assertDatabaseHas('hvac_product_taxonomies', [
            'product_id' => $product->id, 'status' => 'CANDIDATE', 'form_factor' => 'cassette',
        ]);
        $this->assertDatabaseHas('hvac_bundles', [
            'product_id' => $product->id, 'verification_status' => 'CANDIDATE', 'pricing_mode' => 'QUOTE_ONLY',
        ]);
        $this->assertSame('CANDIDATE', app(HvacOffers::class)->availability($product)['verification_status']);
    }

    private function item(string $model, array $overrides = [], array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes + [
            'brand_id' => $this->brand->id, 'sku' => $model, 'model_code' => $model, 'is_active' => true,
        ]);
        $taxonomy = HvacTaxonomy::normalize($overrides + [
            'product_family' => 'air_conditioning', 'product_kind' => 'component',
            'component_role' => 'indoor', 'sell_mode' => 'individual', 'market_region' => 'VN',
        ]);
        $this->catalogue->classify($product, $taxonomy, $this->verified('taxonomy', $taxonomy, $product));

        return $product;
    }

    private function accessory(string $model, string $role, array $attributes = []): Product
    {
        return $this->item($model, ['product_family' => 'accessory', 'component_role' => $role], $attributes);
    }

    private function attribute(Product $product, string $key, mixed $value): void
    {
        $this->catalogue->putAttribute($key, $value, $this->verified('attribute:'.$key, $value, $product), $product);
    }

    private function relation(Product $subject, Product $related, string $type, string $requiredness): int
    {
        $value = HvacCatalogue::compatibilityValue($requiredness, null);
        $fact = $this->verified('relation:'.$type, $value, $subject, null, $related);
        $this->catalogue->recordCompatibility($subject, $related, $type, $requiredness, $fact);

        return $fact;
    }

    private function verified(string $claim, mixed $value, ?Product $product = null, ?int $systemId = null, ?Product $related = null): int
    {
        $id = $this->evidence->registerFact($this->document, $claim, $value, 'p. 12 / T1', 'Synthetic test fixture only.', $product, $systemId, $related);
        $this->evidence->verifyFact($id, $this->reviewer);

        return $id;
    }

    private function document(string $market): int
    {
        return $this->evidence->registerDocument([
            'brand_id' => $this->brand->id, 'document' => 'Synthetic fixture document',
            'document_type' => 'catalogue', 'official_url' => 'https://example.test/fixture.pdf', 'market_region' => $market,
            'revision' => 'Fixture r1', 'retrieved_at' => now()->subDay()->toDateTimeString(), 'sha256' => str_repeat('a', 64),
        ]);
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected evidence or input to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }
}
