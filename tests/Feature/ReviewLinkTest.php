<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Stock;
use App\Models\User;
use App\Services\GuestMergeService;
use App\Services\ProductReviewService;
use App\Support\ReviewLink;
use App\Support\StorefrontPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The signed /rate/{order}/{token} link an order-status message points at:
 * a 32-hex token bound to the order id, open only for a genuinely delivered,
 * active web order within VALID_DAYS of delivered_at.
 */
class ReviewLinkTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private Product $toner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);

        $this->toner = Product::create([
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    private function customer(string $name): User
    {
        $user = User::create([
            'name' => $name, 'username' => strtolower($name), 'email' => strtolower($name) . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '017' . random_int(10000000, 99999999), 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** A delivered order for two of $this->product at 500, with its stock row. */
    private function deliveredOrder(User $owner, int $status = OrderStatus::DELIVERED): Order
    {
        $order = Order::create([
            'user_id' => $owner->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1095,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => $status, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => 'SN' . $order->id]);

        Stock::create([
            'product_id' => $this->product->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->product->id, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'status' => Status::ACTIVE,
        ]);

        return $order;
    }

    public function test_the_token_is_32_hex_characters_bound_to_the_order_id(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', ReviewLink::token(5));
        $this->assertNotSame(ReviewLink::token(5), ReviewLink::token(6));
        $this->assertSame(ReviewLink::token(5), ReviewLink::token(5));
    }

    public function test_the_url_points_at_the_rate_page(): void
    {
        config(['app.url' => 'https://suglow.com/']);
        $order = $this->deliveredOrder($this->customer('Rima'));

        $this->assertSame('https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id), ReviewLink::url($order));
    }

    public function test_open_accepts_only_a_matching_token_on_a_recently_delivered_web_order(): void
    {
        Carbon::setTestNow('2026-11-01 10:00:00');
        $owner = $this->customer('Rima');
        $order = $this->deliveredOrder($owner);

        $this->assertTrue(ReviewLink::open($order->id, ReviewLink::token($order->id))?->is($order));
        $this->assertNull(ReviewLink::open($order->id, 'not-the-token'));
        $this->assertNull(ReviewLink::open($order->id + 99, ReviewLink::token($order->id + 99)));

        $this->assertNull(ReviewLink::open($order->id, ReviewLink::token($order->id), Carbon::parse('2026-12-31 10:00:00')), 'expired after 60 days');
        $this->assertNotNull(ReviewLink::open($order->id, ReviewLink::token($order->id), Carbon::parse('2026-12-30 10:00:00')), 'still open on day 59');

        $pending = $this->deliveredOrder($owner, OrderStatus::CONFIRMED);
        $this->assertNull(ReviewLink::open($pending->id, ReviewLink::token($pending->id)));

        $till = $this->deliveredOrder($owner);
        $till->forceFill(['source' => Source::POS])->save();
        $this->assertNull(ReviewLink::open($till->id, ReviewLink::token($till->id)));

        $inactive = $this->deliveredOrder($owner);
        $inactive->forceFill(['active' => Ask::NO])->save();
        $this->assertNull(ReviewLink::open($inactive->id, ReviewLink::token($inactive->id)));
    }

    private function link(Order $order): string
    {
        return "/api/frontend/rate/{$order->id}/" . ReviewLink::token($order->id);
    }

    public function test_the_link_page_shows_the_orders_products_and_nothing_personal(): void
    {
        $owner = $this->customer('Rima Akter');
        $order = $this->deliveredOrder($owner);

        $response = $this->getJson($this->link($order))->assertOk()
            ->assertJsonPath('data.order_serial_no', $order->order_serial_no)
            ->assertJsonPath('data.first_name', 'Rima')
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.product_id', $this->product->id)
            ->assertJsonPath('data.products.0.my_review', null);

        $this->assertStringNotContainsString($owner->phone, $response->getContent());
        $this->assertStringNotContainsString($owner->email, $response->getContent());
    }

    public function test_a_wrong_token_is_a_404(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));

        $this->getJson("/api/frontend/rate/{$order->id}/" . str_repeat('0', 32))->assertNotFound();
        $this->postJson("/api/frontend/rate/{$order->id}/" . str_repeat('0', 32), ['product_id' => $this->product->id, 'star' => 5])->assertNotFound();
    }

    public function test_rating_through_the_link_stores_the_review_under_the_orders_customer(): void
    {
        $owner = $this->customer('Rima');
        $order = $this->deliveredOrder($owner);

        $this->postJson($this->link($order), ['product_id' => $this->product->id, 'star' => 5, 'review' => 'Glowing'])->assertCreated();

        $review = ProductReview::sole();
        $this->assertSame($owner->id, $review->user_id);
        $this->assertSame(5, $review->star);
        $this->getJson($this->link($order))->assertJsonPath('data.products.0.my_review.id', $review->id);
    }

    public function test_rating_the_same_product_again_through_the_link_updates_the_review(): void
    {
        $owner = $this->customer('Rima');
        $first  = $this->deliveredOrder($owner);
        $second = $this->deliveredOrder($owner);

        $this->postJson($this->link($first), ['product_id' => $this->product->id, 'star' => 2])->assertCreated();
        $this->postJson($this->link($second), ['product_id' => $this->product->id, 'star' => 4, 'review' => 'Better now'])->assertOk();

        $this->assertSame(1, ProductReview::count());
        $this->assertSame(4, ProductReview::sole()->star);
        $this->assertSame('Better now', ProductReview::sole()->review);
    }

    public function test_a_product_that_was_not_on_the_order_is_refused(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));

        $this->postJson($this->link($order), ['product_id' => $this->toner->id, 'star' => 5])->assertStatus(422);
        $this->assertSame(0, ProductReview::count());
    }

    /**
     * Anyone holding the link can post to it, so an unexpected error (a
     * media-library failure can name a temp file) is shown as a generic
     * message, never its own text.
     */
    public function test_an_unexpected_error_through_the_link_shows_only_a_generic_message(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));
        $this->mock(ProductReviewService::class, fn (MockInterface $mock) => $mock->shouldReceive('storeFor')->andThrow(new \RuntimeException('C:/tmp/secret-path')));

        $response = $this->postJson($this->link($order), ['product_id' => $this->product->id, 'star' => 5])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.something_wrong'));

        $this->assertStringNotContainsString('secret-path', $response->getContent());
    }

    public function test_a_link_stops_working_once_the_order_is_no_longer_delivered(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));

        // Proves the route itself exists and answers - without this, a
        // missing 'rate' route would also 404 via the storefront fallback
        // and the assertion below would pass for the wrong reason.
        $this->getJson($this->link($order))->assertOk();

        $order->forceFill(['status' => OrderStatus::CONFIRMED])->save();

        $this->getJson($this->link($order))->assertNotFound();
    }

    public function test_the_link_page_skips_a_product_that_was_deleted(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));
        $this->product->delete();

        $this->getJson($this->link($order))->assertOk()->assertJsonCount(0, 'data.products');
    }

    public function test_a_photo_that_is_really_html_is_refused_through_the_link(): void
    {
        $order = $this->deliveredOrder($this->customer('Rima'));

        $this->post($this->link($order), [
            'product_id' => $this->product->id, 'star' => 5,
            'images' => [UploadedFile::fake()->createWithContent('photo.html', '<script>alert(1)</script>')],
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(0, ProductReview::count());
    }

    public function test_a_photo_is_stored_with_a_review_made_through_the_link(): void
    {
        Storage::fake('public');
        $order = $this->deliveredOrder($this->customer('Rima'));

        $this->post($this->link($order), [
            'product_id' => $this->product->id, 'star' => 5,
            'images' => [UploadedFile::fake()->image('photo.png', 20, 20)],
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(1, ProductReview::sole()->getMedia('product-review')->count());
    }

    public function test_a_guests_link_reviews_follow_the_account_they_claim(): void
    {
        $guest = $this->customer('Guest');
        $guest->forceFill(['is_guest' => Ask::YES])->save();
        $order = $this->deliveredOrder($guest);
        $this->postJson($this->link($order), ['product_id' => $this->product->id, 'star' => 5])->assertCreated();

        $account = $this->customer('Rima');
        app(GuestMergeService::class)->merge($account, collect([$guest]));

        $this->assertSame($account->id, ProductReview::sole()->user_id);
    }

    public function test_a_guest_merge_keeps_one_review_per_product(): void
    {
        $guest = $this->customer('Guest');
        $guest->forceFill(['is_guest' => Ask::YES])->save();
        $account = $this->customer('Rima');
        ProductReview::create(['user_id' => $account->id, 'product_id' => $this->product->id, 'star' => 4, 'review' => 'Mine']);
        ProductReview::create(['user_id' => $guest->id, 'product_id' => $this->product->id, 'star' => 1, 'review' => 'Guest copy']);

        app(GuestMergeService::class)->merge($account, collect([$guest]));

        $this->assertSame(1, ProductReview::where('product_id', $this->product->id)->count());
        $this->assertSame('Mine', ProductReview::sole()->review);
        $this->assertSame($account->id, ProductReview::sole()->user_id);
    }

    public function test_two_guest_rows_rating_the_same_product_merge_into_one_review(): void
    {
        $older = $this->customer('GuestOne');
        $older->forceFill(['is_guest' => Ask::YES])->save();
        $newer = $this->customer('GuestTwo');
        $newer->forceFill(['is_guest' => Ask::YES])->save();
        $account = $this->customer('Rima');
        ProductReview::create(['user_id' => $older->id, 'product_id' => $this->product->id, 'star' => 2, 'review' => 'First go']);
        ProductReview::create(['user_id' => $newer->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => 'Second go']);

        app(GuestMergeService::class)->merge($account, collect([$older, $newer]));

        $this->assertSame(1, ProductReview::where('product_id', $this->product->id)->count());
        $this->assertSame('Second go', ProductReview::sole()->review);
        $this->assertSame($account->id, ProductReview::sole()->user_id);
    }

    public function test_a_merge_never_deletes_the_accounts_own_reviews(): void
    {
        $guest = $this->customer('Guest');
        $guest->forceFill(['is_guest' => Ask::YES])->save();
        $account = $this->customer('Rima');
        $first  = ProductReview::create(['user_id' => $account->id, 'product_id' => $this->product->id, 'star' => 4, 'review' => 'Mine']);
        $second = ProductReview::create(['user_id' => $account->id, 'product_id' => $this->product->id, 'star' => 3, 'review' => 'Mine again']);
        ProductReview::create(['user_id' => $guest->id, 'product_id' => $this->product->id, 'star' => 1, 'review' => 'Guest copy']);

        app(GuestMergeService::class)->merge($account, collect([$guest]));

        $this->assertEqualsCanonicalizing([$first->id, $second->id], ProductReview::where('product_id', $this->product->id)->pluck('id')->all());
    }

    public function test_the_rate_page_is_a_private_storefront_screen(): void
    {
        $this->assertSame(StorefrontPaths::NOINDEX, StorefrontPaths::classify('rate/12/abcdef'));
    }
}
