<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\CashAccount;
use App\Enums\CashEntryType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Events\SendPosSaleChangeTelegram;
use App\Exports\SalesReportExport;
use App\Exports\StoreSalesReportExport;
use App\Http\Requests\PaginateRequest;
use App\Libraries\AppLibrary;
use App\Models\CashEntry;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PosPayment;
use App\Models\PosSaleChange;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PosOrderTelegramNotificationService;
use App\Services\PosSaleChangeTelegramNotificationService;
use App\Services\StoreSalesReportService;
use App\Support\PosReceipt;
use App\Support\PosRounding;
use App\Support\PosTenders;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\StocksShelves;
use Tests\Feature\Concerns\UnlocksCashFigures;
use Tests\TestCase;

/**
 * A till bill is always a whole taka, rounded UP: 55.50 is billed as 56 with
 * an "Adjustment" of 0.50 on every receipt. The server does the rounding, so
 * the cash received and the split parts must cover the rounded figure.
 */
class PosRoundingTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;
    use UnlocksCashFigures;

    private Outlet $outlet;
    private Product $product;
    private User $owner;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class, SendOrderSms::class,
            SendOrderPush::class, SendPosSaleChangeTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'pos-orders', 'online-orders', 'cash-calculation', 'cash-calculation_balance', 'sales-report', 'store-sales-report'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->user('Owner', EnumRole::MANAGER);
        $this->owner->givePermissionTo(['pos', 'pos-orders', 'online-orders', 'cash-calculation', 'cash-calculation_balance', 'sales-report', 'store-sales-report']);

        $this->outlet  = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => 'Main, Dhaka', 'status' => Status::ACTIVE,
        ]);
        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 4000, 'selling_price' => 5589, 'variation_price' => 5589,
        ]);
        $this->stockUp($this->product, $this->outlet);

        Sanctum::actingAs($this->owner);
        // The figures open with the branch PIN, as on the page.
        $this->unlockCashFigures($this->outlet);
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name, ?int $role = null): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function row(int $method, mixed $amount, ?string $note = null): array
    {
        return ['method' => $method, 'amount' => $amount, 'note' => $note];
    }

    /** One till sale of one unit for $total, paid as the overrides say (cash in full by default). */
    private function sale(array $payment = [], float $total = 5589): TestResponse
    {
        return $this->postJson('/api/admin/pos', $payment + [
            'customer_id'         => $this->user('Walk In', EnumRole::CUSTOMER)->id,
            'outlet_id'           => $this->outlet->id,
            'subtotal'            => $total,
            'discount'            => 0,
            'tax'                 => 0,
            'total'               => $total,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => PosPaymentMethod::CASH,
            'pos_payment_note'    => '',
            'pos_received_amount' => $total,
            'products'            => json_encode([[
                'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => null, 'sku' => 'SERUM1',
                'price' => $total, 'quantity' => 1, 'discount' => 0, 'total_tax' => 0, 'subtotal' => $total,
                'total' => $total, 'taxes' => [],
            ]]),
        ]);
    }

    private function split(array $rows, mixed $received = null, float $total = 5589): TestResponse
    {
        return $this->sale([
            'pos_payment_method'  => PosPaymentMethod::SPLIT,
            'pos_payments'        => $rows,
            'pos_received_amount' => $received,
        ], $total);
    }

    public function test_rounding_rounds_up_to_a_whole_taka(): void
    {
        $this->assertSame(['total' => 56.0, 'rounding' => 0.5], PosRounding::apply(55.5));
        $this->assertSame(['total' => 56.0, 'rounding' => 0.97], PosRounding::apply(55.03));
        $this->assertSame(['total' => 56.0, 'rounding' => 0.01], PosRounding::apply(55.99));
        $this->assertSame(['total' => 55.0, 'rounding' => 0.0], PosRounding::apply(55));
        // Float noise is not a paisa.
        $this->assertSame(['total' => 55.0, 'rounding' => 0.0], PosRounding::apply(55.000000001));
    }

    public function test_a_sale_of_55_50_is_billed_56_with_the_adjustment_kept(): void
    {
        $response = $this->sale(['pos_received_amount' => 56], 55.5)->assertSuccessful();
        $order    = Order::findOrFail($response->json('data.id'));

        $this->assertEqualsWithDelta(56, (float) $order->total, 0.0001);
        $this->assertEqualsWithDelta(0.5, (float) $order->rounding, 0.0001);
        $this->assertEqualsWithDelta(55.5, (float) $order->subtotal, 0.0001);

        $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk()
            ->assertJsonPath('data.rounding', 0.5)
            ->assertJsonPath('data.rounding_currency_price', AppLibrary::currencyAmountFormat(0.5))
            ->assertJsonPath('data.total_currency_price', AppLibrary::currencyAmountFormat(56));
    }

    public function test_cash_received_must_cover_the_rounded_total(): void
    {
        $this->sale(['pos_received_amount' => 55.5], 55.5)
            ->assertStatus(422)->assertJsonValidationErrors('pos_received_amount');
        $this->assertSame(0, Order::count());
    }

    public function test_a_whole_taka_bill_has_no_adjustment(): void
    {
        $response = $this->sale([], 55)->assertSuccessful();
        $order    = Order::findOrFail($response->json('data.id'));

        $this->assertEqualsWithDelta(55, (float) $order->total, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $order->rounding, 0.0001);
    }

    public function test_the_client_cannot_choose_the_rounding(): void
    {
        $response = $this->sale(['pos_received_amount' => 60, 'rounding' => 9], 55.5)->assertSuccessful();
        $order    = Order::findOrFail($response->json('data.id'));

        $this->assertEqualsWithDelta(0.5, (float) $order->rounding, 0.0001);
        $this->assertEqualsWithDelta(56, (float) $order->total, 0.0001);
    }

    public function test_a_split_must_add_up_to_the_rounded_total(): void
    {
        $this->split([$this->row(PosPaymentMethod::CARD, 30, '1234'), $this->row(PosPaymentMethod::CASH, 25.5)], 25.5, 55.5)
            ->assertStatus(422);

        $response = $this->split([$this->row(PosPaymentMethod::CARD, 30, '1234'), $this->row(PosPaymentMethod::CASH, 26)], 26, 55.5)
            ->assertSuccessful();
        $this->assertEqualsWithDelta(56, (float) Order::findOrFail($response->json('data.id'))->total, 0.0001);
    }

    public function test_the_sms_receipt_shows_the_adjustment(): void
    {
        $response = $this->sale(['pos_received_amount' => 56], 55.5)->assertSuccessful();
        $order    = Order::findOrFail($response->json('data.id'));
        [, $url]  = PosReceipt::issue($order, '+8801712345678');

        $this->openReceipt($url)
            ->assertSeeInOrder(['Adjustment', '+ ' . AppLibrary::currencyAmountFormat(0.5), 'Total', AppLibrary::currencyAmountFormat(56)], false);
    }

    public function test_a_receipt_without_rounding_says_nothing_about_it(): void
    {
        $response = $this->sale([], 55)->assertSuccessful();
        [, $url]  = PosReceipt::issue(Order::findOrFail($response->json('data.id')), '+8801712345678');

        // The total is asserted too: the lock page has no "Adjustment" either,
        // so its absence alone would pass without the receipt ever opening.
        $this->openReceipt($url)
            ->assertSee(AppLibrary::currencyAmountFormat(55), false)
            ->assertDontSee('Adjustment');
    }

    /**
     * The link opens a lock; the receipt comes for the last four digits of
     * the number the link was issued for (+8801712345678 above).
     */
    private function openReceipt(string $url): \Illuminate\Testing\TestResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        $this->get($path)->assertOk()->assertDontSee('Adjustment')->assertSee('Last 4 digits');

        return $this->post($path, ['digits' => '5678'])->assertOk();
    }
}
