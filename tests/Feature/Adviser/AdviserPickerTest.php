<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\Stock;
use App\Services\Adviser\AdviserPicker;
use App\Support\Fashion;
use App\Support\SpecialPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The adviser's picking rule (2026-12-05): which products the mascot shows
 * for a skin or hair routine, and for "find me one product".
 *
 * It is plain arithmetic over the catalogue - no AI - so it can be pinned
 * product by product: a step holds only its own types, a concern the shopper
 * named outranks a best-seller, a pick stays inside its share of the budget,
 * and nothing out of stock, without a price the shopper can pay, or from the
 * fashion department is ever recommended.
 */
class AdviserPickerTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
    }

    /**
     * A product of one type, on the shelf, with a photo.
     *
     * $with: concerns (list), stock (int), photo (bool), sales (int, extra
     * stock rows - what "most popular" counts), plus any product column.
     */
    private function product(string $type, float $price, array $with = []): Product
    {
        $n        = ++$this->sequence;
        $concerns = $with['concerns'] ?? [];
        $stock    = $with['stock'] ?? 7;
        $photo    = $with['photo'] ?? true;
        $sales    = $with['sales'] ?? 0;
        unset($with['concerns'], $with['stock'], $with['photo'], $with['sales']);

        $product = Product::create($with + [
            'name'                => ucfirst($type) . ' ' . $n,
            'slug'                => $type . '-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'show_stock_out'      => Activity::DISABLE,
            'buying_price'        => 100,
            'selling_price'       => $price,
            'variation_price'     => $price,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->brand->id,
            'seo_type'            => $type,
            'seo_concerns'        => $concerns ? ',' . implode(',', $concerns) . ',' : null,
        ]);

        $this->stockRow($product, $stock + $sales);
        for ($i = 0; $i < $sales; $i++) {
            $this->stockRow($product, -1);
        }

        if ($photo) {
            DB::table('media')->insert([
                'model_type' => $product->getMorphClass(), 'model_id' => $product->id, 'uuid' => (string) Str::uuid(),
                'collection_name' => 'product', 'name' => 'photo', 'file_name' => 'photo.jpg', 'mime_type' => 'image/jpeg',
                'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1000, 'manipulations' => '[]',
                'custom_properties' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
                'order_column' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $product;
    }

    private function stockRow(Product $product, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function picker(): AdviserPicker
    {
        return app(AdviserPicker::class);
    }

    /** The product ids of one routine step, the pick first. */
    private function ids(array $routine, string $step): array
    {
        foreach ($routine['steps'] as $row) {
            if ($row['step'] === $step) {
                return $row['products']->pluck('id')->all();
            }
        }

        $this->fail("the routine has no $step step");
    }

    private function step(array $routine, string $step): array
    {
        return collect($routine['steps'])->firstWhere('step', $step);
    }

    public function test_each_step_holds_only_its_own_types(): void
    {
        $wash  = $this->product('face-wash', 500);
        $serum = $this->product('serum', 900);
        $toner = $this->product('toner', 700);
        $cream = $this->product('moisturizer', 800);
        $sun   = $this->product('sunscreen', 950);
        $this->product('lipstick', 400);

        $routine = $this->picker()->routine('skin', 'unsure', [], null);

        $this->assertSame(['cleanser', 'treatment', 'moisturizer', 'sunscreen'], array_column($routine['steps'], 'step'));
        $this->assertSame([$wash->id], $this->ids($routine, 'cleanser'));
        $this->assertEqualsCanonicalizing([$serum->id, $toner->id], $this->ids($routine, 'treatment'));
        $this->assertSame([$cream->id], $this->ids($routine, 'moisturizer'));
        $this->assertSame([$sun->id], $this->ids($routine, 'sunscreen'));
    }

    public function test_a_hair_routine_is_shampoo_conditioner_and_oil(): void
    {
        $shampoo = $this->product('shampoo', 600, ['concerns' => ['hair-fall']]);
        $this->product('conditioner', 500);
        $this->product('hair-oil', 300);
        $this->product('face-wash', 300);

        $routine = $this->picker()->routine('hair', 'unsure', ['hair-fall'], null);

        $this->assertSame(['shampoo', 'conditioner', 'hair-oil'], array_column($routine['steps'], 'step'));
        $this->assertSame([$shampoo->id], $this->ids($routine, 'shampoo'));
    }

    public function test_a_matching_concern_outranks_a_better_seller(): void
    {
        $bestSeller = $this->product('face-wash', 500, ['sales' => 40]);
        $forAcne    = $this->product('face-wash', 500, ['concerns' => ['acne']]);

        $routine = $this->picker()->routine('skin', 'unsure', ['acne'], null);

        $this->assertSame([$forAcne->id, $bestSeller->id], $this->ids($routine, 'cleanser'));
    }

    public function test_the_first_concern_weighs_more_than_the_second(): void
    {
        $acne   = $this->product('serum', 900, ['concerns' => ['acne']]);
        $bright = $this->product('serum', 900, ['concerns' => ['brightening']]);

        $this->assertSame($bright->id, $this->ids($this->picker()->routine('skin', 'unsure', ['brightening', 'acne'], null), 'treatment')[0]);
        $this->assertSame($acne->id, $this->ids($this->picker()->routine('skin', 'unsure', ['acne', 'brightening'], null), 'treatment')[0]);
    }

    public function test_the_skin_type_steers_the_pick(): void
    {
        $plain   = $this->product('moisturizer', 800);
        $matte   = $this->product('moisturizer', 800, ['concerns' => ['oil-control']]);
        $hydrate = $this->product('moisturizer', 800, ['concerns' => ['hydration']]);
        $calm    = $this->product('moisturizer', 800, ['concerns' => ['soothing']]);

        $first = fn (string $skin) => $this->ids($this->picker()->routine('skin', $skin, [], null), 'moisturizer');

        $this->assertSame($matte->id, $first('oily')[0]);
        $this->assertSame($hydrate->id, $first('dry')[0]);
        $this->assertSame($calm->id, $first('sensitive')[0]);
        // Combination skin: oil control and hydration, each at half weight,
        // both still ahead of a product that answers neither.
        $this->assertEqualsCanonicalizing([$matte->id, $hydrate->id], array_slice($first('combination'), 0, 2));
        // "Not sure" adds nothing: the catalogue order (id) decides a tie.
        $this->assertSame($plain->id, $first('unsure')[0]);
    }

    public function test_a_pick_stays_inside_its_share_of_the_budget(): void
    {
        // 2,500 for the routine: the cleanser's share is a fifth, 500.
        $affordable = $this->product('face-wash', 450);
        $better     = $this->product('face-wash', 700, ['concerns' => ['acne'], 'sales' => 30]);

        $routine = $this->picker()->routine('skin', 'unsure', ['acne'], 2500);

        $this->assertSame([$affordable->id], $this->ids($routine, 'cleanser'));
        $this->assertTrue($this->step($routine, 'cleanser')['fits']);
        $this->assertNotContains($better->id, $this->ids($routine, 'cleanser'));
    }

    public function test_an_empty_share_borrows_from_what_is_unspent(): void
    {
        $this->product('face-wash', 300);
        $this->product('serum', 500);
        $this->product('moisturizer', 400);
        // The sunscreen's share of 2,500 is 500; the only one costs 900, and
        // the other three steps left 1,300 unspent.
        $sun = $this->product('sunscreen', 900);

        $routine = $this->picker()->routine('skin', 'unsure', [], 2500);

        $this->assertSame([$sun->id], $this->ids($routine, 'sunscreen'));
        $this->assertTrue($this->step($routine, 'sunscreen')['fits']);
        $this->assertSame(2100.0, $routine['total']);
        $this->assertTrue($routine['within_budget']);
    }

    public function test_below_the_cheapest_routine_it_shows_the_cheapest_and_says_so(): void
    {
        $wash  = $this->product('face-wash', 500);
        $serum = $this->product('serum', 700);
        $this->product('serum', 950);
        $cream = $this->product('moisturizer', 600);
        $sun   = $this->product('sunscreen', 500);

        $routine = $this->picker()->routine('skin', 'unsure', [], 1000);

        // Every step still names a product: the shopper is never left with
        // half a routine and no explanation.
        $this->assertSame($wash->id, $this->ids($routine, 'cleanser')[0]);
        $this->assertSame($serum->id, $this->ids($routine, 'treatment')[0]);
        $this->assertSame($cream->id, $this->ids($routine, 'moisturizer')[0]);
        $this->assertSame($sun->id, $this->ids($routine, 'sunscreen')[0]);

        $this->assertFalse($this->step($routine, 'treatment')['fits']);
        $this->assertFalse($this->step($routine, 'moisturizer')['fits']);
        $this->assertSame(2300.0, $routine['total']);
        $this->assertFalse($routine['within_budget']);
        $this->assertSame(1000, $routine['budget']);
    }

    public function test_fashion_products_are_never_picked(): void
    {
        $fashion = ProductCategory::create(['name' => 'Fashion', 'slug' => 'fashion', 'status' => Status::ACTIVE]);
        $women   = ProductCategory::create(['name' => "Women's Fashion", 'slug' => 'womens-fashion', 'status' => Status::ACTIVE, 'parent_id' => $fashion->id]);
        Fashion::forget();

        // A scarf whose name happened to match the "face wash" pattern.
        $this->product('face-wash', 300, ['product_category_id' => $women->id]);
        $real = $this->product('face-wash', 500);

        $this->assertSame([$real->id], $this->ids($this->picker()->routine('skin', 'unsure', [], null), 'cleanser'));
        $this->assertSame([$real->id], $this->picker()->find('face-wash', [], null)['products']->pluck('id')->all());
    }

    public function test_out_of_stock_products_are_never_picked(): void
    {
        $this->product('face-wash', 300, ['stock' => 0]);
        // "Show as stock out" switched on for this product.
        $this->product('face-wash', 300, ['show_stock_out' => Activity::ENABLE]);
        $this->product('face-wash', 300, ['status' => Status::INACTIVE]);
        $onShelf = $this->product('face-wash', 500);

        $this->assertSame([$onShelf->id], $this->ids($this->picker()->routine('skin', 'unsure', [], null), 'cleanser'));
    }

    public function test_a_product_without_a_photo_comes_last(): void
    {
        $noPhoto = $this->product('face-wash', 500, ['concerns' => ['acne'], 'sales' => 50, 'photo' => false]);
        $photo   = $this->product('face-wash', 500);

        $this->assertSame([$photo->id, $noPhoto->id], $this->ids($this->picker()->routine('skin', 'unsure', ['acne'], null), 'cleanser'));
    }

    public function test_a_step_with_nothing_to_sell_is_empty_and_the_rest_still_answer(): void
    {
        $wash = $this->product('face-wash', 500);
        $this->product('sunscreen', 900, ['stock' => 0]);

        $routine = $this->picker()->routine('skin', 'unsure', [], 2500);

        $this->assertSame([$wash->id], $this->ids($routine, 'cleanser'));
        $this->assertSame([], $this->ids($routine, 'sunscreen'));
        $this->assertSame([], $this->ids($routine, 'treatment'));
        $this->assertSame('sunscreen', $this->step($routine, 'sunscreen')['type']);
        $this->assertSame(500.0, $routine['total']);
        $this->assertTrue($routine['within_budget']);
    }

    public function test_the_budget_is_checked_against_the_price_the_card_charges(): void
    {
        $special = $this->product('face-wash', 1220);
        SpecialPrice::put($special, 990);
        $special->save();
        $regular = $this->product('face-wash', 1220);

        $found = $this->picker()->find('face-wash', [], 1000);

        $this->assertTrue($found['fits']);
        $this->assertSame([$special->id], $found['products']->pluck('id')->all());
        $this->assertNotContains($regular->id, $found['products']->pluck('id')->all());
    }

    public function test_find_shows_the_cheapest_when_nothing_fits_the_budget(): void
    {
        $this->product('serum', 3000);
        $cheap = $this->product('serum', 1500);

        $found = $this->picker()->find('serum', [], 1000);

        $this->assertFalse($found['fits']);
        $this->assertSame($cheap->id, $found['products']->first()->id);
    }

    public function test_find_returns_at_most_six_ready_for_the_card(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->product('serum', 900 + $i);
        }

        $found = $this->picker()->find('serum', [], null);

        $this->assertSame('serum', $found['type']);
        $this->assertCount(6, $found['products']);

        foreach ($found['products'] as $product) {
            // Everything SimpleProductResource reads, loaded; and no wishlist
            // state at all - the answer is cached and shared by everyone.
            $this->assertTrue($product->relationLoaded('media'));
            $this->assertTrue($product->relationLoaded('variations'));
            $this->assertTrue($product->relationLoaded('taxes'));
            $this->assertTrue($product->relationLoaded('wishlist'));
            $this->assertNull($product->wishlist);
            $this->assertArrayHasKey('stock_items_sum_quantity', $product->getAttributes());
            $this->assertArrayHasKey('rating_star', $product->getAttributes());
        }
    }

    public function test_the_same_question_always_gets_the_same_answer(): void
    {
        foreach (['face-wash', 'serum', 'toner', 'moisturizer', 'sunscreen'] as $type) {
            for ($i = 0; $i < 4; $i++) {
                $this->product($type, 400 + 50 * $i, ['concerns' => $i % 2 ? ['acne'] : []]);
            }
        }

        $ask = fn () => array_map(
            fn (array $step) => $step['products']->pluck('id')->all(),
            $this->picker()->routine('skin', 'oily', ['acne'], 2500)['steps']
        );

        $this->assertSame($ask(), $ask());
    }

    /** How many queries of one call read a whole product type (pass 1). */
    private function scans(callable $call): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $call();
        $scans = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'seo_type')));
        DB::disableQueryLog();

        return $scans;
    }

    public function test_the_catalogue_is_read_once_for_everyone_who_asks_within_a_minute(): void
    {
        $forAcne   = $this->product('face-wash', 500, ['concerns' => ['acne']]);
        $forBright = $this->product('face-wash', 500, ['concerns' => ['brightening']]);

        $first  = null;
        $second = null;

        // Four steps, four types read: the first shopper pays for the scan.
        $this->assertSame(4, $this->scans(function () use (&$first) {
            $first = $this->picker()->routine('skin', 'oily', ['acne'], null);
        }));

        // The next shopper asks something else about the same shelves: a
        // different skin, concern and budget. Nothing is scanned again ...
        $this->assertSame(0, $this->scans(function () use (&$second) {
            $second = $this->picker()->routine('skin', 'dry', ['brightening'], 5000);
        }), 'a second question scanned the product types again');

        // ... and the answer is still worked out for the one who asked.
        $this->assertSame($forAcne->id, $this->ids($first, 'cleanser')[0]);
        $this->assertSame($forBright->id, $this->ids($second, 'cleanser')[0]);
    }

    public function test_a_change_made_in_the_admin_shows_on_the_next_question(): void
    {
        $this->product('face-wash', 500);
        $this->picker()->routine('skin', 'unsure', [], null);

        $new = $this->product('face-wash', 300, ['sales' => 40]);

        // What every admin write does (FlushPublicResponses).
        \App\Http\Middleware\CachePublicResponse::flush();

        $this->assertSame($new->id, $this->ids($this->picker()->routine('skin', 'unsure', [], null), 'cleanser')[0]);
    }

    public function test_the_remembered_catalogue_is_let_go_after_a_minute(): void
    {
        $old = $this->product('face-wash', 500);
        $this->picker()->routine('skin', 'unsure', [], null);

        $new = $this->product('face-wash', 300, ['sales' => 40]);

        // Inside the minute the first scan still answers ...
        $this->assertSame([$old->id], $this->ids($this->picker()->routine('skin', 'unsure', [], null), 'cleanser'));

        // ... and after it the shelf is read again.
        $this->travel(61)->seconds();

        $this->assertSame($new->id, $this->ids($this->picker()->routine('skin', 'unsure', [], null), 'cleanser')[0]);
    }

    public function test_a_step_names_the_type_of_the_product_it_picked(): void
    {
        // "Treatment" is toner or serum. The step's "see more" link must
        // lead to more of what was picked, not always to the first type.
        $this->product('toner', 700);
        $this->product('serum', 900, ['concerns' => ['acne']]);

        $this->assertSame('serum', $this->step($this->picker()->routine('skin', 'unsure', ['acne'], null), 'treatment')['type']);

        \App\Http\Middleware\CachePublicResponse::flush();
        $this->product('toner', 650, ['concerns' => ['brightening']]);

        $this->assertSame('toner', $this->step($this->picker()->routine('skin', 'unsure', ['brightening'], null), 'treatment')['type']);
    }
}
