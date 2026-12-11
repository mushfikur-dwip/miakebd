<?php

namespace Tests\Feature;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Orders staff type in from Facebook, Messenger, WhatsApp and the like
 * (2026-11-10). They are stored with their channel in orders.source and
 * carry the staff member who entered them and a note. Since 2026-11-21 Meta
 * hears of them as chat or phone sales, with the customer's details only -
 * never the admin browser's, which would credit and retarget the shop's
 * staff (ManualOrderMetaTest). TikTok still never does.
 */
class ManualOrderChannelTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'      => '1234567890123456',
            'services.meta_pixel.token'   => 'meta-token',
            'services.tiktok_pixel.id'    => 'TIKTOKPIXEL1',
            'services.tiktok_pixel.token' => 'tt-token',
        ]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = User::create([
            'name' => 'Staff', 'username' => 'staff', 'email' => 'staff@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo('online-orders');
    }

    /** Written the way ManualOrderService writes one: order, lines and address in one transaction. */
    private function order(int $source): Order
    {
        $customer = User::create([
            'name' => 'Rima Akter', 'username' => 'rima' . uniqid(), 'phone' => '1711111111', 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $product = Product::create([
            'name' => 'Toner', 'slug' => 'toner-' . uniqid(), 'sku' => 'TONER' . uniqid(), 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);

        return DB::transaction(function () use ($customer, $product, $source) {
            $order = Order::create([
                'user_id' => $customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1060,
                'discount' => 0, 'tax' => 0, 'shipping_charge' => 60, 'status' => OrderStatus::CONFIRMED,
                'payment_status' => PaymentStatus::UNPAID, 'source' => $source,
                'payment_method' => PaymentGateway::CASH_ON_DELIVERY, 'active' => Ask::YES, 'order_datetime' => now(),
                'created_by_id' => $this->staff->id, 'staff_note' => 'Deliver after 5pm',
            ]);

            Stock::create([
                'product_id' => $product->id, 'model_type' => Order::class, 'model_id' => $order->id,
                'item_type' => Product::class, 'item_id' => $product->id, 'variation_names' => '', 'sku' => $product->sku,
                'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
                'status' => Status::ACTIVE,
            ]);

            OrderAddress::create([
                'order_id' => $order->id, 'user_id' => $customer->id, 'address_type' => AddressType::SHIPPING,
                'full_name' => 'Rima Akter', 'phone' => '1711111111', 'country_code' => '+880', 'country' => 'Bangladesh',
                'address' => 'House 1', 'state' => 'Rangpur',
            ]);

            return $order;
        });
    }

    public function test_every_channel_is_a_manual_source_and_the_website_is_not(): void
    {
        $this->assertSame(
            [Source::FACEBOOK, Source::MESSENGER, Source::WHATSAPP, Source::INSTAGRAM, Source::PHONE, Source::OTHER],
            Source::MANUAL
        );
        $this->assertSame([20, 25, 30, 35, 40, 45], Source::MANUAL);

        $this->assertTrue((new Order(['source' => Source::WHATSAPP]))->isManual());
        $this->assertFalse((new Order(['source' => Source::WEB]))->isManual());
        $this->assertFalse((new Order(['source' => Source::POS]))->isManual());
        $this->assertFalse((new Order())->isManual());
    }

    public function test_a_manual_order_reaches_meta_as_a_chat_sale_and_never_tiktok(): void
    {
        $this->order(Source::MESSENGER);

        $this->assertSame(1, DB::table('meta_events')->count());
        $this->assertSame('chat', json_decode(DB::table('meta_events')->value('payload'), true)['action_source']);
        $this->assertSame(0, DB::table('tiktok_events')->count());
    }

    public function test_a_website_order_still_is(): void
    {
        // The control: the same order from the website is a website sale, so
        // the test above proves the channel decided it.
        $this->order(Source::WEB);

        $this->assertSame(1, DB::table('meta_events')->count());
        $this->assertSame('website', json_decode(DB::table('meta_events')->value('payload'), true)['action_source']);
    }

    public function test_the_admin_order_names_its_channel_and_who_entered_it(): void
    {
        $order = $this->order(Source::MESSENGER);
        Sanctum::actingAs($this->staff);

        $data = $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()->json('data');

        $this->assertTrue($data['is_manual']);
        $this->assertSame('Messenger', $data['channel_name']);
        $this->assertSame('Staff', $data['created_by_name']);
        $this->assertSame('Deliver after 5pm', $data['staff_note']);
    }

    public function test_a_website_order_has_no_channel_name(): void
    {
        $order = $this->order(Source::WEB);
        Sanctum::actingAs($this->staff);

        $data = $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()->json('data');

        $this->assertFalse($data['is_manual']);
        $this->assertSame('', $data['channel_name']);
    }
}
