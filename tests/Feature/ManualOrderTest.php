<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderOutletAddress;
use App\Models\Outlet;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\User;
use App\Services\StockGuard;
use App\Support\StockPolicy;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Online Orders -> Add Order (2026-11-10): staff type in an order taken on
 * Facebook, Messenger, WhatsApp... Saving it takes the items off the branch
 * that packs the parcel straight away, under the same rules as every other
 * sale (StockGuard): refused when the branch is short while "stock cannot be
 * zero" is on, marked beyond stock while it is off. Prices always come from
 * the catalogue; staff give an order discount instead.
 */
class ManualOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Outlet $main;
    private Outlet $second;
    private Product $toner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = $this->staffMember('Staff');
        Sanctum::actingAs($this->staff);

        $this->main   = $this->branch('Main');
        $this->second = $this->branch('Second');

        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);

        $this->toner = $this->product('Toner', 150);
        $this->stock($this->toner, $this->main, 5);
        $this->stock($this->toner, $this->second, 4);

        Event::fake([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class,
            SendOnlineOrderTelegram::class, SendLowStockTelegram::class]);
    }

    private function staffMember(string $name): User
    {
        $user = User::create([
            'name' => $name, 'username' => strtolower($name) . uniqid(), 'email' => strtolower($name) . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::MANAGER);
        $user->givePermissionTo('online-orders');

        return $user;
    }

    private function branch(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => $name . ' Road, Rangpur', 'status' => Status::ACTIVE,
        ]);
    }

    private function product(string $name, float $price, int $counted = Ask::YES): Product
    {
        return Product::create([
            'name' => $name, 'slug' => strtolower($name) . uniqid(), 'sku' => strtoupper($name) . rand(100, 999), 'status' => Status::ACTIVE,
            'can_purchasable' => $counted, 'buying_price' => 100, 'selling_price' => $price, 'variation_price' => $price,
        ]);
    }

    private function stock(Product $product, Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => $outlet->id, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function held(Product $product, Outlet $outlet): int
    {
        return app(StockGuard::class)->held(Product::class, $product->id, $outlet->id);
    }

    private function switchOff(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();
    }

    /** Two Toner from Main to Rangpur by Messenger, cash on delivery: 2 x 150 + 60. */
    private function payload(array $over = []): array
    {
        return array_replace([
            'source'          => Source::MESSENGER,
            'outlet_id'       => $this->main->id,
            'order_type'      => OrderType::DELIVERY,
            'phone'           => '01712345678',
            'full_name'       => 'Rima Akter',
            'state'           => 'Rangpur',
            'thana'           => 'Rangpur Sadar',
            'address'         => 'House 12, Road 3, Dhap',
            'lines'           => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2]],
            'discount'        => 0,
            'shipping_charge' => 60,
            'paid'            => false,
            'note'            => 'Deliver after 5pm',
            'total'           => 360,
        ], $over);
    }

    private function place(array $over = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/online-order', $this->payload($over), $headers);
    }

    public function test_an_order_from_messenger_takes_the_stock_off_the_packing_branch(): void
    {
        $id = $this->place()->assertCreated()->json('data.id');

        $order = Order::findOrFail($id);
        $this->assertSame(Source::MESSENGER, $order->source);
        $this->assertSame(OrderType::DELIVERY, $order->order_type);
        $this->assertSame(OrderStatus::CONFIRMED, $order->status);
        $this->assertSame(PaymentStatus::UNPAID, $order->payment_status);
        $this->assertSame(Ask::YES, $order->active);
        $this->assertSame($this->main->id, $order->outlet_id);
        $this->assertSame($this->staff->id, $order->created_by_id);
        $this->assertSame('Deliver after 5pm', $order->staff_note);
        $this->assertEquals(300, $order->subtotal);
        $this->assertEquals(60, $order->shipping_charge);
        $this->assertEquals(360, $order->total);
        $this->assertSame(PaymentGateway::where('slug', 'cashondelivery')->value('id'), $order->payment_method);
        $this->assertSame(date('dmy') . $order->id, $order->order_serial_no);

        $this->assertSame(3, $this->held($this->toner, $this->main));
        $this->assertSame(4, $this->held($this->toner, $this->second), 'only the packing branch gives up stock');

        $line = Stock::where('model_type', Order::class)->where('model_id', $order->id)->sole();
        $this->assertSame(Status::ACTIVE, $line->status);
        $this->assertEquals(-2, $line->quantity);
        $this->assertEquals(150, $line->price);
    }

    /**
     * The owner's rule (2026-11-10): the stock goes down at the branch that
     * packs the order - read back the way the shop sees it: the Stock page's
     * per-branch column and the till's product grid at each branch.
     */
    public function test_the_stock_page_and_the_till_see_only_the_packing_branch_go_down(): void
    {
        Permission::findOrCreate('stock', 'sanctum');
        Permission::findOrCreate('pos', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff->givePermissionTo(['stock', 'pos']);

        $this->place(['outlet_id' => $this->second->id])->assertCreated();

        $row = collect($this->getJson('/api/admin/stock?paginate=0')->assertOk()->json('data'))->firstWhere('product_id', $this->toner->id);
        $this->assertSame(['Main' => 5, 'Second' => 2], collect($row['outlet_stocks'])->pluck('quantity', 'outlet_name')->all(),
            'only the packing branch gives up stock, and nothing lands on the unassigned pool');
        $this->assertSame(7, (int) $row['stock']);

        $till = fn(Outlet $outlet) => collect($this->getJson('/api/admin/product/pos-products?paginate=0&status=' . Status::ACTIVE . '&outlet_id=' . $outlet->id)
            ->assertOk()->json('data'))->firstWhere('id', $this->toner->id)['stock'];
        $this->assertSame(5, $till($this->main));
        $this->assertSame(2, $till($this->second), 'the till at the packing branch can no longer sell the parcel\'s units');
    }

    public function test_a_size_comes_off_that_size_at_the_packing_branch(): void
    {
        $wash  = $this->product('Body Wash', 0);
        $size  = ProductAttribute::create(['name' => 'Size']);
        $sizes = [];
        foreach (['250ml' => 'WASH250', '500ml' => 'WASH500'] as $option => $sku) {
            $sizes[$option] = ProductVariation::create([
                'product_id' => $wash->id, 'product_attribute_id' => $size->id, 'price' => 300, 'sku' => $sku,
                'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $size->id, 'name' => $option])->id,
            ]);
            foreach ([$this->main, $this->second] as $outlet) {
                Stock::create([
                    'product_id' => $wash->id, 'outlet_id' => $outlet->id, 'model_type' => Product::class, 'model_id' => $wash->id,
                    'item_type' => ProductVariation::class, 'item_id' => $sizes[$option]->id, 'quantity' => 4, 'status' => Status::ACTIVE,
                ]);
            }
        }
        $guard = app(StockGuard::class);

        $id = $this->place([
            'lines' => [['product_id' => $wash->id, 'variation_id' => $sizes['250ml']->id, 'quantity' => 3]], 'total' => 960,
        ])->assertCreated()->json('data.id');

        $this->assertSame(1, $guard->held(ProductVariation::class, $sizes['250ml']->id, $this->main->id));
        $this->assertSame(4, $guard->held(ProductVariation::class, $sizes['250ml']->id, $this->second->id));
        $this->assertSame(4, $guard->held(ProductVariation::class, $sizes['500ml']->id, $this->main->id));
        $this->assertSame('250ml', Stock::where('model_type', Order::class)->where('model_id', $id)->value('variation_names'));
    }

    public function test_a_branch_short_of_stock_refuses_the_order_and_writes_nothing(): void
    {
        $users = User::count();

        $this->place(['lines' => [['product_id' => $this->toner->id, 'quantity' => 6]], 'total' => 960])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.stock_not_enough', ['name' => 'Toner', 'branch' => 'Main', 'left' => 5]));

        $this->assertSame(0, Order::count());
        $this->assertSame($users, User::count(), 'a refused order creates no customer either');
        $this->assertSame(5, $this->held($this->toner, $this->main));
    }

    public function test_two_lines_of_the_same_item_count_as_one_demand(): void
    {
        $this->place([
            'lines' => [
                ['product_id' => $this->toner->id, 'quantity' => 3],
                ['product_id' => $this->toner->id, 'quantity' => 3],
            ],
            'total' => 960,
        ])->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_with_the_switch_off_the_order_goes_through_marked_beyond_stock(): void
    {
        $this->switchOff();

        $id = $this->place(['lines' => [['product_id' => $this->toner->id, 'quantity' => 7]], 'total' => 1110])
            ->assertCreated()->json('data.id');

        $this->assertSame(-2, $this->held($this->toner, $this->main));
        $this->assertSame(2, (int) Stock::where('model_type', Order::class)->where('model_id', $id)->value('beyond_stock'));
    }

    public function test_an_uncounted_product_is_never_refused(): void
    {
        $gift = $this->product('Gift', 50, Ask::NO);

        $this->place(['lines' => [['product_id' => $gift->id, 'quantity' => 3]], 'total' => 210])->assertCreated();
    }

    public function test_cancelling_it_puts_the_stock_back(): void
    {
        $id = $this->place()->assertCreated()->json('data.id');
        $this->assertSame(3, $this->held($this->toner, $this->main));

        $this->postJson('/api/admin/online-order/change-status/' . $id, [
            'status' => OrderStatus::CANCELED, 'reason' => 'Customer changed their mind',
        ])->assertOk();

        $this->assertSame(5, $this->held($this->toner, $this->main), 'back to the branch that packed it');
        $this->assertSame(4, $this->held($this->toner, $this->second), 'and to no other');
    }

    public function test_prices_come_from_the_catalogue_including_a_running_offer(): void
    {
        $this->toner->update(['discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDay()]);

        // 2 x 135 + 60 - 30 discount
        $id = $this->place(['discount' => 30, 'total' => 300, 'lines' => [[
            'product_id' => $this->toner->id, 'quantity' => 2, 'price' => 1, // a sent price is ignored
        ]]])->assertCreated()->json('data.id');

        $order = Order::findOrFail($id);
        $this->assertEquals(270, $order->subtotal);
        $this->assertEquals(30, $order->discount);
        $this->assertEquals(300, $order->total);
        $this->assertEquals(135, Stock::where('model_type', Order::class)->where('model_id', $id)->value('price'));
    }

    public function test_a_total_the_staff_did_not_see_is_refused(): void
    {
        $this->place(['total' => 999])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.manual_order_total_changed'));

        $this->assertSame(0, Order::count());
    }

    public function test_a_discount_above_the_subtotal_is_refused(): void
    {
        $this->place(['discount' => 301, 'total' => 0])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.manual_order_discount_too_big'));

        $this->assertSame(0, Order::count());
    }

    public static function badLines(): array
    {
        return [
            'quantity 0'          => [['quantity' => 0]],
            'fractional quantity' => [['quantity' => 1.5]],
            'negative quantity'   => [['quantity' => -1]],
            'unknown product'     => [['product_id' => 999999]],
        ];
    }

    #[DataProvider('badLines')]
    public function test_bad_lines_are_refused(array $line): void
    {
        $this->place(['lines' => [$line + ['product_id' => $this->toner->id, 'quantity' => 1]]])->assertStatus(422);

        $this->assertSame(0, Order::count());
        $this->assertSame(5, $this->held($this->toner, $this->main));
    }

    public function test_a_variation_of_another_product_is_refused(): void
    {
        $other     = $this->product('Serum', 400);
        $size      = ProductAttribute::create(['name' => 'Size']);
        $variation = ProductVariation::create([
            'product_id' => $other->id, 'product_attribute_id' => $size->id, 'price' => 400, 'sku' => 'SERUM50',
            'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $size->id, 'name' => '50ml'])->id,
        ]);

        $this->place(['lines' => [['product_id' => $this->toner->id, 'variation_id' => $variation->id, 'quantity' => 1]], 'total' => 210])
            ->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_a_product_taken_off_sale_is_refused(): void
    {
        $this->toner->update(['status' => Status::INACTIVE]);

        $this->place()->assertStatus(422)->assertJsonPath('message', trans('all.message.product_not_available'));

        $this->assertSame(0, Order::count());
    }

    public function test_a_channel_that_is_not_a_manual_one_is_refused(): void
    {
        $this->place(['source' => Source::WEB])->assertStatus(422)->assertJsonValidationErrors('source');
    }

    public function test_a_bad_phone_number_is_refused(): void
    {
        $this->place(['phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_delivery_needs_a_district_and_an_address(): void
    {
        $this->place(['state' => '', 'address' => ''])->assertStatus(422)->assertJsonValidationErrors(['state', 'address']);
    }

    public function test_a_new_number_becomes_a_guest_customer(): void
    {
        $id = $this->place(['phone' => '+880 1712-345678'])->assertCreated()->json('data.id');

        $customer = Order::findOrFail($id)->user;
        $this->assertSame('Rima Akter', $customer->name);
        $this->assertSame('1712345678', $customer->phone);
        $this->assertSame('+880', $customer->country_code);
        $this->assertSame(Ask::YES, (int) $customer->is_guest);
        $this->assertTrue($customer->hasRole(EnumRole::CUSTOMER));
    }

    public function test_a_known_number_reuses_the_customer_and_prefers_a_real_account(): void
    {
        $guest = User::create([
            'name' => 'Rima (guest)', 'username' => 'rimaguest', 'phone' => '1712345678', 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $guest->assignRole(EnumRole::CUSTOMER);
        $account = User::create([
            'name' => 'Rima', 'username' => 'rima', 'phone' => '01712345678', 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $account->assignRole(EnumRole::CUSTOMER);
        $users = User::count();

        $id = $this->place()->assertCreated()->json('data.id');

        $this->assertSame($account->id, Order::findOrFail($id)->user_id);
        $this->assertSame($users, User::count());
    }

    public function test_a_staff_members_number_is_not_taken_as_the_customer(): void
    {
        $this->staff->update(['phone' => '1712345678', 'country_code' => '+880']);

        $id = $this->place()->assertCreated()->json('data.id');

        $this->assertNotSame($this->staff->id, Order::findOrFail($id)->user_id);
    }

    public function test_delivery_orders_keep_the_typed_address(): void
    {
        $id = $this->place(['phone' => '০১৭১২৩৪৫৬৭৮'])->assertCreated()->json('data.id');

        $addresses = OrderAddress::where('order_id', $id)->orderBy('address_type')->get();
        $this->assertSame([AddressType::SHIPPING, AddressType::BILLING], $addresses->pluck('address_type')->sort()->values()->all());
        foreach ($addresses as $address) {
            $this->assertSame('Rima Akter', $address->full_name);
            $this->assertSame('1712345678', $address->phone);
            $this->assertSame('+880', $address->country_code);
            $this->assertSame('Bangladesh', $address->country);
            $this->assertSame('Rangpur', $address->state);
            $this->assertSame('House 12, Road 3, Dhap', $address->address);
        }
    }

    public function test_pick_up_orders_carry_no_delivery_charge_and_the_branch_address(): void
    {
        $id = $this->place([
            'order_type' => OrderType::PICK_UP, 'state' => null, 'address' => null, 'shipping_charge' => 60, 'total' => 300,
        ])->assertCreated()->json('data.id');

        $order = Order::findOrFail($id);
        $this->assertEquals(0, $order->shipping_charge);
        $this->assertEquals(300, $order->total);
        $this->assertSame('Main', OrderOutletAddress::where('order_id', $id)->value('name'));
        $this->assertSame(0, OrderAddress::where('order_id', $id)->count());
    }

    public function test_a_paid_in_advance_order_is_marked_paid(): void
    {
        $id = $this->place(['paid' => true])->assertCreated()->json('data.id');

        $this->assertSame(PaymentStatus::PAID, Order::findOrFail($id)->payment_status);
    }

    public function test_the_customer_and_the_shop_chat_hear_about_it(): void
    {
        $id = $this->place()->assertCreated()->json('data.id');

        Event::assertDispatched(SendOrderSms::class, fn($event) => $event->info['order_id'] === $id
            && (int) $event->info['status'] === OrderStatus::CONFIRMED);
        Event::assertDispatched(SendOnlineOrderTelegram::class, fn($event) => $event->info['order_id'] === $id);
    }

    public function test_staff_without_the_permission_get_403(): void
    {
        $clerk = User::create([
            'name' => 'Clerk', 'username' => 'clerk', 'email' => 'clerk@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $clerk->assignRole(EnumRole::MANAGER);
        Sanctum::actingAs($clerk);

        $this->place()->assertForbidden();
        $this->assertSame(0, Order::count());
    }

    public function test_branch_limited_staff_cannot_pack_from_another_branch(): void
    {
        $limited = $this->staffMember('Limited');
        $limited->outlets()->sync([$this->second->id]);
        Sanctum::actingAs($limited);

        $this->place()->assertForbidden();
        $this->assertSame(5, $this->held($this->toner, $this->main));
    }

    public function test_a_resent_order_is_not_booked_twice(): void
    {
        $headers = ['X-Idempotency-Key' => 'manual-order-test-1'];

        $first  = $this->place([], $headers)->assertCreated()->json('data.id');
        $second = $this->place([], $headers)->assertSuccessful()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::count());
        $this->assertSame(3, $this->held($this->toner, $this->main));
    }

    /** Steadfast Courier switched on, answering every parcel with a consignment. */
    private function steadfastOn(?array $refusal = null): void
    {
        Settings::group('steadfast')->set([
            'steadfast_status'     => Ask::YES,
            'steadfast_api_key'    => \App\Services\SteadfastCourier::seal('KEY-123'),
            'steadfast_secret_key' => \App\Services\SteadfastCourier::seal('SECRET-456'),
        ]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['portal.packzy.com/api/v1/create_order' => $refusal
            ? \Illuminate\Support\Facades\Http::response($refusal, 400)
            : \Illuminate\Support\Facades\Http::response(['status' => 200, 'consignment' => ['consignment_id' => 555, 'tracking_code' => 'TRACK1']], 200)]);
    }

    public function test_an_added_delivery_order_is_booked_with_steadfast_as_it_is_saved(): void
    {
        $this->steadfastOn();

        $response = $this->place()->assertCreated();

        $order = Order::findOrFail($response->json('data.id'));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(fn($request) => $request['invoice'] === $order->order_serial_no
            && $request['recipient_name'] === 'Rima Akter'
            && $request['recipient_phone'] === '01712345678'
            && $request['recipient_address'] === 'House 12, Road 3, Dhap, Rangpur Sadar, Rangpur'
            && $request['cod_amount'] === 360
            && $request['item_description'] === 'Toner x 2');

        $response->assertJsonPath('data.steadfast.status', 'booked')
            ->assertJsonPath('data.steadfast.consignment_id', '555');
        $this->assertDatabaseHas('steadfast_parcels', ['order_id' => $order->id, 'tracking_code' => 'TRACK1']);
    }

    public function test_an_added_order_already_paid_asks_the_rider_for_nothing(): void
    {
        $this->steadfastOn();

        $this->place(['paid' => true])->assertCreated();

        \Illuminate\Support\Facades\Http::assertSent(fn($request) => $request['cod_amount'] === 0);
    }

    public function test_an_added_pick_up_order_is_not_sent_to_steadfast(): void
    {
        $this->steadfastOn();

        $this->place(['order_type' => OrderType::PICK_UP, 'shipping_charge' => 0, 'total' => 300])->assertCreated();

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_steadfast_refusing_the_parcel_does_not_undo_the_added_order(): void
    {
        $this->steadfastOn(['message' => 'Insufficient balance']);

        $response = $this->place()->assertCreated();

        $response->assertJsonPath('data.steadfast.status', 'failed')
            ->assertJsonPath('data.steadfast.error', 'Insufficient balance');
        $this->assertSame(3, $this->held($this->toner, $this->main));
    }

    /** Thana (2026-11-15): a delivery order staff type in names the thana of its district. */
    public function test_a_delivery_order_needs_a_thana_of_its_district_and_keeps_it(): void
    {
        $this->place(['thana' => ''])->assertStatus(422)->assertJsonValidationErrors(['thana']);
        // Mirpur is a thana of Dhaka.
        $this->place(['thana' => 'Mirpur'])->assertStatus(422)->assertJsonValidationErrors(['thana']);
        $this->assertSame(0, Order::count());

        $id = $this->place(['thana' => 'Kotwali'])->assertCreated()->json('data.id');

        $this->assertSame(['Kotwali', 'Kotwali'], OrderAddress::where('order_id', $id)->orderBy('id')->pluck('city')->all());
    }

    public function test_a_pick_up_order_needs_no_thana(): void
    {
        $this->place(['order_type' => OrderType::PICK_UP, 'thana' => null, 'state' => null, 'address' => null, 'shipping_charge' => 0, 'total' => 300])
            ->assertCreated();
    }
}
