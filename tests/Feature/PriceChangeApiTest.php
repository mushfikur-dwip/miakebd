<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\PriceChange;
use App\Models\PriceChangeItem;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\User;
use App\Services\PriceChangeService;
use App\Support\BrandMetaResolver;
use App\Support\CategoryMetaResolver;
use App\Support\OrderPriceGuard;
use App\Support\ProductMetaResolver;
use App\Support\SpecialPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MakesShopFixtures;
use Tests\TestCase;

/**
 * The one-click price change (2026-11-16): "price of all item can increase in
 * one click and also can decrease one click".
 *
 * One click moves every price in the shop, so it previews before it writes,
 * keeps what every product cost before, and can put every price back exactly.
 */
class PriceChangeApiTest extends TestCase
{
    use RefreshDatabase;
    use MakesShopFixtures;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeRoles(['price-sheet', 'products']);
        $this->owner = $this->makeUser(EnumRole::MANAGER, ['price-sheet']);
        Sanctum::actingAs($this->owner);
    }

    private function form(array $changes = []): array
    {
        return $changes + [
            'direction' => 'increase', 'mode' => 'percent', 'amount' => 10, 'round_to' => 1,
            'scope' => 'all', 'move_special' => false,
        ];
    }

    private function preview(array $changes = [])
    {
        return $this->getJson('/api/admin/price-sheet/change/preview?' . http_build_query($this->form($changes)));
    }

    private function change(array $changes = [])
    {
        return $this->postJson('/api/admin/price-sheet/change', $this->form($changes));
    }

    private function undo(int $id)
    {
        return $this->postJson('/api/admin/price-sheet/change/' . $id . '/undo');
    }

    private function typed(Product $product, float $special): Product
    {
        SpecialPrice::put($product, $special);
        $product->save();

        return $product->fresh();
    }

    private function sized(Product $product, array $prices): Product
    {
        $attribute = ProductAttribute::create(['name' => 'Size']);

        foreach ($prices as $option => $price) {
            ProductVariation::create([
                'product_id' => $product->id, 'product_attribute_id' => $attribute->id,
                'product_attribute_option_id' => ProductAttributeOption::create(
                    ['product_attribute_id' => $attribute->id, 'name' => $option]
                )->id,
                'price' => $price, 'sku' => $product->sku . '-' . $option,
            ]);
        }

        $product->update(['variation_price' => min($prices)]);

        return $product->fresh();
    }

    // ------------------------------------------------------------- who may

    public function test_a_customer_cannot_change_prices(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        Sanctum::actingAs($this->makeUser(EnumRole::CUSTOMER));

        $this->change()->assertStatus(403);

        $this->assertSame('550.000000', $product->fresh()->selling_price);
    }

    public function test_staff_without_the_permission_cannot_preview_change_list_or_undo(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $id      = $this->change()->assertSuccessful()->json('data.id');
        Sanctum::actingAs($this->makeUser(EnumRole::MANAGER, ['products']));

        $this->preview()->assertStatus(403);
        $this->change()->assertStatus(403);
        $this->getJson('/api/admin/price-sheet/change')->assertStatus(403);
        $this->undo($id)->assertStatus(403);

        $this->assertSame('605.000000', $product->fresh()->selling_price);
    }

    // ------------------------------------------------------------- the preview

    public function test_a_preview_counts_and_shows_examples_without_writing_anything(): void
    {
        $this->makeProduct('Aloe Gel', 550, ['buying_price' => 400]);
        $this->makeProduct('Banana Cream', 1200);
        $this->makeProduct('No Price Yet', 0);

        $preview = $this->preview()->assertOk()->json('data');

        $this->assertSame(2, $preview['changed']);
        $this->assertSame(0, $preview['unchanged']);
        $this->assertSame(1, $preview['skipped']);
        $this->assertSame('Aloe Gel', $preview['samples'][0]['name']);
        $this->assertSame(550.0, (float) $preview['samples'][0]['before']);
        $this->assertSame(605.0, (float) $preview['samples'][0]['after']);

        $this->assertSame(['550.000000', '1200.000000', '0.000000'], Product::orderBy('id')->pluck('selling_price')->all());
        $this->assertSame(0, PriceChange::count());
    }

    public function test_a_preview_warns_about_prices_that_would_fall_below_cost(): void
    {
        $this->makeProduct('Thin Margin', 500, ['buying_price' => 480]);
        $this->makeProduct('Fat Margin', 500, ['buying_price' => 200]);

        $this->assertSame(1, $this->preview(['direction' => 'decrease'])->assertOk()->json('data.below_cost'));
    }

    // ------------------------------------------------------------- the change

    public function test_one_click_raises_every_price_by_a_percent(): void
    {
        $aloe    = $this->makeProduct('Aloe Gel', 550, ['buying_price' => 400]);
        $banana  = $this->makeProduct('Banana Cream', 1200);
        $deleted = $this->makeProduct('Gone', 300);
        $deleted->delete();

        $response = $this->change()->assertSuccessful();

        $this->assertSame(2, $response->json('data.changed'));
        $this->assertSame('605.000000', $aloe->fresh()->selling_price);
        $this->assertSame('605.000000', $aloe->fresh()->variation_price, 'the price the storefront sorts by moves with it');
        $this->assertSame('400.000000', $aloe->fresh()->buying_price, 'what the shop paid is never touched');
        $this->assertSame('1320.000000', $banana->fresh()->selling_price);
        $this->assertSame('300.000000', Product::withTrashed()->find($deleted->id)->selling_price);

        $change = PriceChange::firstOrFail();
        $this->assertSame(['increase', 'percent', 'all'], [$change->direction, $change->mode, $change->scope]);
        $this->assertSame($this->owner->id, $change->user_id);
        $this->assertSame(2, PriceChangeItem::where('price_change_id', $change->id)->count());
    }

    public function test_one_click_lowers_every_price_by_a_fixed_amount_and_skips_what_would_reach_zero(): void
    {
        $aloe  = $this->makeProduct('Aloe Gel', 550);
        $cheap = $this->makeProduct('Hair Clip', 40);

        $response = $this->change(['direction' => 'decrease', 'mode' => 'fixed', 'amount' => 50])->assertSuccessful();

        $this->assertSame(1, $response->json('data.changed'));
        $this->assertSame(1, $response->json('data.skipped'));
        $this->assertSame('500.000000', $aloe->fresh()->selling_price);
        $this->assertSame('40.000000', $cheap->fresh()->selling_price);
    }

    public function test_prices_can_be_rounded_to_five_taka(): void
    {
        $product = $this->makeProduct('Aloe Gel', 333);

        $this->change(['amount' => 7, 'round_to' => 5])->assertSuccessful();

        $this->assertSame('355.000000', $product->fresh()->selling_price);
    }

    public function test_a_category_changes_with_its_sub_categories_and_nothing_else(): void
    {
        $skin = $this->makeCategory('Skin Care');
        $wash = $this->makeCategory('Face Wash', $skin);
        $hair = $this->makeCategory('Hair Care');
        $a = $this->makeProduct('Aloe Gel', 500, ['product_category_id' => $skin->id]);
        $b = $this->makeProduct('Foam Wash', 300, ['product_category_id' => $wash->id]);
        $c = $this->makeProduct('Hair Oil', 200, ['product_category_id' => $hair->id]);

        $response = $this->change(['scope' => 'category', 'scope_id' => $skin->id])->assertSuccessful();

        $this->assertSame('Skin Care', $response->json('data.scope_name'));
        $this->assertSame(['550.000000', '330.000000', '200.000000'], [
            $a->fresh()->selling_price, $b->fresh()->selling_price, $c->fresh()->selling_price,
        ]);
    }

    public function test_a_brand_changes_alone(): void
    {
        $cosrx = $this->makeBrand('Cosrx');
        $dove  = $this->makeBrand('Dove');
        $a = $this->makeProduct('Snail Essence', 1500, ['product_brand_id' => $cosrx->id]);
        $b = $this->makeProduct('Dove Soap', 90, ['product_brand_id' => $dove->id]);

        $this->change(['scope' => 'brand', 'scope_id' => $cosrx->id])->assertSuccessful();

        $this->assertSame(['1650.000000', '90.000000'], [$a->fresh()->selling_price, $b->fresh()->selling_price]);
    }

    public function test_a_campaigns_prices_are_never_touched(): void
    {
        $product  = $this->makeProduct('Aloe Gel', 550);
        $campaign = Campaign::create([
            'name' => 'Eid', 'slug' => 'eid', 'type' => 1, 'status' => Status::ACTIVE,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(3),
        ]);
        CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => $product->id, 'special_price' => 450]);

        $this->change(['move_special' => true])->assertSuccessful();

        $this->assertSame(450.0, (float) CampaignProduct::first()->special_price);
    }

    public function test_variations_change_and_the_product_is_sorted_by_the_lowest(): void
    {
        $product = $this->sized($this->makeProduct('Serum', 500), ['30ml' => 300, '50ml' => 500]);

        $id = $this->change()->assertSuccessful()->json('data.id');

        $this->assertSame(['330.000000', '550.000000'], ProductVariation::orderBy('id')->pluck('price')->all());
        $this->assertSame('330.000000', $product->fresh()->variation_price);
        $this->assertSame('550.000000', $product->fresh()->selling_price);

        $this->undo($id)->assertSuccessful();

        $this->assertSame(['300.000000', '500.000000'], ProductVariation::orderBy('id')->pluck('price')->all());
        $this->assertSame('300.000000', $product->fresh()->variation_price);
        $this->assertSame('500.000000', $product->fresh()->selling_price);
    }

    public function test_a_change_that_would_change_nothing_is_refused_and_not_recorded(): void
    {
        $this->makeProduct('Aloe Gel', 550);

        $this->change(['amount' => 0.01])->assertStatus(422);

        $this->assertSame(0, PriceChange::count());
    }

    public function test_the_storefront_stops_serving_the_old_prices_at_once(): void
    {
        $this->makeProduct('Aloe Gel', 550);
        $before = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->change()->assertSuccessful();

        $this->assertGreaterThan($before, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1));
    }

    /**
     * Each product page's price for Google (meta tags, structured data) is
     * remembered for half an hour per product. After a change to every price
     * in the shop, none of them may go on saying the old one.
     */
    public function test_the_price_google_reads_on_each_product_page_follows_at_once(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $this->assertSame('550.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);

        $id = $this->change()->assertSuccessful()->json('data.id');
        $this->assertSame('605.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);

        $this->undo($id)->assertSuccessful();
        $this->assertSame('550.00', ProductMetaResolver::forSlug($product->slug)['price'] ?? null);
    }

    /**
     * Category and brand pages remember their "from - to" price line and
     * their structured-data prices for half an hour. After every price in
     * the shop has moved they must not go on quoting the old ones.
     */
    public function test_category_and_brand_pages_stop_quoting_the_old_prices_at_once(): void
    {
        $skin  = $this->makeCategory('Skin Care');
        $cosrx = $this->makeBrand('Cosrx');
        $this->makeProduct('Snail Essence', 1000, ['product_category_id' => $skin->id, 'product_brand_id' => $cosrx->id]);

        $category = CategoryMetaResolver::forSlug('skin-care');
        $brand    = BrandMetaResolver::forSlug('cosrx');
        $this->assertNotNull($category, 'the category page is remembered');
        $this->assertNotNull($brand, 'the brand page is remembered');

        $id = $this->change()->assertSuccessful()->json('data.id');

        $this->assertNotSame($category['price_range'], CategoryMetaResolver::forSlug('skin-care')['price_range']);
        $this->assertNotSame($brand['price_range'], BrandMetaResolver::forSlug('cosrx')['price_range']);

        $this->undo($id)->assertSuccessful();

        $this->assertSame($category['price_range'], CategoryMetaResolver::forSlug('skin-care')['price_range']);
        $this->assertSame($brand['price_range'], BrandMetaResolver::forSlug('cosrx')['price_range']);
    }

    public function test_a_preview_does_not_empty_the_storefronts_cache(): void
    {
        $this->makeProduct('Aloe Gel', 550);
        $before = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->preview()->assertOk();

        $this->assertSame($before, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1));
    }

    // ------------------------------------------------------------- special prices

    public function test_a_typed_special_price_stays_and_its_percent_is_worked_out_again(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);

        $this->assertSame(['kept' => 1, 'moved' => 0, 'dropped' => 0], $this->preview()->json('data.specials'));
        $this->change()->assertSuccessful();

        $product = $product->fresh();
        $this->assertSame('605.000000', $product->selling_price);
        $this->assertSame('499.000000', $product->special_price);
        $this->assertSame(SpecialPrice::percent(605, 499), (float) $product->discount);
        $this->assertEqualsWithDelta(499, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_a_typed_special_price_that_is_no_longer_below_the_new_price_is_dropped(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);

        $this->assertSame(1, $this->preview(['direction' => 'decrease'])->json('data.specials.dropped'));
        $this->change(['direction' => 'decrease'])->assertSuccessful();

        $product = $product->fresh();
        $this->assertSame('495.000000', $product->selling_price);
        $this->assertNull($product->special_price);
        $this->assertSame('0.000000', $product->discount);
        $this->assertNull($product->offer_end_date);
        $this->assertEqualsWithDelta(495, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_special_prices_move_too_when_that_is_asked_for(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 1000), 800);

        $this->assertSame(1, $this->preview(['move_special' => true])->json('data.specials.moved'));
        $this->change(['move_special' => true])->assertSuccessful();

        $product = $product->fresh();
        $this->assertSame('1100.000000', $product->selling_price);
        $this->assertSame('880.000000', $product->special_price);
        $this->assertEqualsWithDelta(880, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_a_percent_offer_keeps_its_percent(): void
    {
        $product = $this->makeProduct('Zinc Soap', 1000, [
            'discount' => 20, 'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);

        $this->change()->assertSuccessful();

        $product = $product->fresh();
        $this->assertSame('20.000000', $product->discount);
        $this->assertNull($product->special_price);
        $this->assertEqualsWithDelta(880, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    // ------------------------------------------------------------- history and undo

    public function test_the_history_lists_the_newest_change_first_and_only_it_can_be_undone(): void
    {
        $this->makeProduct('Aloe Gel', 550);
        $first  = $this->change()->assertSuccessful()->json('data.id');
        $second = $this->change(['direction' => 'decrease', 'mode' => 'fixed', 'amount' => 5])->assertSuccessful()->json('data.id');

        $history = $this->getJson('/api/admin/price-sheet/change')->assertOk()->json('data');

        $this->assertSame([$second, $first], array_column($history, 'id'));
        $this->assertSame([true, false], array_column($history, 'can_undo'));
        $this->assertSame($this->owner->name, $history[0]['by']);
        $this->assertFalse($history[0]['undone']);
    }

    public function test_undo_puts_every_price_back_exactly(): void
    {
        $aloe   = $this->makeProduct('Aloe Gel', 333);
        $banana = $this->typed($this->makeProduct('Banana Cream', 1200), 999);
        $id     = $this->change(['amount' => 7, 'round_to' => 5])->assertSuccessful()->json('data.id');
        $this->assertSame('355.000000', $aloe->fresh()->selling_price);

        $response = $this->undo($id)->assertSuccessful();

        $this->assertTrue($response->json('data.undone'));
        $this->assertSame(2, $response->json('data.restored'));
        $this->assertSame(0, $response->json('data.left_alone'));
        $this->assertSame('333.000000', $aloe->fresh()->selling_price);
        $this->assertSame('333.000000', $aloe->fresh()->variation_price);
        $banana = $banana->fresh();
        $this->assertSame('1200.000000', $banana->selling_price);
        $this->assertSame('999.000000', $banana->special_price);
        $this->assertSame(SpecialPrice::percent(1200, 999), (float) $banana->discount);

        $change = PriceChange::findOrFail($id);
        $this->assertNotNull($change->undone_at);
        $this->assertSame($this->owner->id, $change->undone_by);
    }

    public function test_undo_brings_back_a_special_price_the_change_dropped(): void
    {
        $product = $this->typed($this->makeProduct('Aloe Gel', 550), 499);
        $id      = $this->change(['direction' => 'decrease'])->assertSuccessful()->json('data.id');
        $this->assertNull($product->fresh()->special_price);

        $this->undo($id)->assertSuccessful();

        $product = $product->fresh();
        $this->assertSame('550.000000', $product->selling_price);
        $this->assertSame('499.000000', $product->special_price);
        $this->assertEqualsWithDelta(499, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_undo_leaves_alone_a_product_whose_price_was_edited_since(): void
    {
        $aloe   = $this->makeProduct('Aloe Gel', 550);
        $banana = $this->makeProduct('Banana Cream', 1200);
        $id     = $this->change()->assertSuccessful()->json('data.id');

        $banana->fresh()->update(['selling_price' => 1500]);

        $response = $this->undo($id)->assertSuccessful();

        $this->assertSame(1, $response->json('data.restored'));
        $this->assertSame(1, $response->json('data.left_alone'));
        $this->assertSame('550.000000', $aloe->fresh()->selling_price);
        $this->assertSame('1500.000000', $banana->fresh()->selling_price);
    }

    public function test_undo_keeps_a_special_price_typed_after_the_change(): void
    {
        $stays = $this->makeProduct('Aloe Gel', 550);
        $drops = $this->makeProduct('Banana Cream', 550);
        $id    = $this->change()->assertSuccessful()->json('data.id');

        // Typed against the raised price of 605.
        $this->typed($stays->fresh(), 500);
        $this->typed($drops->fresh(), 580);

        $this->assertSame(2, $this->undo($id)->assertSuccessful()->json('data.restored'));

        $stays = $stays->fresh();
        $this->assertSame('550.000000', $stays->selling_price);
        $this->assertSame('500.000000', $stays->special_price);
        $this->assertEqualsWithDelta(500, OrderPriceGuard::cataloguePrice($stays, 0), 0.0005);

        // 580 is not below the restored 550: it must not be charged.
        $drops = $drops->fresh();
        $this->assertSame('550.000000', $drops->selling_price);
        $this->assertNull($drops->special_price);
        $this->assertEqualsWithDelta(550, OrderPriceGuard::cataloguePrice($drops, 0), 0.0005);
    }

    public function test_a_change_cannot_be_undone_twice(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $id      = $this->change()->assertSuccessful()->json('data.id');
        $this->undo($id)->assertSuccessful();

        $this->undo($id)->assertStatus(422);

        $this->assertSame('550.000000', $product->fresh()->selling_price);
    }

    /**
     * Two clicks on Undo: the second request read the change before the
     * first one finished. It must be told the change is already undone, and
     * must not write its own "0 put back" over the first one's figures.
     */
    public function test_a_second_undo_that_read_the_change_before_the_first_finished_is_refused(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $id      = $this->change()->assertSuccessful()->json('data.id');
        $stale   = PriceChange::findOrFail($id);
        $service = app(PriceChangeService::class);

        $service->undo(PriceChange::findOrFail($id), $this->owner);

        try {
            $service->undo($stale, $this->owner);
            $this->fail('The second undo went through.');
        } catch (\Exception $exception) {
            $this->assertSame('This price change was already undone.', $exception->getMessage());
        }

        $this->assertSame(1, PriceChange::findOrFail($id)->restored);
        $this->assertSame('550.000000', $product->fresh()->selling_price);
    }

    public function test_an_older_change_waits_until_the_newer_one_is_undone(): void
    {
        $product = $this->makeProduct('Aloe Gel', 500);
        $first   = $this->change()->assertSuccessful()->json('data.id');
        $second  = $this->change()->assertSuccessful()->json('data.id');
        $this->assertSame('605.000000', $product->fresh()->selling_price);

        $this->undo($first)->assertStatus(422);
        $this->assertSame('605.000000', $product->fresh()->selling_price);

        $this->undo($second)->assertSuccessful();
        $this->undo($first)->assertSuccessful();
        $this->assertSame('500.000000', $product->fresh()->selling_price);
    }

    public function test_a_second_change_is_refused_while_one_is_being_written(): void
    {
        $product = $this->makeProduct('Aloe Gel', 550);
        $lock    = Cache::lock('price-change', 60);
        $this->assertTrue($lock->get());

        try {
            $this->change()->assertStatus(422);
        } finally {
            $lock->release();
        }

        $this->assertSame('550.000000', $product->fresh()->selling_price);
        $this->assertSame(0, PriceChange::count());
    }

    // ------------------------------------------------------------- the form

    public function test_an_amount_must_be_above_zero(): void
    {
        $this->change(['amount' => 0])->assertStatus(422);
    }

    public function test_prices_cannot_be_cut_by_more_than_ninety_percent(): void
    {
        $this->change(['direction' => 'decrease', 'amount' => 95])->assertStatus(422);
        $this->preview(['direction' => 'decrease', 'amount' => 95])->assertStatus(422);
    }

    public function test_a_category_or_brand_change_must_name_one_that_exists(): void
    {
        $this->change(['scope' => 'category'])->assertStatus(422);
        $this->change(['scope' => 'category', 'scope_id' => 424242])->assertStatus(422);
        $this->change(['scope' => 'brand', 'scope_id' => 424242])->assertStatus(422);
    }

    public function test_rounding_is_to_one_five_or_ten_taka_only(): void
    {
        $this->change(['round_to' => 3])->assertStatus(422);
    }
}
