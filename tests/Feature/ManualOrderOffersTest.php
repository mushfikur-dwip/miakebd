<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\CampaignType;
use App\Enums\DiscountType;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderArea;
use App\Models\OrderCoupon;
use App\Models\Outlet;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Add Order offers (2026-12-11): the owner asked that an order typed in from a
 * chat gets the website's deal by itself - a running campaign's price and the
 * best coupon - and that the delivery charge says which rule it followed.
 * The server decides every figure; Place Order checks them again.
 */
class ManualOrderOffersTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private Outlet $main;
    private Product $toner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = User::create([
            'name' => 'Staff', 'username' => 'staff' . uniqid(), 'email' => 'staff' . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo('online-orders');
        Sanctum::actingAs($this->staff);

        $this->main = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => 'Main Road, Rangpur', 'status' => Status::ACTIVE,
        ]);
        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);

        $this->toner = $this->product('Toner', 150);

        // The live charges of 2026-12-11.
        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 0,
            'shipping_setup_area_wise_default_cost' => 130,
        ]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Dhaka', 'shipping_cost' => 95, 'status' => Status::ACTIVE]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'shipping_cost' => 70, 'status' => Status::ACTIVE]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'city' => 'Rangpur Sadar', 'shipping_cost' => 50, 'status' => Status::ACTIVE]);

        Event::fake([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class,
            SendOnlineOrderTelegram::class, SendLowStockTelegram::class]);
    }

    private function product(string $name, float $price): Product
    {
        $product = Product::create([
            'name' => $name, 'slug' => strtolower($name) . uniqid(), 'sku' => strtoupper($name) . rand(100, 999), 'status' => Status::ACTIVE,
            'can_purchasable' => 5, 'buying_price' => 100, 'selling_price' => $price, 'variation_price' => $price,
        ]);
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => $this->main->id, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => 50, 'status' => Status::ACTIVE,
        ]);

        return $product;
    }

    private function campaign(string $name, float $special, array $over = []): Campaign
    {
        $campaign = Campaign::create(array_replace([
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)) . uniqid(), 'type' => CampaignType::FLASH,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'status' => Status::ACTIVE,
        ], $over));
        CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => $this->toner->id, 'special_price' => $special]);

        return $campaign;
    }

    private function coupon(string $code, float $discount, int $type, array $over = []): Coupon
    {
        return Coupon::create(array_replace([
            'name' => $code . ' offer', 'code' => $code, 'discount' => $discount, 'discount_type' => $type,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(),
            'minimum_order' => 0, 'maximum_discount' => 1000, 'limit_per_user' => 5,
        ], $over));
    }

    private function quote(array $over = []): array
    {
        return $this->postJson('/api/admin/online-order/quote', array_replace([
            'order_type' => OrderType::DELIVERY,
            'outlet_id'  => $this->main->id,
            'state'      => 'Rangpur',
            'thana'      => 'Rangpur Sadar',
            'phone'      => '01712345678',
            'lines'      => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2]],
        ], $over))->assertOk()->json('data');
    }

    /** Two Toner to Rangpur Sadar: 2 x 150 + 50. */
    private function place(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/online-order', array_replace([
            'source'          => Source::MESSENGER,
            'outlet_id'       => $this->main->id,
            'order_type'      => OrderType::DELIVERY,
            'phone'           => '01712345678',
            'full_name'       => 'Rima Akter',
            'state'           => 'Rangpur',
            'thana'           => 'Rangpur Sadar',
            'address'         => 'House 12, Dhap',
            'lines'           => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2]],
            'discount'        => 0,
            'shipping_charge' => 50,
            'paid'            => false,
            'total'           => 350,
        ], $over));
    }

    // ---- Delivery rule -------------------------------------------------

    public function test_the_quote_names_the_delivery_rule(): void
    {
        $rule = fn(array $where) => $this->quote($where);

        $sadar = $rule([]);
        $this->assertEquals(50, $sadar['shipping_charge']);
        $this->assertSame(['kind' => 'thana', 'area' => 'Rangpur Sadar'], $sadar['shipping_rule']);

        $kotwali = $rule(['thana' => 'Kotwali']);
        $this->assertEquals(70, $kotwali['shipping_charge']);
        $this->assertSame(['kind' => 'district', 'area' => 'Rangpur'], $kotwali['shipping_rule']);

        $dhaka = $rule(['state' => 'Dhaka', 'thana' => 'Mirpur']);
        $this->assertEquals(95, $dhaka['shipping_charge']);
        $this->assertSame(['kind' => 'district', 'area' => 'Dhaka'], $dhaka['shipping_rule']);

        $sylhet = $rule(['state' => 'Sylhet', 'thana' => 'Kotwali']);
        $this->assertEquals(130, $sylhet['shipping_charge']);
        $this->assertSame(['kind' => 'default', 'area' => null], $sylhet['shipping_rule']);

        $nowhere = $rule(['state' => null, 'thana' => null]);
        $this->assertEquals(130, $nowhere['shipping_charge']);
        $this->assertSame(['kind' => 'default', 'area' => null], $nowhere['shipping_rule']);

        $pickUp = $rule(['order_type' => OrderType::PICK_UP]);
        $this->assertEquals(0, $pickUp['shipping_charge']);
        $this->assertSame(['kind' => 'none', 'area' => null], $pickUp['shipping_rule']);
    }

    // ---- Campaign prices -----------------------------------------------

    public function test_a_running_campaign_price_is_used_when_it_is_lower(): void
    {
        $this->campaign('Winter Sale', 120);

        $line = $this->quote()['lines'][0];
        $this->assertEquals(120, $line['price']);
        $this->assertEquals(150, $line['old_price']);
        $this->assertSame('Winter Sale', $line['campaign']);

        // 2 x 120 + 50
        $id = $this->place(['total' => 290])->assertCreated()->json('data.id');
        $order = Order::findOrFail($id);
        $this->assertEquals(240, $order->subtotal);
        $this->assertEquals(290, $order->total);
        $this->assertEquals(120, Stock::where('model_type', Order::class)->where('model_id', $id)->value('price'));
    }

    public function test_a_campaign_is_ignored_when_it_is_higher_zero_or_not_running(): void
    {
        // A 10% product offer makes the website price 135: a 140 campaign is no deal.
        $this->toner->update(['discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDay()]);
        $campaign = $this->campaign('Winter Sale', 140);
        $line     = $this->quote()['lines'][0];
        $this->assertEquals(135, $line['price']);
        $this->assertNull($line['campaign']);

        CampaignProduct::where('campaign_id', $campaign->id)->update(['special_price' => 0]);
        $this->assertEquals(135, $this->quote()['lines'][0]['price'], 'a blank special price is not free');

        CampaignProduct::where('campaign_id', $campaign->id)->update(['special_price' => 100]);
        $campaign->update(['ends_at' => now()->subMinute()]);
        $this->assertEquals(135, $this->quote()['lines'][0]['price'], 'an ended campaign');

        $campaign->update(['ends_at' => now()->addDay(), 'status' => Status::INACTIVE]);
        $this->assertEquals(135, $this->quote()['lines'][0]['price'], 'a campaign switched off');
    }

    public function test_two_running_campaigns_give_the_lowest_price(): void
    {
        $this->campaign('Winter Sale', 130);
        $this->campaign('Flash Friday', 110);

        $line = $this->quote()['lines'][0];
        $this->assertEquals(110, $line['price']);
        $this->assertSame('Flash Friday', $line['campaign']);
    }

    public function test_the_search_shows_the_campaign_price(): void
    {
        $this->campaign('Winter Sale', 120);

        $item = $this->getJson('/api/admin/online-order/items?q=Toner&outlet_id=' . $this->main->id)->assertOk()->json('data.0');
        $this->assertEquals(120, $item['price']);
        $this->assertEquals(150, $item['old_price']);
        $this->assertSame('Winter Sale', $item['campaign']);
    }

    // ---- Coupons -------------------------------------------------------

    public function test_the_quote_picks_the_coupon_that_saves_most(): void
    {
        $this->coupon('TENOFF', 10, DiscountType::PERCENTAGE, ['maximum_discount' => 100]);
        $fifty = $this->coupon('FIFTY', 50, DiscountType::FIXED);

        // Subtotal 300: 10% is 30, the fixed 50 saves more.
        $quote = $this->quote();
        $this->assertSame($fifty->id, $quote['coupon']['id']);
        $this->assertSame('FIFTY', $quote['coupon']['code']);
        $this->assertEquals(50, $quote['coupon']['amount']);
        $this->assertSame(['FIFTY', 'TENOFF'], array_column($quote['coupons'], 'code'));
        $this->assertSame([true, true], array_column($quote['coupons'], 'usable'));

        // Subtotal 1500: 10% is 150, capped at 100 - still more than 50.
        $big = $this->quote(['lines' => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 10]]]);
        $this->assertSame('TENOFF', $big['coupon']['code']);
        $this->assertEquals(100, $big['coupon']['amount']);
    }

    public function test_a_coupon_below_its_minimum_or_outside_its_dates_is_not_picked(): void
    {
        $this->coupon('BIGBASKET', 100, DiscountType::FIXED, ['minimum_order' => 500]);
        $this->coupon('NEXTMONTH', 200, DiscountType::FIXED, ['start_date' => now()->addMonth(), 'end_date' => now()->addMonths(2)]);
        $this->coupon('LASTWEEK', 200, DiscountType::FIXED, ['start_date' => now()->subWeeks(2), 'end_date' => now()->subWeek()]);

        $this->coupon('TEN', 10, DiscountType::FIXED);

        $quote = $this->quote();
        $this->assertSame('TEN', $quote['coupon']['code']);
        $this->assertSame(['TEN', 'BIGBASKET'], array_column($quote['coupons'], 'code'), 'usable first; coupons outside their dates are not offered');
        $quote['coupons'] = array_slice($quote['coupons'], 1);
        $this->assertFalse($quote['coupons'][0]['usable']);
        $this->assertSame('minimum_order', $quote['coupons'][0]['reason']);
        $this->assertEquals(500, $quote['coupons'][0]['minimum_order']);
    }

    public function test_the_limit_counts_every_account_on_the_phone(): void
    {
        $coupon = $this->coupon('ONCE', 50, DiscountType::FIXED, ['limit_per_user' => 1]);

        // First order: a new number becomes a guest customer and uses the coupon.
        $this->place(['coupon_id' => $coupon->id, 'total' => 300])->assertCreated();
        $this->assertSame(1, OrderCoupon::count());

        // The same person later signs up on the website: a second row on the number.
        $account = User::create([
            'name' => 'Rima', 'username' => 'rima' . uniqid(), 'email' => 'rima@example.test', 'phone' => '1712345678',
            'country_code' => '+880', 'password' => bcrypt('x'), 'status' => Status::ACTIVE, 'is_guest' => 10,
        ]);
        $account->assignRole(EnumRole::CUSTOMER);

        $quote = $this->quote();
        $this->assertNull($quote['coupon']);
        $this->assertFalse($quote['coupons'][0]['usable']);
        $this->assertSame('limit', $quote['coupons'][0]['reason']);

        $this->place(['coupon_id' => $coupon->id, 'total' => 300])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.coupon_limit_exceeded'));
        $this->assertSame(1, Order::count());
    }

    public function test_staff_can_choose_another_coupon_or_none(): void
    {
        $twenty = $this->coupon('TWENTY', 20, DiscountType::FIXED);
        $this->coupon('FIFTY', 50, DiscountType::FIXED);

        $this->assertSame('TWENTY', $this->quote(['coupon_id' => $twenty->id])['coupon']['code']);
        $this->assertNull($this->quote(['coupon_id' => 0])['coupon']);
        $this->assertSame('FIFTY', $this->quote(['coupon_id' => null])['coupon']['code']);
    }

    public function test_a_chosen_coupon_that_no_longer_qualifies_is_dropped(): void
    {
        $big = $this->coupon('BIGBASKET', 100, DiscountType::FIXED, ['minimum_order' => 500]);

        $this->assertSame('BIGBASKET', $this->quote([
            'coupon_id' => $big->id,
            'lines'     => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 4]],
        ])['coupon']['code']);

        // Staff take two Toner off: 300 is below the 500 minimum.
        $this->assertNull($this->quote(['coupon_id' => $big->id])['coupon']);
    }

    public function test_placing_with_a_coupon_records_it_and_adds_it_to_the_discount(): void
    {
        $coupon = $this->coupon('FIFTY', 50, DiscountType::FIXED);

        // 300 - 50 coupon - 20 staff discount + 50 delivery
        $id = $this->place(['coupon_id' => $coupon->id, 'discount' => 20, 'total' => 280])->assertCreated()->json('data.id');

        $order = Order::findOrFail($id);
        $this->assertEquals(70, $order->discount);
        $this->assertEquals(280, $order->total);

        $row = OrderCoupon::where('order_id', $id)->firstOrFail();
        $this->assertSame($coupon->id, $row->coupon_id);
        $this->assertSame($order->user_id, $row->user_id);
        $this->assertEquals(50, $row->discount);
    }

    public function test_an_expired_coupon_is_refused_at_place_order(): void
    {
        $coupon = $this->coupon('FIFTY', 50, DiscountType::FIXED);
        $coupon->update(['end_date' => now()->subMinute()]);

        $this->place(['coupon_id' => $coupon->id, 'total' => 300])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.coupon_date_expired'));

        $this->assertSame(0, Order::count());
        $this->assertSame(0, OrderCoupon::count());
    }

    public function test_a_coupon_below_its_minimum_is_refused_at_place_order(): void
    {
        $coupon = $this->coupon('BIGBASKET', 100, DiscountType::FIXED, ['minimum_order' => 500]);

        $this->place(['coupon_id' => $coupon->id, 'total' => 250])->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_coupon_plus_discount_above_the_subtotal_is_refused(): void
    {
        $coupon = $this->coupon('FIFTY', 50, DiscountType::FIXED);

        $this->place(['coupon_id' => $coupon->id, 'discount' => 260, 'total' => 40])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.manual_order_discount_too_big'));
        $this->assertSame(0, Order::count());
    }

    public function test_an_order_without_coupon_id_takes_no_coupon(): void
    {
        // A page opened before this release sends no coupon_id at all.
        $this->coupon('FIFTY', 50, DiscountType::FIXED);

        $id = $this->place()->assertCreated()->json('data.id');
        $this->assertEquals(0, Order::findOrFail($id)->discount);
        $this->assertSame(0, OrderCoupon::count());
    }
}
