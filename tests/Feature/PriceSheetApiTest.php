<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\User;
use App\Support\OrderPriceGuard;
use App\Support\ProductMetaResolver;
use App\Support\SpecialPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MakesShopFixtures;
use Tests\TestCase;

/**
 * The Price Sheet (2026-11-16): every product with one special price box.
 *
 * The owner asked for "a box with product name, put the price there and it
 * works", for the whole shop or for one campaign. The page saves a box the
 * moment it is left, so the API takes rows and answers row by row: one bad
 * price must not cost the good ones typed beside it.
 */
class PriceSheetApiTest extends TestCase
{
    use RefreshDatabase;
    use MakesShopFixtures;

    private User $owner;
    private User $campaignOwner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeRoles(['price-sheet', 'campaigns_edit', 'products']);

        $this->owner         = $this->makeUser(EnumRole::MANAGER, ['price-sheet']);
        $this->campaignOwner = $this->makeUser(EnumRole::MANAGER, ['price-sheet', 'campaigns_edit']);
    }

    private function typed(Product $product, float $special): Product
    {
        SpecialPrice::put($product, $special);
        $product->save();

        return $product->fresh();
    }

    private function campaign(string $name = 'Eid Sale'): Campaign
    {
        return Campaign::create([
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'type' => 1, 'status' => Status::ACTIVE,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(3),
        ]);
    }

    private function rows(string $query = ''): array
    {
        return $this->getJson('/api/admin/price-sheet?paginate=1&per_page=50' . $query)->assertOk()->json('data');
    }

    private function save(array $rows, ?int $campaignId = null)
    {
        return $this->postJson('/api/admin/price-sheet/special', array_filter([
            'campaign_id' => $campaignId,
            'rows'        => $rows,
        ], fn ($value) => $value !== null));
    }

    /** The row the save answered for one product. */
    private function answer($response, Product $product): array
    {
        return collect($response->json('data.rows'))->firstWhere('product_id', $product->id);
    }

    // ------------------------------------------------------------- who may

    public function test_a_customer_cannot_open_or_write_the_sheet(): void
    {
        Sanctum::actingAs($this->makeUser(EnumRole::CUSTOMER));

        $this->getJson('/api/admin/price-sheet')->assertStatus(403);
    }

    public function test_staff_without_the_permission_cannot_write_a_price(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        Sanctum::actingAs($this->makeUser(EnumRole::MANAGER, ['products']));

        $this->save([['product_id' => $product->id, 'special_price' => 499]])->assertStatus(403);

        $this->assertNull($product->fresh()->special_price);
    }

    // ------------------------------------------------------------- the list

    public function test_the_sheet_lists_every_product_by_name_with_its_regular_and_special_price(): void
    {
        $this->makeProduct('Zinc Soap', 90, [
            'discount' => 20, 'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);
        $this->makeProduct('Banana Cream', 1200);
        $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/admin/price-sheet?paginate=1&per_page=50')->assertOk();
        $rows     = $response->json('data');

        $this->assertSame(['Aloe Gel', 'Banana Cream', 'Zinc Soap'], array_column($rows, 'name'));
        $this->assertSame(3, $response->json('meta.total'));

        // A typed price: the amount itself, with no end.
        $this->assertSame(550.0, (float) $rows[0]['price']);
        $this->assertSame(499.0, (float) $rows[0]['special_price']);
        $this->assertTrue($rows[0]['offer']['typed']);
        $this->assertTrue($rows[0]['offer']['running']);
        $this->assertNull($rows[0]['offer']['ends']);
        $this->assertFalse($rows[0]['has_variations']);

        // No offer: an empty box.
        $this->assertSame('', $rows[1]['special_price']);
        $this->assertNull($rows[1]['offer']);

        // A percent offer from the product page: the price it comes to.
        $this->assertSame(72.0, (float) $rows[2]['special_price']);
        $this->assertFalse($rows[2]['offer']['typed']);
        $this->assertSame(20.0, (float) $rows[2]['offer']['percent']);
        $this->assertNotNull($rows[2]['offer']['ends']);
    }

    public function test_an_offer_that_has_ended_shows_an_empty_box(): void
    {
        $this->makeProduct('Old Offer', 500, [
            'discount' => 20, 'offer_start_date' => now()->subDays(9)->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->subDays(2)->format('Y-m-d H:i:s'),
        ]);
        Sanctum::actingAs($this->owner);

        $row = $this->rows()[0];

        $this->assertSame('', $row['special_price']);
        $this->assertNull($row['offer']);
    }

    public function test_an_offer_that_has_not_started_yet_is_shown_as_waiting(): void
    {
        $this->makeProduct('Next Week', 500, [
            'discount' => 10, 'offer_start_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(9)->format('Y-m-d H:i:s'),
        ]);
        Sanctum::actingAs($this->owner);

        $row = $this->rows()[0];

        $this->assertSame(450.0, (float) $row['special_price']);
        $this->assertFalse($row['offer']['running']);
    }

    public function test_search_finds_a_product_by_its_name_or_its_sku(): void
    {
        $aloe = $this->makeProduct('Aloe Gel', 550);
        $this->makeProduct('Banana Cream', 1200);
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Aloe Gel'], array_column($this->rows('&search=aloe'), 'name'));
        $this->assertSame(['Aloe Gel'], array_column($this->rows('&search=' . $aloe->sku), 'name'));
        $this->assertSame([], $this->rows('&search=nothing-like-this'));
    }

    public function test_a_category_lists_its_sub_categories_too(): void
    {
        $skin = $this->makeCategory('Skin Care');
        $wash = $this->makeCategory('Face Wash', $skin);
        $hair = $this->makeCategory('Hair Care');
        $this->makeProduct('Aloe Gel', 550, ['product_category_id' => $skin->id]);
        $this->makeProduct('Foam Wash', 300, ['product_category_id' => $wash->id]);
        $this->makeProduct('Hair Oil', 200, ['product_category_id' => $hair->id]);
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Aloe Gel', 'Foam Wash'], array_column($this->rows('&product_category_id=' . $skin->id), 'name'));
        $this->assertSame(['Foam Wash'], array_column($this->rows('&product_category_id=' . $wash->id), 'name'));
    }

    public function test_a_brand_lists_only_its_own_products(): void
    {
        $cosrx = $this->makeBrand('Cosrx');
        $dove  = $this->makeBrand('Dove');
        $this->makeProduct('Snail Essence', 1500, ['product_brand_id' => $cosrx->id]);
        $this->makeProduct('Dove Soap', 90, ['product_brand_id' => $dove->id]);
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Snail Essence'], array_column($this->rows('&product_brand_id=' . $cosrx->id), 'name'));
    }

    public function test_only_special_lists_the_products_with_a_price_in_force(): void
    {
        $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        $this->makeProduct('Banana Cream', 1200);
        $this->makeProduct('Old Offer', 500, [
            'discount' => 20, 'offer_start_date' => now()->subDays(9)->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->subDays(2)->format('Y-m-d H:i:s'),
        ]);
        $this->makeProduct('Zinc Soap', 90, [
            'discount' => 20, 'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Aloe Gel', 'Zinc Soap'], array_column($this->rows('&only_special=1'), 'name'));
    }

    public function test_a_deleted_product_is_not_on_the_sheet(): void
    {
        $this->makeProduct('Aloe Gel', 550);
        $this->makeProduct('Gone', 100)->delete();
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Aloe Gel'], array_column($this->rows(), 'name'));
    }

    // ------------------------------------------------------------- the whole shop's box

    public function test_typing_a_price_saves_it_and_checkout_charges_it(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        Sanctum::actingAs($this->owner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => '499']])->assertOk();

        $this->assertSame(1, $response->json('data.saved'));
        $this->assertSame(0, $response->json('data.failed'));
        $answer = $this->answer($response, $product);
        $this->assertSame('saved', $answer['status']);
        $this->assertSame(499.0, (float) $answer['special_price']);
        $this->assertTrue($answer['offer']['typed']);

        $product = $product->fresh();
        $this->assertSame('499.000000', $product->special_price);
        $this->assertSame('550.000000', $product->selling_price, 'the regular price is not touched');
        $this->assertEqualsWithDelta(499, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    /**
     * The product page's own price - its meta tags and structured data, which
     * is what Google reads - is remembered for half an hour per product
     * (ProductMetaResolver). A typed price must not wait that long.
     */
    public function test_the_price_google_reads_on_the_product_page_follows_at_once(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $this->assertSame('550.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);
        Sanctum::actingAs($this->owner);

        $this->save([['product_id' => $product->id, 'special_price' => 499]])->assertOk();
        $this->assertSame('499.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);

        $this->save([['product_id' => $product->id, 'special_price' => '']])->assertOk();
        $this->assertSame('550.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);
    }

    public function test_a_price_can_be_typed_again(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        Sanctum::actingAs($this->owner);

        $this->save([['product_id' => $product->id, 'special_price' => 450]])->assertOk();

        $this->assertSame('450.000000', $product->fresh()->special_price);
        $this->assertEqualsWithDelta(450, OrderPriceGuard::cataloguePrice($product->fresh(), 0), 0.0005);
    }

    public function test_an_emptied_box_ends_the_special_price(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        Sanctum::actingAs($this->owner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => '']])->assertOk();

        $this->assertSame(1, $response->json('data.cleared'));
        $this->assertSame('cleared', $this->answer($response, $product)['status']);
        $this->assertSame('', $this->answer($response, $product)['special_price']);
        $product = $product->fresh();
        $this->assertNull($product->special_price);
        $this->assertEqualsWithDelta(550, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_an_emptied_box_also_ends_a_percent_offer(): void
    {
        $product = $this->makeProduct('Zinc Soap', 90, [
            'discount' => 20, 'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);
        Sanctum::actingAs($this->owner);

        $this->save([['product_id' => $product->id, 'special_price' => null]])->assertOk();

        $this->assertSame('0.000000', $product->fresh()->discount);
        $this->assertNull($product->fresh()->offer_end_date);
    }

    public function test_an_empty_box_on_a_product_without_an_offer_changes_nothing(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        DB::table('products')->where('id', $product->id)->update(['updated_at' => '2026-01-01 00:00:00']);
        Sanctum::actingAs($this->owner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => '']])->assertOk();

        $this->assertSame('unchanged', $this->answer($response, $product)['status']);
        $this->assertSame('2026-01-01 00:00:00', DB::table('products')->where('id', $product->id)->value('updated_at'));
    }

    public function test_a_bad_price_is_refused_and_the_good_ones_beside_it_are_still_saved(): void
    {
        $same    = $this->makeProduct('Same As Regular', 550);
        $above   = $this->makeProduct('Above Regular', 550);
        $words   = $this->makeProduct('Words', 550);
        $zero    = $this->makeProduct('Zero', 550);
        $minus   = $this->makeProduct('Minus', 550);
        $good    = $this->makeProduct('Good', 550);
        Sanctum::actingAs($this->owner);

        $response = $this->save([
            ['product_id' => $same->id, 'special_price' => 550],
            ['product_id' => $above->id, 'special_price' => 600],
            ['product_id' => $words->id, 'special_price' => 'cheap'],
            ['product_id' => $zero->id, 'special_price' => 0],
            ['product_id' => $minus->id, 'special_price' => -5],
            ['product_id' => 999999, 'special_price' => 100],
            ['product_id' => $good->id, 'special_price' => 100],
        ])->assertOk();

        $this->assertSame(1, $response->json('data.saved'));
        $this->assertSame(6, $response->json('data.failed'));

        $this->assertSame(['error', 'not_lower'], [$this->answer($response, $same)['status'], $this->answer($response, $same)['reason']]);
        $this->assertSame('not_lower', $this->answer($response, $above)['reason']);
        $this->assertSame('not_a_price', $this->answer($response, $words)['reason']);
        $this->assertSame('not_a_price', $this->answer($response, $zero)['reason']);
        $this->assertSame('not_a_price', $this->answer($response, $minus)['reason']);
        $this->assertSame('not_found', collect($response->json('data.rows'))->firstWhere('product_id', 999999)['reason']);
        $this->assertSame('saved', $this->answer($response, $good)['status']);

        $this->assertSame(1, Product::whereNotNull('special_price')->count());
        $this->assertSame('100.000000', $good->fresh()->special_price);
    }

    public function test_a_refused_price_leaves_the_price_that_was_there(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        Sanctum::actingAs($this->owner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => 700]])->assertOk();

        // The box goes back to what is really in force.
        $this->assertSame(499.0, (float) $this->answer($response, $product)['special_price']);
        $this->assertSame('499.000000', $product->fresh()->special_price);
    }

    public function test_a_product_with_variations_takes_no_typed_price_for_the_whole_shop(): void
    {
        $product   = $this->makeProduct('Serum', 500);
        $attribute = ProductAttribute::create(['name' => 'Size']);
        ProductVariation::create([
            'product_id' => $product->id, 'product_attribute_id' => $attribute->id,
            'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $attribute->id, 'name' => '30ml'])->id,
            'price' => 300, 'sku' => 'SERUM-30',
        ]);
        Sanctum::actingAs($this->owner);

        $this->assertTrue($this->rows()[0]['has_variations']);

        $response = $this->save([['product_id' => $product->id, 'special_price' => 250]])->assertOk();

        $this->assertSame('variations', $this->answer($response, $product)['reason']);
        $this->assertNull($product->fresh()->special_price);
    }

    public function test_a_typed_price_is_kept_to_the_currencys_two_places(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        Sanctum::actingAs($this->owner);

        $this->save([['product_id' => $product->id, 'special_price' => '499.994']])->assertOk();

        $this->assertSame('499.990000', $product->fresh()->special_price);
    }

    public function test_a_deleted_product_cannot_be_priced(): void
    {
        $product = $this->makeProduct('Gone', 550);
        $product->delete();
        Sanctum::actingAs($this->owner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => 100]])->assertOk();

        $this->assertSame('not_found', $this->answer($response, $product)['reason']);
    }

    public function test_a_save_without_rows_is_refused(): void
    {
        Sanctum::actingAs($this->owner);

        $this->save([])->assertStatus(422);
    }

    // ------------------------------------------------------------- one campaign's box

    public function test_choosing_a_campaign_shows_that_campaigns_prices(): void
    {
        $aloe = $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        $this->makeProduct('Banana Cream', 1200);
        $campaign = $this->campaign();
        CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => $aloe->id, 'special_price' => 450]);
        Sanctum::actingAs($this->campaignOwner);

        $rows = $this->rows('&campaign_id=' . $campaign->id);

        $this->assertSame(['Aloe Gel', 'Banana Cream'], array_column($rows, 'name'));
        $this->assertSame(450.0, (float) $rows[0]['special_price'], 'the campaign price, not the shop-wide 499');
        $this->assertNull($rows[0]['offer']);
        $this->assertSame('', $rows[1]['special_price']);

        $this->assertSame(['Aloe Gel'], array_column($this->rows('&only_special=1&campaign_id=' . $campaign->id), 'name'));
    }

    public function test_typing_a_campaign_price_adds_changes_and_removes_the_campaign_product(): void
    {
        $product  = $this->makeProduct('Aloe Gel', 550);
        $campaign = $this->campaign();
        Sanctum::actingAs($this->campaignOwner);

        $response = $this->save([['product_id' => $product->id, 'special_price' => 400]], $campaign->id)->assertOk();
        $this->assertSame('saved', $this->answer($response, $product)['status']);
        $this->assertSame(400.0, (float) CampaignProduct::where('campaign_id', $campaign->id)->where('product_id', $product->id)->value('special_price'));

        $this->save([['product_id' => $product->id, 'special_price' => 380]], $campaign->id)->assertOk();
        $this->assertSame(1, CampaignProduct::count());
        $this->assertSame(380.0, (float) CampaignProduct::first()->special_price);

        $response = $this->save([['product_id' => $product->id, 'special_price' => '']], $campaign->id)->assertOk();
        $this->assertSame('cleared', $this->answer($response, $product)['status']);
        $this->assertSame(0, CampaignProduct::count());

        // The product's own price and offer were never part of it.
        $this->assertNull($product->fresh()->special_price);
        $this->assertSame('0.000000', $product->fresh()->discount);
    }

    public function test_a_campaign_price_may_be_any_price_above_zero(): void
    {
        $above    = $this->makeProduct('Bundle', 550);
        $zero     = $this->makeProduct('Zero', 550);
        $campaign = $this->campaign();
        Sanctum::actingAs($this->campaignOwner);

        $response = $this->save([
            ['product_id' => $above->id, 'special_price' => 700],
            ['product_id' => $zero->id, 'special_price' => 0],
        ], $campaign->id)->assertOk();

        $this->assertSame('saved', $this->answer($response, $above)['status']);
        $this->assertSame('not_a_price', $this->answer($response, $zero)['reason']);
        $this->assertSame(1, CampaignProduct::count());
    }

    public function test_a_campaign_price_needs_the_right_to_edit_campaigns(): void
    {
        $product  = $this->makeProduct('Aloe Gel', 550);
        $campaign = $this->campaign();
        Sanctum::actingAs($this->owner);

        $this->save([['product_id' => $product->id, 'special_price' => 400]], $campaign->id)->assertStatus(403);
        $this->getJson('/api/admin/price-sheet?campaign_id=' . $campaign->id)->assertStatus(403);

        $this->assertSame(0, CampaignProduct::count());
    }

    public function test_an_unknown_campaign_is_refused(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        Sanctum::actingAs($this->campaignOwner);

        $this->save([['product_id' => $product->id, 'special_price' => 400]], 424242)->assertStatus(422);
    }

    // ------------------------------------------------------------- the page's choices

    public function test_the_options_name_the_categories_brands_and_campaigns(): void
    {
        $skin = $this->makeCategory('Skin Care');
        $this->makeCategory('Face Wash', $skin);
        $this->makeBrand('Cosrx');
        $campaign = $this->campaign('Eid Sale');
        Sanctum::actingAs($this->campaignOwner);

        $options = $this->getJson('/api/admin/price-sheet/options')->assertOk()->json('data');

        $this->assertContains('Skin Care', array_column($options['categories'], 'label'));
        $this->assertContains('Skin Care › Face Wash', array_column($options['categories'], 'label'));
        $this->assertContains('Cosrx', array_column($options['brands'], 'name'));
        $this->assertSame([$campaign->id], array_column($options['campaigns'], 'id'));
        $this->assertTrue($options['campaigns'][0]['running']);
    }

    public function test_the_options_hide_campaigns_from_someone_who_may_not_edit_them(): void
    {
        $this->campaign();
        Sanctum::actingAs($this->owner);

        $this->assertSame([], $this->getJson('/api/admin/price-sheet/options')->assertOk()->json('data.campaigns'));
    }
}
