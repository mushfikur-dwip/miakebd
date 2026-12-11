<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Http\Resources\SimpleProductResource;
use App\Libraries\AppLibrary;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderPriceGuard;
use App\Support\SpecialPrice;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A special price typed as an amount (Price Sheet, 2026-11-16).
 *
 * Every place that prints or charges a price reads the product's offer: a
 * percent and a window. A typed price is therefore kept as the amount itself
 * (products.special_price) with the percent derived from it, so the shop
 * charges exactly what was typed, and goes on charging it when the regular
 * price is edited afterwards.
 */
class SpecialPriceTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(float $price, array $more = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($more + [
            'name' => 'Cream ' . $n, 'slug' => 'cream-' . $n, 'sku' => 'CREAM' . $n, 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::NO, 'show_stock_out' => Activity::DISABLE,
            'buying_price' => 1, 'selling_price' => $price, 'variation_price' => $price,
            'maximum_purchase_quantity' => 100,
        ]);
    }

    private function typed(Product $product, float $special): Product
    {
        SpecialPrice::put($product, $special);
        $product->save();

        return $product->fresh();
    }

    /** Signs in someone who may edit products, for the Offer tab's endpoints. */
    private function actAsProductEditor(): void
    {
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        Permission::findOrCreate('products_edit', 'sanctum');
        Permission::findOrCreate('products_show', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::create([
            'name' => 'Editor', 'username' => 'editor', 'email' => 'editor@example.test',
            'password' => bcrypt('secret123'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::MANAGER);
        $user->givePermissionTo(['products_edit', 'products_show']);
        Sanctum::actingAs($user);
    }

    public static function typedPrices(): array
    {
        return [
            '1299 to 999'  => [1299.0, 999.0],
            '333 to 111'   => [333.0, 111.0],
            '5500 to 4999' => [5500.0, 4999.0],
            '3 to 2'       => [3.0, 2.0],
            '1250 to 1249' => [1250.0, 1249.0],
        ];
    }

    #[DataProvider('typedPrices')]
    public function test_every_price_site_charges_exactly_the_typed_price(float $regular, float $special): void
    {
        $product = $this->typed($this->product($regular), $special);

        $this->assertSame(number_format($special, 6, '.', ''), $product->special_price);
        $this->assertTrue(AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date));
        $this->assertSame(SpecialPrice::NO_END, $product->offer_end_date);

        // What checkout accepts as the genuine price.
        $this->assertEqualsWithDelta($special, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);

        // What a product card prints.
        $card = (new SimpleProductResource($product->load('variations', 'taxes')))->toArray(request());
        $this->assertTrue($card['is_offer']);
        $this->assertSame($special, (float) $card['flat_discounted_price']);
        $this->assertSame($regular, (float) $card['flat_price']);
    }

    public function test_the_percent_is_kept_to_six_places_and_gives_the_price_back(): void
    {
        $this->assertSame(23.094688, SpecialPrice::percent(1299, 999));
        $this->assertSame(999.0, SpecialPrice::priceAt(1299, SpecialPrice::percent(1299, 999)));
        $this->assertSame(331.5, SpecialPrice::priceAt(997, SpecialPrice::percent(997, 331.5)));
    }

    public function test_a_later_edit_of_the_regular_price_keeps_the_typed_price(): void
    {
        $product = $this->typed($this->product(1299), 999);

        $product->update(['selling_price' => 1399]);
        $product = $product->fresh();

        $this->assertSame('999.000000', $product->special_price);
        $this->assertEqualsWithDelta(999, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
        $this->assertSame(SpecialPrice::percent(1399, 999), (float) $product->discount);
    }

    public function test_a_regular_price_lowered_to_the_special_price_drops_the_offer(): void
    {
        $product = $this->typed($this->product(1299), 999);

        $product->update(['selling_price' => 999]);
        $product = $product->fresh();

        $this->assertNull($product->special_price);
        $this->assertSame('0.000000', $product->discount);
        $this->assertNull($product->offer_start_date);
        $this->assertNull($product->offer_end_date);
        $this->assertEqualsWithDelta(999, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_a_regular_price_lowered_below_the_special_price_is_never_undercut_by_it(): void
    {
        $product = $this->typed($this->product(1299), 999);

        $product->update(['selling_price' => 900]);
        $product = $product->fresh();

        $this->assertNull($product->special_price);
        $this->assertEqualsWithDelta(900, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_a_percent_offer_keeps_its_percent_when_the_regular_price_is_edited(): void
    {
        $product = $this->product(1000, [
            'discount' => 20, 'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);
        $end = $product->fresh()->offer_end_date;

        $product->update(['selling_price' => 1200]);
        $product = $product->fresh();

        $this->assertNull($product->special_price);
        $this->assertSame('20.000000', $product->discount);
        $this->assertSame($end, $product->offer_end_date);
        $this->assertEqualsWithDelta(960, OrderPriceGuard::cataloguePrice($product, 0), 0.0005);
    }

    public function test_a_typed_price_keeps_the_start_of_an_offer_that_is_already_running(): void
    {
        $started = now()->subDays(7)->format('Y-m-d H:i:s');
        $product = $this->product(1000, [
            'discount' => 20, 'offer_start_date' => $started,
            'offer_end_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);

        $product = $this->typed($product->fresh(), 750);

        $this->assertSame($started, $product->offer_start_date);
        $this->assertSame(SpecialPrice::NO_END, $product->offer_end_date);
        $this->assertSame('750.000000', $product->special_price);
    }

    /**
     * The homepage flash sale lists every product flagged for it whose offer
     * window is open, and a typed price's window never closes. A product
     * still flagged from an old, ended flash sale must not walk back into it
     * - and stay there - because a special price was typed for it.
     */
    public function test_a_typed_price_is_not_a_flash_sale(): void
    {
        $product = $this->product(1000, [
            'add_to_flash_sale' => Ask::YES, 'discount' => 20,
            'offer_start_date' => now()->subDays(20)->format('Y-m-d H:i:s'),
            'offer_end_date' => now()->subDays(10)->format('Y-m-d H:i:s'),
        ]);

        $product = $this->typed($product->fresh(), 900);

        $this->assertSame(Ask::NO, $product->add_to_flash_sale);
        $this->assertSame('900.000000', $product->special_price);
    }

    public function test_clear_empties_every_offer_field(): void
    {
        $product = $this->typed($this->product(1299, ['add_to_flash_sale' => Ask::YES]), 999);

        SpecialPrice::clear($product);
        $product->save();
        $product = $product->fresh();

        $this->assertNull($product->special_price);
        $this->assertSame('0.000000', $product->discount);
        $this->assertNull($product->offer_start_date);
        $this->assertNull($product->offer_end_date);
        $this->assertSame(Ask::NO, $product->add_to_flash_sale);
    }

    public function test_saving_the_offer_tab_makes_it_a_percent_offer_again(): void
    {
        $this->actAsProductEditor();
        $product = $this->typed($this->product(1299), 999);

        $this->postJson('/api/admin/product/offer/' . $product->id, [
            'add_to_flash_sale' => Ask::NO, 'discount' => 15,
            'offer_start_date'  => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date'    => now()->addDays(10)->format('Y-m-d H:i:s'),
        ])->assertSuccessful();

        $product = $product->fresh();
        $this->assertNull($product->special_price);
        $this->assertSame('15.000000', $product->discount);

        // And from then on the percent, not the old typed amount, follows the price.
        $product->update(['selling_price' => 2000]);
        $this->assertSame('15.000000', $product->fresh()->discount);
    }

    /**
     * The product page's Offer tab knows nothing of typed prices, and would
     * show one as "9.7% until 31-12-2099". The page is told the typed amount,
     * so it can say that saving there replaces it.
     */
    public function test_the_product_page_is_told_when_its_offer_is_a_typed_special_price(): void
    {
        $this->actAsProductEditor();
        $typed = $this->typed($this->product(1299), 999);
        $plain = $this->product(500);

        $this->assertSame(999.0, (float) $this->getJson('/api/admin/product/show/' . $typed->id)->assertOk()->json('data.special_price'));
        $this->assertNull($this->getJson('/api/admin/product/show/' . $plain->id)->assertOk()->json('data.special_price'));
    }

    /**
     * A release is unzipped before its migrations run, and a migration can be
     * forgotten. The Offer tab is older than the special_price column and
     * must go on saving without it.
     */
    public function test_the_offer_tab_still_saves_and_clears_on_a_database_without_the_new_column(): void
    {
        $this->actAsProductEditor();
        $product = $this->product(1299);
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('special_price');
        });

        $this->postJson('/api/admin/product/offer/' . $product->id, [
            'add_to_flash_sale' => Ask::NO, 'discount' => 15,
            'offer_start_date'  => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date'    => now()->addDays(10)->format('Y-m-d H:i:s'),
        ])->assertSuccessful();
        $this->assertEquals(15, DB::table('products')->where('id', $product->id)->value('discount'));

        $this->postJson('/api/admin/product/clear-offer/' . $product->id)->assertSuccessful();
        $this->assertEquals(0, DB::table('products')->where('id', $product->id)->value('discount'));
    }

    public function test_clearing_the_offer_on_the_product_page_clears_the_typed_price(): void
    {
        $this->actAsProductEditor();
        $product = $this->typed($this->product(1299), 999);

        $this->postJson('/api/admin/product/clear-offer/' . $product->id)->assertSuccessful();

        $product = $product->fresh();
        $this->assertNull($product->special_price);
        $this->assertSame('0.000000', $product->discount);
    }
}
