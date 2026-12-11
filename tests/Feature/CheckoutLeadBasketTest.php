<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\CheckoutLead;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Support\StorefrontPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/frontend/checkout-lead/basket/{code} - what the link in the
 * "your order is waiting" text opens (the /c/{code} page). It hands back the
 * shopper's products as the shop sells them NOW, and nothing about the
 * shopper: the text may have gone to a mistyped number.
 */
class CheckoutLeadBasketTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'Bcdf2345';

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'            => $name,
            'slug'            => 'product-' . $n,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'show_stock_out'  => Activity::DISABLE,
            'buying_price'    => 300,
            'selling_price'   => 550,
            'variation_price' => 550,
        ]);
    }

    private function stock(Product $product, int $quantity, ?ProductVariation $variation = null): void
    {
        Stock::create([
            'product_id' => $product->id,
            'model_type' => StockAdjustment::class,
            'model_id'   => 0,
            'item_type'  => $variation ? ProductVariation::class : Product::class,
            'item_id'    => $variation ? $variation->id : $product->id,
            'quantity'   => $quantity,
            'status'     => Status::ACTIVE,
        ]);
    }

    private function variation(Product $product, string $option, float $price, string $sku, ?ProductVariation $parent = null): ProductVariation
    {
        $attribute = ProductAttribute::firstOrCreate(['name' => $parent ? 'Colour' : 'Size']);

        return ProductVariation::create([
            'product_id'                  => $product->id,
            'product_attribute_id'        => $attribute->id,
            'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $attribute->id, 'name' => $option])->id,
            'price'                       => $price,
            'sku'                         => $sku,
            'parent_id'                   => $parent?->id,
        ]);
    }

    private function item(Product $product, int $quantity = 1, ?ProductVariation $variation = null): array
    {
        return [
            'product_id'   => $product->id,
            'variation_id' => $variation?->id,
            'name'         => $product->name,
            'variation'    => null,
            'quantity'     => $quantity,
            // What the browser said the price was when it was saved - never what comes back.
            'price'        => 1,
        ];
    }

    /** A lead whose text went out a minute ago, with its link code. */
    private function lead(array $items, array $attributes = []): CheckoutLead
    {
        return CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'name'         => 'Rima Akter',
            'phone'        => '1712345678',
            'country_code' => '+880',
            'state'        => 'Rangpur',
            'city'         => 'Rangpur Sadar',
            'address'      => 'House 14, Dhap Road',
            'items'        => $items,
            'total'        => 1100,
            'step'         => CheckoutLead::STEP_ADDRESS,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => now()->subMinutes(7),
            'sms_sent_at'  => now()->subMinute(),
            'sms_code'     => self::CODE,
        ]);
    }

    private function open(string $code = self::CODE)
    {
        return $this->getJson('/api/frontend/checkout-lead/basket/' . $code);
    }

    public function test_a_texted_lead_gets_its_basket_back_at_todays_price(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);
        $this->lead([$this->item($gel, 2)]);

        $response = $this->open()->assertOk();

        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.skipped', 0);
        $response->assertJsonPath('data.lines.0.quantity', 2);
        $response->assertJsonPath('data.lines.0.variation', null);
        $response->assertJsonPath('data.lines.0.card.id', $gel->id);
        $response->assertJsonPath('data.lines.0.card.slug', $gel->slug);
        $response->assertJsonPath('data.lines.0.card.stock', 5);
        $this->assertEquals(550, (float) $response->json('data.lines.0.card.flat_price'), 'today\'s price, not the saved one');

        // Nothing about the shopper: the text may have gone to a wrong number.
        $body = $response->getContent();
        foreach (['Rima', '1712345678', 'Dhap Road', 'Rangpur'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    public function test_the_first_opening_is_stamped_once(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);
        $lead = $this->lead([$this->item($gel)]);
        $seen = $lead->last_seen_at->toDateTimeString();

        $this->open()->assertOk();

        $first = $lead->refresh()->sms_clicked_at;
        $this->assertNotNull($first);
        $this->assertSame($seen, $lead->last_seen_at->toDateTimeString(), 'opening the link is not checkout activity');

        $this->travel(5)->minutes();
        $this->open()->assertOk();

        $this->assertSame($first->toDateTimeString(), $lead->refresh()->sms_clicked_at->toDateTimeString());
    }

    public function test_a_chosen_variation_comes_back_with_its_own_price_sku_and_name(): void
    {
        $wash  = $this->product('Body Wash', ['selling_price' => 0, 'variation_price' => 300]);
        $small = $this->variation($wash, '250ml', 300, 'WASH250');
        $large = $this->variation($wash, '500ml', 520, 'WASH500');
        $this->stock($wash, 3, $large);
        $this->lead([$this->item($wash, 2, $large)]);

        $response = $this->open()->assertOk();

        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.card.id', $wash->id);
        $response->assertJsonPath('data.lines.0.quantity', 2);
        $response->assertJsonPath('data.lines.0.variation.id', $large->id);
        $response->assertJsonPath('data.lines.0.variation.names', '500ml');
        $response->assertJsonPath('data.lines.0.variation.sku', 'WASH500');
        $response->assertJsonPath('data.lines.0.variation.stock', 3);
        $this->assertEquals(520, (float) $response->json('data.lines.0.variation.price'));
        $this->assertEquals(520, (float) $response->json('data.lines.0.variation.old_price'));
    }

    public function test_a_variation_line_that_no_longer_makes_sense_is_skipped(): void
    {
        $wash  = $this->product('Body Wash', ['selling_price' => 0, 'variation_price' => 300]);
        $small = $this->variation($wash, '250ml', 300, 'WASH250');
        $red   = $this->variation($wash, 'Red', 300, 'WASH250RED', $small);
        $this->stock($wash, 4, $red);

        $serum      = $this->product('Serum', ['selling_price' => 0, 'variation_price' => 400]);
        $serumSmall = $this->variation($serum, '30ml', 400, 'SERUM30');
        $this->stock($serum, 4, $serumSmall);

        $this->lead([
            // No size chosen on a product that needs one.
            $this->item($wash, 1),
            // A size that now has colours under it: not a thing one can buy.
            $this->item($wash, 1, $small),
            // Another product's size.
            $this->item($wash, 1, $serumSmall),
            // A size that was deleted.
            ['product_id' => $wash->id, 'variation_id' => 987654, 'name' => 'Body Wash', 'variation' => 'Gone', 'quantity' => 1, 'price' => 300],
            // The one real line.
            $this->item($wash, 1, $red),
        ]);

        $response = $this->open()->assertOk();

        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.variation.id', $red->id);
        $response->assertJsonPath('data.lines.0.variation.names', '250ml | Red');
        $response->assertJsonPath('data.skipped', 4);
    }

    public function test_gone_inactive_pos_only_and_sold_out_products_are_skipped_and_counted(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);

        $inactive = $this->product('Old Toner', ['status' => Status::INACTIVE]);
        $this->stock($inactive, 5);

        $tillOnly = $this->product('Counter Sachet', ['pos_only' => Ask::YES]);
        $this->stock($tillOnly, 5);

        $soldOut = $this->product('Sold Out Cream');

        $deleted = $this->product('Deleted Mask');
        $this->stock($deleted, 5);
        $deletedItem = $this->item($deleted);
        $deleted->delete();

        $this->lead([
            $this->item($inactive),
            $this->item($tillOnly),
            $this->item($soldOut),
            $deletedItem,
            ['product_id' => 987654, 'variation_id' => null, 'name' => 'Never existed', 'variation' => null, 'quantity' => 1, 'price' => 10],
            $this->item($gel, 3),
        ]);

        $response = $this->open()->assertOk();

        $response->assertJsonCount(1, 'data.lines');
        $response->assertJsonPath('data.lines.0.card.id', $gel->id);
        $response->assertJsonPath('data.lines.0.quantity', 3);
        $response->assertJsonPath('data.skipped', 5);
    }

    public function test_a_link_that_should_not_open_answers_expired(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);
        $lead = $this->lead([$this->item($gel)]);

        $expired = function (string $why, string $code = self::CODE) use ($lead) {
            $this->open($code)->assertStatus(404)->assertJson(['status' => false, 'message' => 'expired'], $why);
            $this->assertNull($lead->refresh()->sms_clicked_at, $why . ': not counted as an opening');
        };

        // Not a code at all, and one of the right shape that nobody was sent.
        $expired('malformed', 'abc');
        $expired('vowels are never in a code', 'aeiouAEI');
        $expired('unknown', 'Zzzzzzz9');

        // The SMS company refused the message: nobody holds this link.
        $lead->update(['sms_failure' => '1007: Balance Insufficient']);
        $expired('failed');
        $lead->update(['sms_failure' => null]);

        // Staff closed it.
        $lead->update(['status' => CheckoutLead::STATUS_NOT_INTERESTED]);
        $expired('closed');
        $lead->update(['status' => CheckoutLead::STATUS_NEW]);

        // More than seven days after the text.
        $lead->update(['sms_sent_at' => now()->subDays(8)]);
        $expired('stale');
        $lead->update(['sms_sent_at' => now()->subMinute()]);

        // Still good after all that.
        $this->open()->assertOk();
    }

    public function test_a_shopper_who_has_since_ordered_gets_no_basket_back(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);
        $lead = $this->lead([$this->item($gel)]);

        $customer = User::create([
            'name'         => 'Rima Akter',
            'username'     => 'checkout-lead-basket-customer',
            'email'        => 'checkout-lead-basket-customer@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => '01712345678',
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
        ]);
        Order::create([
            'order_serial_no' => 'ORD-1',
            'user_id'         => $customer->id,
            'subtotal'        => 550,
            'total'           => 550,
            'order_type'      => OrderType::DELIVERY,
            'status'          => OrderStatus::CONFIRMED,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => now(),
            'source'          => Source::WEB,
            'active'          => Ask::YES,
        ]);

        // Nothing has stamped the lead yet: the link itself notices the order.
        $this->assertNull($lead->refresh()->ordered_order_id);

        $this->open()->assertStatus(404)->assertJson(['message' => 'expired']);
        $this->assertNotNull($lead->refresh()->ordered_order_id);
    }

    public function test_the_answer_is_private_and_the_route_has_its_own_throttle(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->stock($gel, 5);
        $this->lead([$this->item($gel)]);

        $cacheControl = (string) $this->open()->assertOk()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);

        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/frontend/checkout-lead/basket/{code}');

        $this->assertNotNull($route);
        $this->assertSame(['GET', 'HEAD'], $route->methods());

        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:30,1,checkout-lead-basket', $middleware);
        $this->assertSame([], array_values(array_filter($middleware, fn ($name) => is_string($name) && str_starts_with($name, 'cache.public'))));
    }

    /**
     * The address in the text is a page of the shop (the server would answer
     * an unknown address with a 404 status), and one with nothing to rank for.
     */
    public function test_the_link_address_is_a_shop_page_kept_out_of_search(): void
    {
        $this->assertSame(StorefrontPaths::NOINDEX, StorefrontPaths::classify('c/' . self::CODE));
        $this->assertSame(StorefrontPaths::NOINDEX, StorefrontPaths::classify('/c/' . self::CODE . '/'));
        $this->assertFalse(StorefrontPaths::looksLikeFile('c/' . self::CODE));
    }
}
