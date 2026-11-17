<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletSetting;
use App\Support\PaymentLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Cashback is the shop's money, and wallet balance is money the shop already
 * owes: paying from the wallet and being paid cashback for it hands balance
 * back out of itself. The checkout has always excluded the wallet part
 * (total_amount_for_cashback = total - wallet_discount), but a customer who
 * skipped "apply wallet" and then picked the wallet on the payment page left
 * that figure at the full total - and on delivery earned cashback on money
 * that came out of their own balance.
 */
class WalletCashbackTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class, SendOrderGotMail::class,
            SendOrderGotSms::class, SendOrderGotPush::class, SendLowStockTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['credit' => 'Wallet', 'cashondelivery' => 'Cash On Delivery'] as $slug => $name) {
            PaymentGateway::create(['name' => $name, 'slug' => $slug, 'status' => Activity::ENABLE]);
        }

        WalletSetting::create([
            'wallet_status' => true, 'cashback_status' => true, 'cashback_type' => 'percentage',
            'cashback_amount' => 5, 'max_cashback_amount' => 0,
        ]);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        // Not fillable: the wallet is only ever moved by the code under test.
        $this->customer->forceFill(['balance' => 2000])->save();
        $this->customer->assignRole(EnumRole::CUSTOMER);
        Sanctum::actingAs($this->customer);
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    /** An order as the checkout writes it with "apply wallet" left off. */
    private function unpaidOrder(float $total): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => $total, 'total' => $total,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 3, 'active' => Ask::NO,
            'wallet_discount' => 0, 'total_amount_for_cashback' => $total, 'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '241026' . $order->id]);

        return $order->fresh();
    }

    /** The browser opens the payment page (which grants this session the order) and submits the wallet. */
    private function payFromWallet(Order $order): void
    {
        $this->get("/payment/credit/pay/{$order->id}?token=" . PaymentLink::token($order->id));

        $location = $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'credit'])->headers->get('Location');
        if ($location && str_contains($location, '/success')) {
            $this->get($location);
        }
    }

    private function cashbackOf(Order $order): float
    {
        return (float) Transaction::where('order_id', $order->id)->where('type', 'cashback')->sum('amount');
    }

    public function test_an_order_paid_from_the_wallet_earns_no_cashback(): void
    {
        $order = $this->unpaidOrder(1000);

        $this->payFromWallet($order);
        $this->assertEquals(1000, $this->balance(), 'the wallet paid for it');
        $this->assertSame(PaymentStatus::PAID, (int) $order->fresh()->payment_status);

        $order->fresh()->update(['status' => OrderStatus::DELIVERED]);

        $this->assertEquals(0, $this->cashbackOf($order));
        $this->assertEquals(1000, $this->balance(), 'no balance appeared out of itself');
    }

    /** An ordinary order still earns it: the rule is about wallet-funded money only. */
    public function test_an_order_paid_another_way_still_earns_its_cashback(): void
    {
        $order = $this->unpaidOrder(1000);
        Transaction::create([
            'order_id' => $order->id, 'transaction_no' => 'TXN-cod-' . $order->id, 'amount' => 1000,
            'payment_method' => 'cashondelivery', 'type' => 'payment', 'sign' => '+', 'user_id' => $this->customer->id,
            'balance_after' => 2000,
        ]);
        $order->update(['payment_status' => PaymentStatus::PAID]);

        $order->fresh()->update(['status' => OrderStatus::DELIVERED]);

        $this->assertEquals(50, $this->cashbackOf($order));
        $this->assertEquals(2050, $this->balance());
    }
}
