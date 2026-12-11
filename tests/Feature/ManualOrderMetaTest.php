<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Services\MetaConversionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Orders staff type in from a chat or a call (Online Orders -> Add Order)
 * reach Meta as the sales they are (owner's yes, 2026-11-21).
 *
 * The shop's Messages ads end in exactly these sales, and Meta credited them
 * nothing while it never heard of them. Each goes as a Purchase with
 * action_source chat / phone_call / other - never website - and with the
 * customer's details alone: the request is the staff member's, and its IP,
 * browser and pixel cookies would credit and retarget the shop's own staff.
 */
class ManualOrderMetaTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private User $staff;
    private Outlet $main;
    private Product $toner;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'      => '1234567890123456',
            'services.meta_pixel.token'   => 'meta-token',
            'services.tiktok_pixel.id'    => 'DAS4C9RC77U88MSO82I0',
            'services.tiktok_pixel.token' => 'tt-token',
        ]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = User::create([
            'name' => 'Shop Staff', 'username' => 'staff' . uniqid(), 'email' => 'staff@example.test',
            'phone' => '1999999999', 'country_code' => '+880', 'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo('online-orders');
        Sanctum::actingAs($this->staff);

        $this->main = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => 'Main Road, Rangpur', 'status' => Status::ACTIVE,
        ]);

        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);

        $this->toner = Product::create([
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
        Stock::create([
            'product_id' => $this->toner->id, 'outlet_id' => $this->main->id, 'model_type' => Product::class,
            'model_id' => $this->toner->id, 'item_type' => Product::class, 'item_id' => $this->toner->id,
            'quantity' => 10, 'status' => Status::ACTIVE,
        ]);

        Event::fake([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class,
            SendOnlineOrderTelegram::class, SendLowStockTelegram::class]);
    }

    /** Two Toner by Messenger to Gazipur, typed in from the staff member's own browser. */
    private function place(array $over = []): Order
    {
        $response = $this->withCredentials()
            ->withUnencryptedCookie('_fbp', 'fb.1.1732100000000.111111111')
            ->withUnencryptedCookie('_fbc', 'fb.1.1732100000000.IwAR_staff_click')
            ->withServerVariables(['REMOTE_ADDR' => '103.230.104.50'])
            ->withHeaders(['User-Agent' => self::STAFF_BROWSER])
            ->postJson('/api/admin/online-order', array_replace([
                'source'          => Source::MESSENGER,
                'outlet_id'       => $this->main->id,
                'order_type'      => OrderType::DELIVERY,
                'phone'           => '01712345678',
                'full_name'       => 'Rima Akter',
                'state'           => 'Gazipur',
                'thana'           => 'Tongi',
                'address'         => 'House 12, Road 3',
                'lines'           => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2]],
                'discount'        => 0,
                'shipping_charge' => 60,
                'paid'            => false,
                'note'            => null,
                'total'           => 360,
            ], $over));

        $response->assertSuccessful();

        return Order::latest('id')->firstOrFail();
    }

    private function stored(): array
    {
        $row = DB::table('meta_events')->sole();

        return json_decode($row->payload, true) + ['_ready' => (bool) $row->ready];
    }

    public function test_a_messenger_order_is_a_chat_purchase_carrying_the_customer_alone(): void
    {
        $order = $this->place();
        $event = $this->stored();
        $user  = $event['user_data'];

        $this->assertSame('Purchase', $event['event_name']);
        $this->assertSame('order-' . $order->id, $event['event_id']);
        $this->assertSame('chat', $event['action_source']);
        $this->assertTrue($event['_ready'], 'cash on delivery, confirmed as staff save it: a sale');
        $this->assertEquals(360, $event['custom_data']['value']);
        $this->assertSame([(string) $this->toner->id], $event['custom_data']['content_ids']);
        $this->assertNull($event['event_source_url'] ?? null, 'no page of the shop was involved');

        $this->assertSame(hash('sha256', '8801712345678'), $user['ph']);
        $this->assertSame(hash('sha256', 'rima'), $user['fn']);
        $this->assertSame(hash('sha256', 'akter'), $user['ln']);
        $this->assertSame(hash('sha256', 'gazipur'), $user['ct']);
        $this->assertSame(hash('sha256', 'dhaka'), $user['st']);
        $this->assertSame(hash('sha256', (string) $order->user_id), $user['external_id']);

        // Nothing of the staff member's browser.
        foreach (['client_ip_address', 'client_user_agent', 'fbp', 'fbc'] as $signal) {
            $this->assertArrayNotHasKey($signal, $user, $signal);
        }
        $serialised = json_encode($event);
        $this->assertStringNotContainsString('103.230.104.50', $serialised);
        $this->assertStringNotContainsString('staff_click', $serialised);
        $this->assertStringNotContainsString(hash('sha256', 'staff@example.test'), $serialised);
        $this->assertStringNotContainsString(hash('sha256', '8801999999999'), $serialised);

        // TikTok's Events API here takes web events only.
        $this->assertSame(0, DB::table('tiktok_events')->count());
    }

    public static function channels(): array
    {
        return [
            'Facebook'  => [Source::FACEBOOK, 'chat'],
            'WhatsApp'  => [Source::WHATSAPP, 'chat'],
            'Instagram' => [Source::INSTAGRAM, 'chat'],
            'Phone'     => [Source::PHONE, 'phone_call'],
            'Other'     => [Source::OTHER, 'other'],
        ];
    }

    #[DataProvider('channels')]
    public function test_each_channel_names_where_the_sale_was_made(int $source, string $actionSource): void
    {
        $this->place(['source' => $source]);

        $this->assertSame($actionSource, $this->stored()['action_source']);
    }

    public function test_it_goes_to_meta_with_the_next_batch_as_a_chat_sale(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $this->place();

        $this->assertSame(1, app(MetaConversionsService::class)->sendPending());

        Http::assertSent(fn (HttpRequest $request) => $request['data'][0]['action_source'] === 'chat'
            && !isset($request['data'][0]['event_source_url'])
            && !isset($request['data'][0]['user_data']['client_user_agent'])
            && $request['data'][0]['user_data']['ph'] === hash('sha256', '8801712345678'));
    }

    /** A customer with an account brings their own email; a pick-up has no delivery district. */
    public function test_a_known_customer_picking_up_at_the_shop(): void
    {
        $customer = User::create([
            'name' => 'Rima Akter', 'username' => 'rima', 'email' => 'Rima@Example.com', 'phone' => '1712345678',
            'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);

        $order = $this->place(['order_type' => OrderType::PICK_UP, 'shipping_charge' => 0, 'total' => 300, 'state' => null, 'thana' => null, 'address' => null]);
        $user  = $this->stored()['user_data'];

        $this->assertSame($customer->id, $order->user_id);
        $this->assertSame(hash('sha256', 'rima@example.com'), $user['em']);
        $this->assertSame(hash('sha256', '8801712345678'), $user['ph']);
        $this->assertArrayNotHasKey('ct', $user);
    }

    public function test_an_order_that_is_refused_reports_nothing(): void
    {
        $this->withHeaders(['User-Agent' => self::STAFF_BROWSER])->postJson('/api/admin/online-order', [
            'source' => Source::MESSENGER, 'outlet_id' => $this->main->id, 'order_type' => OrderType::DELIVERY,
            'phone' => '01712345678', 'full_name' => 'Rima Akter', 'state' => 'Gazipur', 'thana' => 'Tongi',
            'address' => 'House 12', 'lines' => [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2]],
            'discount' => 0, 'shipping_charge' => 60, 'paid' => false, 'total' => 999,
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('meta_events')->count());
    }
}
