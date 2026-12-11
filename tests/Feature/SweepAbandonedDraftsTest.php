<?php

namespace Tests\Feature;

use App\Console\Commands\SweepAbandonedDrafts;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\CapturePaymentNotification;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ScheduleFallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Checkout writes the order row before the payment and only activates it when
 * the payment comes back, so every abandoned checkout leaves an INACTIVE row
 * with its stock lines and its address behind. That was only ever cleared on
 * the same shopper's NEXT checkout, so a shopper who never comes back leaves
 * theirs for ever. orders:sweep-drafts does it shop-wide - and must not touch
 * anything that is not an abandoned draft.
 */
class SweepAbandonedDraftsTest extends TestCase
{
    use RefreshDatabase;

    private User $shopper;
    private Product $product;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopper = User::create([
            'name'         => 'Rima',
            'username'     => 'rima',
            'email'        => 'rima@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '1711000000',
            'is_guest'     => Ask::NO,
        ]);

        $this->product = Product::create([
            'name'            => 'Serum',
            'slug'            => 'serum',
            'sku'             => 'SERUM1',
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 500,
            'variation_price' => 500,
        ]);
    }

    /** An order row, aged by hand: created_at is what the sweeper reads. */
    private function order(array $attributes, int $daysOld = 4): Order
    {
        $order = Order::create($attributes + [
            'order_serial_no' => 'ORD-' . ++$this->sequence,
            'user_id'         => $this->shopper->id,
            'subtotal'        => 500,
            'total'           => 500,
            'order_type'      => OrderType::DELIVERY,
            'status'          => OrderStatus::PENDING,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => now()->subDays($daysOld),
            'source'          => Source::WEB,
            'active'          => Ask::NO,
        ]);

        Order::where('id', $order->id)->update(['created_at' => now()->subDays($daysOld)]);

        return $order->fresh();
    }

    /** The two kinds of row the checkout leaves beside a draft. */
    private function withTrimmings(Order $order): Order
    {
        Stock::create([
            'product_id' => $this->product->id,
            'model_type' => Order::class,
            'model_id'   => $order->id,
            'item_type'  => Product::class,
            'item_id'    => $this->product->id,
            'quantity'   => -1,
            'price'      => 500,
            'status'     => Status::INACTIVE,
        ]);

        OrderAddress::create([
            'order_id'     => $order->id,
            'user_id'      => $this->shopper->id,
            'full_name'    => 'Rima',
            'country_code' => '+880',
            'phone'        => '1711000000',
            'address'      => 'Dhaka',
        ]);

        return $order;
    }

    private function sweep(array $options = []): void
    {
        Artisan::call('orders:sweep-drafts', $options);
    }

    // ------------------------------------------------------------ the sweep

    public function test_a_four_day_old_abandoned_draft_goes_with_its_stock_and_address(): void
    {
        $draft = $this->withTrimmings($this->order([]));

        $this->sweep();

        $this->assertNull(Order::find($draft->id));
        $this->assertSame(0, Stock::where(['model_type' => Order::class, 'model_id' => $draft->id])->count());
        $this->assertSame(0, OrderAddress::where('order_id', $draft->id)->count());
    }

    public function test_a_two_day_old_draft_stays(): void
    {
        $draft = $this->order([], 2);

        $this->sweep();

        $this->assertNotNull(Order::find($draft->id));
    }

    public function test_a_paid_order_stays(): void
    {
        $paid = $this->order(['payment_status' => PaymentStatus::PAID, 'active' => Ask::YES]);

        $this->sweep();

        $this->assertNotNull(Order::find($paid->id));
    }

    /** Active and unpaid until the courier hands it over: not a draft. */
    public function test_a_placed_cash_on_delivery_order_stays(): void
    {
        $cod = $this->order(['active' => Ask::YES, 'status' => OrderStatus::CONFIRMED]);

        $this->sweep();

        $this->assertNotNull(Order::find($cod->id));
    }

    public function test_a_draft_that_carries_a_transaction_stays(): void
    {
        $draft = $this->order([]);

        Transaction::create([
            'order_id'       => $draft->id,
            'user_id'        => $this->shopper->id,
            'transaction_no' => 'TRX-1',
            'amount'         => 500,
            'payment_method' => 'bkash',
            'type'           => 'payment',
            'sign'           => '-',
        ]);

        $this->sweep();

        $this->assertNotNull(Order::find($draft->id));
    }

    public function test_a_draft_that_carries_wallet_money_stays(): void
    {
        $draft = $this->order(['wallet_discount' => 500]);

        $this->sweep();

        $this->assertNotNull(Order::find($draft->id));
    }

    /**
     * The same guard the checkout's own draft deletion uses: a gateway that
     * wrote a capture row is still working on that order, and its callback
     * finds the order by id. Orders have no soft deletes, so a sweep here
     * would leave the gateway holding money with nothing to land on.
     */
    public function test_a_draft_whose_payment_is_still_in_flight_stays(): void
    {
        $draft = $this->order([]);

        CapturePaymentNotification::create([
            'order_id'   => $draft->id,
            'token'      => 'tok-1',
            'created_at' => now()->subDays(4),
        ]);

        $this->sweep();

        $this->assertNotNull(Order::find($draft->id));
    }

    public function test_a_staff_typed_order_stays(): void
    {
        $manual = $this->order(['source' => Source::WHATSAPP]);

        $this->sweep();

        $this->assertNotNull(Order::find($manual->id));
    }

    public function test_a_till_sale_stays(): void
    {
        $till = $this->order(['order_type' => OrderType::POS, 'source' => Source::POS]);

        $this->sweep();

        $this->assertNotNull(Order::find($till->id));
    }

    /**
     * A till sale that was never paid is still a till sale: POS sales are
     * reversed or corrected, never deleted.
     */
    public function test_an_unpaid_inactive_till_sale_stays(): void
    {
        $till = $this->order(['order_type' => OrderType::POS, 'source' => Source::POS, 'active' => Ask::NO]);

        $this->sweep();

        $this->assertNotNull(Order::find($till->id));
    }

    public function test_the_age_is_configurable_and_counted_from_created_at(): void
    {
        $draft = $this->order([], 2);

        $this->sweep(['--days' => 1]);

        $this->assertNull(Order::find($draft->id));
    }

    /**
     * A backlog is taken in one bounded batch, oldest first. On the
     * ScheduleFallback path (a dead cron) this runs after a shopper's page has
     * already been served, inside their PHP worker: without a cap the first
     * run would walk the whole backlog there. Tomorrow's run takes the next
     * batch.
     */
    public function test_one_run_deletes_at_most_the_run_cap_oldest_first(): void
    {
        $cap    = SweepAbandonedDrafts::MAX_PER_RUN;
        $drafts = [];

        for ($n = 0; $n < $cap + 2; $n++) {
            $drafts[] = $this->order([]);
        }

        $this->sweep();

        $this->assertSame(2, Order::query()->count(), 'one run stops at the cap');
        $this->assertSame(
            [$drafts[$cap]->id, $drafts[$cap + 1]->id],
            Order::query()->orderBy('id')->pluck('id')->all(),
            'the newest two are what is left for the next run'
        );
    }

    // ----------------------------------------------------------- plumbing

    public function test_the_sweeper_is_the_last_fallback_task(): void
    {
        $names = array_keys(ScheduleFallback::tasks());

        $this->assertSame('orders-sweep-drafts', end($names));
    }

    public function test_the_sweeper_is_scheduled_daily_under_its_own_name(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn($event) => str_contains((string) $event->command, 'orders:sweep-drafts'));

        $this->assertCount(1, $events);
        $this->assertSame('orders-sweep-drafts', $events->first()->description);
    }
}
