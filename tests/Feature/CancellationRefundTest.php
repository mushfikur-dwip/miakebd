<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Status;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CancellationRefundTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class]);
        $this->customer = User::forceCreate([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE, 'balance' => 50,
        ]);
        $this->order = Order::create([
            'user_id' => $this->customer->id, 'subtotal' => 500, 'total' => 500,
            'order_type' => OrderType::DELIVERY, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::PAID, 'order_datetime' => now(),
            'source' => 5, 'active' => Ask::YES,
        ]);
    }

    private function recordPayment(string $type = 'payment'): Transaction
    {
        return Transaction::create([
            'order_id' => $this->order->id, 'transaction_no' => 'PAY1', 'amount' => 500,
            'payment_method' => 'bkash', 'type' => $type, 'sign' => '+', 'user_id' => $this->customer->id,
        ]);
    }

    public function test_a_paid_pending_order_can_be_cancelled_and_refunded(): void
    {
        $this->recordPayment();
        Sanctum::actingAs($this->customer);

        $this->postJson('/api/frontend/order/change-status/' . $this->order->id, [
            'status' => OrderStatus::CANCELED,
        ])->assertOk();

        $this->assertSame(OrderStatus::CANCELED, (int) $this->order->fresh()->status);
        $this->assertEquals(550, (float) $this->customer->fresh()->balance);
        $this->assertSame(1, Transaction::where('type', 'cash_back')->count());
    }

    public function test_retrying_a_refund_credits_the_wallet_once(): void
    {
        $this->recordPayment();
        $service = app(PaymentService::class);

        $first = $service->cashBack($this->order, 'credit', 'REFUND1');
        $second = $service->cashBack($this->order->fresh(), 'credit', 'REFUND2');

        $this->assertSame($first->id, $second->id);
        $this->assertEquals(550, (float) $this->customer->fresh()->balance);
        $this->assertSame(1, Transaction::where('type', 'cash_back')->count());
        $this->assertSame('+', $first->sign);
        $this->assertEquals(50, (float) $first->balance_before);
        $this->assertEquals(550, (float) $first->balance_after);
    }

    public function test_a_cashback_reward_is_not_proof_of_payment_for_a_refund(): void
    {
        $this->recordPayment('cashback');

        $result = app(PaymentService::class)->cashBack($this->order, 'credit', 'REFUND1');

        $this->assertNull($result);
        $this->assertEquals(50, (float) $this->customer->fresh()->balance);
        $this->assertSame(0, Transaction::where('type', 'cash_back')->count());
    }

    public function test_a_failed_ledger_write_does_not_leave_an_unrecorded_wallet_credit(): void
    {
        $this->recordPayment();
        Transaction::creating(function (Transaction $transaction) {
            if ($transaction->type === 'cash_back') {
                throw new \RuntimeException('Ledger write failed');
            }
        });

        try {
            app(PaymentService::class)->cashBack($this->order, 'credit', 'REFUND1');
            $this->fail('The ledger failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Ledger write failed', $exception->getMessage());
        }

        $this->assertEquals(50, (float) $this->customer->fresh()->balance);
        $this->assertSame(0, Transaction::where('type', 'cash_back')->count());
    }
}
