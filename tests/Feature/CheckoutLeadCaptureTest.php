<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\CheckoutLead;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The checkout form's autosave: whatever the shopper has typed and put in
 * their basket, saved (or folded into a row already open for them) as a
 * CheckoutLead so staff can call about it if the order never completes. See
 * the design doc's "Capture endpoint" section for the resolution rules this
 * pins down, and App\Services\CheckoutLeadCapture for the implementation.
 */
class CheckoutLeadCaptureTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);
    }

    private function capture(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/frontend/checkout-lead', $payload);
    }

    /**
     * A valid browser token: letters/digits/-/_ only, 16-64 chars - the real
     * browser sends a UUID. Hashing the label (instead of zero-padding it)
     * means distinct labels can never collide into the same token - e.g.
     * zero-padding 'tok-1' and 'tok-10' to the same length would otherwise
     * both land on 'tok-100000000000'.
     */
    private function token(string $label = ''): string
    {
        return 'tok-' . md5($label);
    }

    private function product(string $name, float $price = 500): Product
    {
        $n = ++$this->sequence;

        return Product::create([
            'name'            => $name,
            'slug'            => Str::slug($name) . '-' . $n,
            'sku'             => 'SKU-' . $n,
            'status'          => Status::ACTIVE,
            'selling_price'   => $price,
            'variation_price' => $price,
        ]);
    }

    private function customer(string $phone, array $more = []): User
    {
        $n = ++$this->sequence;

        return User::create($more + [
            'name'         => 'Customer ' . $n,
            'username'     => 'checkout-lead-capture-customer-' . $n,
            'email'        => 'checkout-lead-capture-customer-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
        ]);
    }

    /** An order row, created_at pinned - mirrors CheckoutLeadOrderedTest. */
    private function order(User $user, array $attributes = [], ?Carbon $createdAt = null): Order
    {
        $createdAt ??= now();

        $order = Order::create($attributes + [
            'order_serial_no' => 'ORD-' . ++$this->sequence,
            'user_id'         => $user->id,
            'subtotal'        => 500,
            'total'           => 500,
            'order_type'      => OrderType::DELIVERY,
            'status'          => OrderStatus::CONFIRMED,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => $createdAt,
            'source'          => Source::WEB,
            'active'          => Ask::YES,
        ]);

        Order::where('id', $order->id)->update(['created_at' => $createdAt]);

        return $order->fresh();
    }

    // ---------------------------------------------------------------- tests

    public function test_a_valid_number_saves_the_attempt_with_its_basket(): void
    {
        $aloe   = $this->product('Aloe Gel', 550);
        $banana = $this->product('Banana Cream', 550);

        $this->capture([
            'token'   => $this->token('1'),
            'step'    => 1,
            'name'    => 'Rima',
            'phone'   => '01712345678',
            'state'   => 'Dhaka',
            'city'    => 'Mirpur',
            'address' => 'House 4',
            'items'   => [
                ['product_id' => $aloe->id, 'name' => 'HACKED', 'quantity' => 2, 'price' => 550],
                ['product_id' => $banana->id, 'quantity' => 1, 'price' => 550],
            ],
            'total' => 1650,
        ])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());

        $lead = CheckoutLead::first();
        $this->assertSame('1712345678', $lead->phone);
        $this->assertSame('Rima', $lead->name);
        $this->assertSame('Dhaka', $lead->state);
        $this->assertSame('Mirpur', $lead->city);
        $this->assertSame('House 4', $lead->address);
        $this->assertSame(1, $lead->step);
        $this->assertSame(CheckoutLead::STATUS_NEW, $lead->status);
        $this->assertNotNull($lead->last_seen_at);
        $this->assertSame('1650.00', $lead->total);

        $names = collect($lead->items)->pluck('name', 'product_id');
        $this->assertSame('Aloe Gel', $names[$aloe->id]);
        $this->assertSame('Banana Cream', $names[$banana->id]);
        $this->assertNotContains('HACKED', $names->values()->all());
    }

    public function test_other_number_shapes_land_on_the_same_row(): void
    {
        $token = $this->token('1');

        $this->capture(['token' => $token, 'phone' => '+8801712345678'])->assertNoContent();
        $this->capture(['token' => $token, 'phone' => '8801712345678'])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());
        $this->assertSame('1712345678', CheckoutLead::first()->phone);
    }

    public function test_an_invalid_or_missing_number_saves_nothing_and_still_answers_204(): void
    {
        $this->capture(['token' => $this->token('1'), 'phone' => '0171234'])->assertNoContent();
        $this->capture(['token' => $this->token('2'), 'phone' => 'abc'])->assertNoContent();
        $this->capture(['token' => $this->token('3')])->assertNoContent();
        $this->capture(['phone' => '01712345678'])->assertNoContent();

        $this->assertSame(0, CheckoutLead::count());
    }

    public function test_a_malformed_token_is_ignored(): void
    {
        $tooShort = str_repeat('a', 15);
        $tooLong  = str_repeat('a', 65);

        foreach (['t-1', $tooShort, $tooLong, 'abc def ghi jkl mno'] as $badToken) {
            $this->capture(['token' => $badToken, 'phone' => '1712345678'])->assertNoContent();
        }

        $this->assertSame(0, CheckoutLead::count());
    }

    public function test_a_corrected_typo_updates_the_same_row(): void
    {
        $token = $this->token('1');

        $this->capture(['token' => $token, 'phone' => '01712345678'])->assertNoContent();
        $this->capture(['token' => $token, 'phone' => '01712345679'])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());
        $this->assertSame('1712345679', CheckoutLead::first()->phone);
    }

    public function test_the_step_only_goes_up(): void
    {
        $token = $this->token('1');

        $this->capture(['token' => $token, 'phone' => '1712345678', 'step' => 3])->assertNoContent();
        $this->capture([
            'token'   => $token,
            'phone'   => '1712345678',
            'step'    => 1,
            'name'    => 'Later Name',
            'address' => 'Later Address',
        ])->assertNoContent();

        $lead = CheckoutLead::first();
        $this->assertSame(3, $lead->step);
        $this->assertSame('Later Name', $lead->name);
        $this->assertSame('Later Address', $lead->address);
    }

    public function test_a_second_browser_with_the_same_number_reuses_the_open_row(): void
    {
        $tokenA = $this->token('a');
        $tokenB = $this->token('b');

        $this->capture(['token' => $tokenA, 'phone' => '1712345678', 'name' => 'First Name'])->assertNoContent();

        // A second browser, same phone, no sign-in: an unverified phone match.
        // It must not steal the row's token or overwrite what is already
        // saved, but a field that was never filled in (address) still gets it.
        $this->capture([
            'token'   => $tokenB,
            'phone'   => '1712345678',
            'name'    => 'Second Name',
            'address' => 'Second Address',
        ])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());

        $lead = CheckoutLead::first();
        $this->assertSame($tokenA, $lead->token);
        $this->assertSame('First Name', $lead->name);
        $this->assertSame('Second Address', $lead->address);
    }

    public function test_a_phone_only_match_never_overwrites_saved_values(): void
    {
        $productA = $this->product('Product A', 100);
        $productB = $this->product('Product B', 200);

        $tokenA = $this->token('a');
        $tokenB = $this->token('b');

        $this->capture([
            'token' => $tokenA,
            'phone' => '1712345678',
            'name'  => 'Owner Name',
            'items' => [['product_id' => $productA->id, 'quantity' => 1, 'price' => 100]],
            'total' => 100,
        ])->assertNoContent();

        // Nobody signed in to prove this phone is theirs - just the same
        // number, a different token. It may bump the step, but it must not
        // overwrite the name, basket or total already saved on the row.
        $this->capture([
            'token' => $tokenB,
            'phone' => '1712345678',
            'name'  => 'Impersonator',
            'items' => [['product_id' => $productB->id, 'quantity' => 5, 'price' => 200]],
            'total' => 999,
            'step'  => 3,
        ])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());
        $lead = CheckoutLead::first();

        $this->assertSame($tokenA, $lead->token);
        $this->assertSame('Owner Name', $lead->name);
        $this->assertCount(1, $lead->items);
        $this->assertSame($productA->id, $lead->items[0]['product_id']);
        $this->assertSame('100.00', $lead->total);
        $this->assertSame(3, $lead->step);
    }

    public function test_a_signed_in_owner_matched_by_phone_updates_fully(): void
    {
        $owner = $this->customer('1712345678', ['name' => 'Owner Name']);

        $tokenA = $this->token('a');
        $tokenB = $this->token('b');

        $this->capture([
            'token'   => $tokenA,
            'phone'   => '1712345678',
            'name'    => 'Owner Name',
            'address' => 'Old Address',
        ])->assertNoContent();

        Sanctum::actingAs($owner);

        // A different browser, but this capture's phone is the signed-in
        // user's own - fully trusted, so it may claim the token and overwrite.
        $this->capture([
            'token'   => $tokenB,
            'name'    => 'Updated Name',
            'address' => 'New Address',
        ])->assertNoContent();

        $this->assertSame(1, CheckoutLead::count());
        $lead = CheckoutLead::first();

        $this->assertSame($tokenB, $lead->token);
        $this->assertSame('Updated Name', $lead->name);
        $this->assertSame('New Address', $lead->address);
        $this->assertSame($owner->id, $lead->user_id);
    }

    public function test_a_closed_or_ordered_or_stale_row_is_not_reused(): void
    {
        // Case 1: status Not interested - a staff member already closed it out.
        $closedToken = $this->token('closed');
        $this->capture(['token' => $closedToken, 'phone' => '1711111111'])->assertNoContent();
        $closed = CheckoutLead::where('phone', '1711111111')->first();
        $closed->update(['status' => CheckoutLead::STATUS_NOT_INTERESTED, 'name' => 'Closed Person']);

        $this->capture(['token' => $closedToken, 'phone' => '1711111111'])->assertNoContent();

        $this->assertSame(2, CheckoutLead::where('phone', '1711111111')->count());
        $closed->refresh();
        $this->assertNull($closed->token);
        $this->assertSame('Closed Person', $closed->name);

        // Case 2: a purchase landed on this number after the row started, not yet stamped.
        $orderedToken = $this->token('ordered');
        $this->capture(['token' => $orderedToken, 'phone' => '1722222222'])->assertNoContent();
        $orderedRow = CheckoutLead::where('phone', '1722222222')->first();
        $orderedRow->update(['name' => 'Ordered Person']);
        $customer = $this->customer('1722222222');
        $this->order($customer, [], now()->addMinute());

        $this->capture(['token' => $orderedToken, 'phone' => '1722222222'])->assertNoContent();

        $this->assertSame(2, CheckoutLead::where('phone', '1722222222')->count());
        $orderedRow->refresh();
        $this->assertNull($orderedRow->token);
        $this->assertNotNull($orderedRow->ordered_order_id);
        $this->assertSame('Ordered Person', $orderedRow->name);

        // Case 3: stale - last_seen_at more than 7 days ago.
        $staleToken = $this->token('stale');
        $this->capture(['token' => $staleToken, 'phone' => '1733333333'])->assertNoContent();
        $staleRow = CheckoutLead::where('phone', '1733333333')->first();
        $staleRow->update(['last_seen_at' => now()->subDays(8), 'name' => 'Stale Person']);

        $this->capture(['token' => $staleToken, 'phone' => '1733333333'])->assertNoContent();

        $this->assertSame(2, CheckoutLead::where('phone', '1733333333')->count());
        $staleRow->refresh();
        $this->assertNull($staleRow->token);
        $this->assertSame('Stale Person', $staleRow->name);
    }

    public function test_the_signed_in_shopper_fills_what_the_payload_lacks(): void
    {
        $nusrat = $this->customer('1733333333', ['name' => 'Nusrat']);
        Sanctum::actingAs($nusrat);

        $this->capture(['token' => $this->token('1'), 'step' => 3])->assertNoContent();

        $lead = CheckoutLead::first();
        $this->assertNotNull($lead);
        $this->assertSame('Nusrat', $lead->name);
        $this->assertSame('1733333333', $lead->phone);
        $this->assertSame($nusrat->id, $lead->user_id);
        $this->assertSame(3, $lead->step);
    }

    public function test_unknown_products_and_bad_quantities_are_dropped_or_clamped(): void
    {
        $known = $this->product('Known Product', 100);
        $token = $this->token('1');

        $this->capture([
            'token' => $token,
            'phone' => '1712345678',
            'items' => [
                ['product_id' => 999999, 'quantity' => 1, 'price' => 100],
                ['product_id' => $known->id, 'quantity' => 0, 'price' => 100],
            ],
            'total' => -50,
        ])->assertNoContent();

        $lead = CheckoutLead::first();
        $this->assertCount(1, $lead->items);
        $this->assertSame($known->id, $lead->items[0]['product_id']);
        $this->assertSame(1, $lead->items[0]['quantity']);
        $this->assertSame('0.00', $lead->total);

        // Quantity clamp at the top end, and a long variation label truncated.
        $this->capture([
            'token' => $token,
            'phone' => '1712345678',
            'items' => [
                [
                    'product_id'      => $known->id,
                    'quantity'        => 5000,
                    'price'           => 100,
                    'variation_names' => str_repeat('x', 300),
                ],
            ],
        ])->assertNoContent();

        $lead->refresh();
        $this->assertSame(999, $lead->items[0]['quantity']);
        $this->assertSame(100, mb_strlen($lead->items[0]['variation']));

        // More than 50 lines -> only the first 50 are kept.
        $lines = array_fill(0, 60, ['product_id' => $known->id, 'quantity' => 1, 'price' => 100]);
        $this->capture(['token' => $token, 'phone' => '1712345678', 'items' => $lines])->assertNoContent();

        $lead->refresh();
        $this->assertCount(50, $lead->items);
    }

    public function test_an_empty_basket_still_saves_the_person(): void
    {
        $this->capture(['token' => $this->token('1'), 'phone' => '1712345678'])->assertNoContent();

        $lead = CheckoutLead::first();
        $this->assertNotNull($lead);
        $this->assertSame([], $lead->items);
    }

    public function test_blank_fields_and_an_empty_basket_never_erase_saved_ones(): void
    {
        $productA = $this->product('Product A', 100);
        $productB = $this->product('Product B', 200);
        $token    = $this->token('1');

        $this->capture([
            'token'   => $token,
            'phone'   => '1712345678',
            'name'    => 'Rima',
            'address' => 'House 4',
            'items'   => [
                ['product_id' => $productA->id, 'quantity' => 1, 'price' => 100],
                ['product_id' => $productB->id, 'quantity' => 1, 'price' => 200],
            ],
        ])->assertNoContent();

        $this->capture([
            'token' => $token,
            'phone' => '1712345678',
            'name'  => '   ',
            'items' => [],
        ])->assertNoContent();

        $lead = CheckoutLead::first();
        $this->assertSame('Rima', $lead->name);
        $this->assertSame('House 4', $lead->address);
        $this->assertCount(2, $lead->items);

        $this->capture([
            'token' => $token,
            'phone' => '1712345678',
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 1, 'price' => 100],
            ],
        ])->assertNoContent();

        $lead->refresh();
        $this->assertCount(1, $lead->items);
        $this->assertSame($productA->id, $lead->items[0]['product_id']);
    }

    public function test_more_than_thirty_new_rows_from_one_ip_in_an_hour_are_refused(): void
    {
        $firstToken = null;

        for ($i = 1; $i <= 31; $i++) {
            $phone = '17' . sprintf('%08d', $i);
            $token = $this->token((string) $i);
            $firstToken ??= $token;

            $this->capture(['token' => $token, 'phone' => $phone])->assertNoContent();
        }

        $this->assertSame(30, CheckoutLead::count());

        // Updating an existing token still works even though the per-IP budget is spent.
        $this->capture(['token' => $firstToken, 'phone' => '1700000001', 'step' => 2])->assertNoContent();

        $this->assertSame(30, CheckoutLead::count());
        $lead = CheckoutLead::where('token', $firstToken)->first();
        $this->assertNotNull($lead);
        $this->assertSame(2, $lead->step);
    }

    public function test_the_route_has_a_named_throttle(): void
    {
        $route = Route::getRoutes()->match(
            \Illuminate\Http\Request::create('/api/frontend/checkout-lead', 'POST')
        );

        $throttles = array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));

        $this->assertContains('throttle:120,1,checkout-lead', $throttles);
    }
}
