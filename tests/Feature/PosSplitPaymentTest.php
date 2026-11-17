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
 * A till sale paid by more than one method at once. Each part goes to its
 * own cash account, the day's figures by method still add up to the total,
 * and a split that does not add up - or leaves out a reference - is refused
 * before anything is saved.
 */
class PosSplitPaymentTest extends TestCase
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

    /** Card 3000 (1234) + cash 2589 of 5589, with 3000 in notes handed over. */
    private function cardAndCash(): Order
    {
        $response = $this->split([$this->row(PosPaymentMethod::CARD, 3000, '1234'), $this->row(PosPaymentMethod::CASH, 2589)], 3000)
            ->assertSuccessful();

        return Order::findOrFail($response->json('data.id'));
    }

    private function balanceOf(int $account): float
    {
        return round((float) CashEntry::where('outlet_id', $this->outlet->id)->where('account', $account)->sum('amount'), 2);
    }

    private function summary(): array
    {
        return $this->getJson('/api/admin/cash-calculation/summary?outlet_id=' . $this->outlet->id)->assertOk()->json('data');
    }

    // ------------------------------------------------------------ ringing up

    public function test_a_split_sale_posts_each_tender_to_its_own_account(): void
    {
        $order = $this->cardAndCash();

        $this->assertSame(PosPaymentMethod::SPLIT, $order->pos_payment_method);
        $this->assertSame(PosTenders::summary($order->tenders()), $order->pos_payment_note);
        $this->assertEquals(3000, $order->pos_received_amount);
        $this->assertSame([
            [PosPaymentMethod::CASH, 2589.0, null],
            [PosPaymentMethod::CARD, 3000.0, '1234'],
        ], PosPayment::where('order_id', $order->id)->orderBy('id')->get()->map(fn(PosPayment $part) => [$part->method, (float) $part->amount, $part->note])->all());

        $this->assertEquals(2589, $this->balanceOf(CashAccount::DRAWER), 'the notes are in the drawer');
        $this->assertEquals(3000, $this->balanceOf(CashAccount::POS_CARD), 'the card part is card e-money');
        $entries = CashEntry::orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame([CashEntryType::POS_SALE, CashEntryType::POS_SALE], $entries->pluck('type')->all());
        $this->assertSame([$order->id, $order->id], $entries->pluck('order_id')->all());
        $this->assertNotNull($entries[0]->group_ref);
        $this->assertSame($entries[0]->group_ref, $entries[1]->group_ref, 'one sale, posted as one movement');

        $day = $this->summary()['sales']['day'];
        $this->assertEquals(['cash' => 2589, 'card' => 3000, 'mfs' => 0, 'other' => 0], $day['methods']);
        $this->assertEquals(5589, $day['total']);
        $this->assertSame(1, $day['count']);

        $shown = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk()->json('data');
        $this->assertSame(['Cash', 'Card'], array_column($shown['pos_payments'], 'method_name'));
        $this->assertSame([null, '1234'], array_column($shown['pos_payments'], 'note'));
        $this->assertSame(AppLibrary::currencyAmountFormat(2589), $shown['pos_payments'][0]['amount_currency']);
        $this->assertSame('Split', $shown['pos_payment_method_name']);
        $this->assertSame(AppLibrary::currencyAmountFormat(411), $shown['change_currency_amount'], 'change on the cash part only');
    }

    public function test_a_split_with_an_other_portion_posts_it_nowhere(): void
    {
        $this->split([$this->row(PosPaymentMethod::CASH, 4589), $this->row(PosPaymentMethod::OTHER, 1000, 'Gift voucher')], 4589)
            ->assertSuccessful();

        $this->assertEquals(4589, $this->balanceOf(CashAccount::DRAWER));
        $this->assertSame(1, CashEntry::count(), '"Other" names no place the money is');

        $day = $this->summary()['sales']['day'];
        $this->assertEquals(['cash' => 4589, 'card' => 0, 'mfs' => 0, 'other' => 1000], $day['methods']);
        $this->assertEquals(5589, $day['total']);
    }

    public function test_a_split_must_add_up_to_the_total(): void
    {
        $this->split([$this->row(PosPaymentMethod::CARD, 2999.99, '1234'), $this->row(PosPaymentMethod::CASH, 2589)], 2589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');
        $this->split([$this->row(PosPaymentMethod::CARD, 3000.01, '1234'), $this->row(PosPaymentMethod::CASH, 2589)], 2589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');
        $this->assertSame(0, Order::count(), 'nothing was saved');
        $this->assertSame(0, CashEntry::count());

        // Float noise under half a paisa is not a mistake.
        $this->split([$this->row(PosPaymentMethod::CARD, 3589, '1234'), $this->row(PosPaymentMethod::CASH, 1999.996)], 2000)
            ->assertSuccessful();
        $this->assertEquals(2000, $this->balanceOf(CashAccount::DRAWER));
    }

    public function test_a_split_needs_two_distinct_methods_with_their_references(): void
    {
        $this->split([$this->row(PosPaymentMethod::CASH, 5589)], 5589)->assertStatus(422)->assertJsonValidationErrors('pos_payments');
        $this->split([$this->row(PosPaymentMethod::CASH, 3000), $this->row(PosPaymentMethod::CASH, 2589)], 5589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');
        $this->split([$this->row(99, 3000, 'x'), $this->row(PosPaymentMethod::CASH, 2589)], 2589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments.0.method');
        $this->split([$this->row(PosPaymentMethod::CARD, 3000, '12'), $this->row(PosPaymentMethod::CASH, 2589)], 2589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments.0.note');
        $this->split([$this->row(PosPaymentMethod::MOBILE_BANKING, 3000, ''), $this->row(PosPaymentMethod::CASH, 2589)], 2589)
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments.0.note');
        $this->sale(['pos_payment_method' => PosPaymentMethod::SPLIT, 'pos_received_amount' => 5589])
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');

        $this->assertSame(0, Order::count());
    }

    public function test_cash_received_must_cover_the_cash_part(): void
    {
        $rows = [$this->row(PosPaymentMethod::CARD, 3000, '1234'), $this->row(PosPaymentMethod::CASH, 2589)];

        $this->split($rows, 2000)->assertStatus(422)->assertJsonValidationErrors('pos_received_amount');
        $this->split($rows, null)->assertStatus(422)->assertJsonValidationErrors('pos_received_amount');
        $this->assertSame(0, Order::count());

        // No cash part: nothing is handed over and no change is due.
        $response = $this->split([$this->row(PosPaymentMethod::CARD, 3000, '1234'), $this->row(PosPaymentMethod::MOBILE_BANKING, 2589, 'TRX9')], null)
            ->assertSuccessful();
        $order = Order::findOrFail($response->json('data.id'));
        $this->assertNull($order->pos_received_amount);
        $this->assertEquals(0, $this->balanceOf(CashAccount::DRAWER));
        $this->assertEquals(3000, $this->balanceOf(CashAccount::POS_CARD));
        $this->assertEquals(2589, $this->balanceOf(CashAccount::POS_MFS));
        $this->assertSame(AppLibrary::currencyAmountFormat(0), $response->json('data.change_currency_amount'));
    }

    public function test_a_split_is_counted_once_in_the_day_figures_beside_single_sales(): void
    {
        $this->sale([], 150)->assertSuccessful();
        $this->split([$this->row(PosPaymentMethod::CARD, 100, '1234'), $this->row(PosPaymentMethod::CASH, 50)], 50, 150)->assertSuccessful();
        $this->sale(['pos_payment_method' => PosPaymentMethod::CARD, 'pos_payment_note' => '4321', 'pos_received_amount' => null], 300)->assertSuccessful();
        // A till order from before payment methods were recorded.
        Order::withoutEvents(fn() => Order::create([
            'user_id' => $this->owner->id, 'outlet_id' => $this->outlet->id, 'subtotal' => 77, 'tax' => 0, 'discount' => 0,
            'total' => 77, 'order_type' => OrderType::POS, 'source' => Source::POS, 'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::PAID, 'order_datetime' => now()->format('Y-m-d H:i:s'), 'active' => Ask::YES,
            'pos_payment_method' => null,
        ]));

        $day = $this->summary()['sales']['day'];
        $this->assertEquals(677, $day['total']);
        $this->assertSame(4, $day['count']);
        $this->assertEquals(['cash' => 200, 'card' => 400, 'mfs' => 0, 'other' => 0], $day['methods']);
        $this->assertEquals(200, $this->balanceOf(CashAccount::DRAWER));
        $this->assertEquals(400, $this->balanceOf(CashAccount::POS_CARD));
    }

    // ------------------------------------------------------------ corrections

    private function reverse(Order $order, string $reason = 'Rung up twice by mistake'): TestResponse
    {
        return $this->postJson('/api/admin/pos-order/reverse/' . $order->id, ['reason' => $reason, 'pin' => '51920']);
    }

    private function changeMethod(Order $order, int $method, ?string $note = null, array $payments = [], string $reason = 'Paid differently'): TestResponse
    {
        return $this->postJson('/api/admin/pos-order/change-method/' . $order->id, [
            'pos_payment_method' => $method,
            'pos_payment_note'   => $note,
            'pos_payments'       => $payments ?: null,
            'reason'             => $reason,
            'pin'                => '112233',
        ]);
    }

    private function entries(int $type): \Illuminate\Support\Collection
    {
        return CashEntry::where('type', $type)->orderBy('id')->get();
    }

    private function cardSale(float $total = 300): Order
    {
        $response = $this->sale(['pos_payment_method' => PosPaymentMethod::CARD, 'pos_payment_note' => '4321', 'pos_received_amount' => null], $total)
            ->assertSuccessful();

        return Order::findOrFail($response->json('data.id'));
    }

    public function test_reversing_a_split_sale_takes_back_every_account(): void
    {
        $order   = $this->cardAndCash();
        $summary = $order->pos_payment_note;

        $this->reverse($order)->assertSuccessful()->assertJsonPath('data.is_reversed', true);

        $this->assertEquals(0, $this->balanceOf(CashAccount::DRAWER));
        $this->assertEquals(0, $this->balanceOf(CashAccount::POS_CARD));
        $reversals = $this->entries(CashEntryType::POS_SALE_REVERSAL)->keyBy('account');
        $this->assertCount(2, $reversals);
        $this->assertEquals(-2589, $reversals[CashAccount::DRAWER]->amount);
        $this->assertEquals(-3000, $reversals[CashAccount::POS_CARD]->amount);

        $change = PosSaleChange::sole();
        $this->assertSame([PosSaleChange::REVERSE, PosPaymentMethod::SPLIT, $summary], [$change->action, $change->from_method, $change->from_note]);
        $this->assertEquals(5589, $change->amount);
        $this->assertSame(2, PosPayment::where('order_id', $order->id)->count(), 'how it was paid stays on record');

        $sales = $this->summary()['sales'];
        $this->assertEquals(0, $sales['day']['total']);
        $this->assertEquals(['cash' => 0, 'card' => 0, 'mfs' => 0, 'other' => 0], $sales['day']['methods']);
        $this->assertEquals(5589, $sales['reversed']['total']);
    }

    public function test_a_split_sale_can_be_changed_to_one_method(): void
    {
        $order   = $this->cardAndCash();
        $summary = $order->pos_payment_note;

        $this->changeMethod($order, PosPaymentMethod::CASH, null, [], 'All of it was cash')->assertSuccessful()
            ->assertJsonPath('data.pos_payment_method', PosPaymentMethod::CASH)
            ->assertJsonPath('data.pos_payments', []);

        $order->refresh();
        $this->assertNull($order->pos_payment_note);
        $this->assertEquals(5589, $order->pos_received_amount, 'paid in full in notes, no change due');
        $this->assertSame(0, PosPayment::where('order_id', $order->id)->count(), 'no parts left behind');
        $this->assertEquals(5589, $this->balanceOf(CashAccount::DRAWER));
        $this->assertEquals(0, $this->balanceOf(CashAccount::POS_CARD));

        $out = $this->entries(CashEntryType::POS_METHOD_OUT)->sole();
        $in  = $this->entries(CashEntryType::POS_METHOD_IN)->sole();
        $this->assertSame([CashAccount::POS_CARD, -3000.0], [$out->account, (float) $out->amount]);
        $this->assertSame([CashAccount::DRAWER, 3000.0], [$in->account, (float) $in->amount]);
        $this->assertNotNull($out->group_ref);
        $this->assertSame($out->group_ref, $in->group_ref, 'one movement, two legs');
        $this->assertSame(0, $this->entries(CashEntryType::POS_SALE_REVERSAL)->count(), 'no sale was taken back');

        $change = PosSaleChange::sole();
        $this->assertSame([PosSaleChange::METHOD, PosPaymentMethod::SPLIT, PosPaymentMethod::CASH, $summary, null],
            [$change->action, $change->from_method, $change->to_method, $change->from_note, $change->to_note]);
        $this->assertEquals(['cash' => 5589, 'card' => 0, 'mfs' => 0, 'other' => 0], $this->summary()['sales']['day']['methods']);
    }

    public function test_a_single_sale_can_be_changed_to_a_split(): void
    {
        $order = $this->cardSale();
        $rows  = [$this->row(PosPaymentMethod::CARD, 100, '4321'), $this->row(PosPaymentMethod::MOBILE_BANKING, 200, 'TRX9')];

        $this->changeMethod($order, PosPaymentMethod::SPLIT, null, $rows, 'Part of it was bKash')->assertSuccessful()
            ->assertJsonPath('data.pos_payment_method', PosPaymentMethod::SPLIT)
            ->assertJsonPath('data.pos_payments.1.method_name', 'Mobile Banking');

        $order->refresh();
        $summary = PosTenders::summary(PosTenders::normalize($rows));
        $this->assertSame($summary, $order->pos_payment_note);
        $this->assertNull($order->pos_received_amount);
        $this->assertSame(2, PosPayment::where('order_id', $order->id)->count());
        $this->assertEquals(100, $this->balanceOf(CashAccount::POS_CARD));
        $this->assertEquals(200, $this->balanceOf(CashAccount::POS_MFS));

        $out = $this->entries(CashEntryType::POS_METHOD_OUT)->sole();
        $in  = $this->entries(CashEntryType::POS_METHOD_IN)->sole();
        $this->assertSame([CashAccount::POS_CARD, -200.0], [$out->account, (float) $out->amount]);
        $this->assertSame([CashAccount::POS_MFS, 200.0], [$in->account, (float) $in->amount]);
        $this->assertSame(0, $this->entries(CashEntryType::POS_SALE_REVERSAL)->count());

        $change = PosSaleChange::sole();
        $this->assertSame([PosPaymentMethod::CARD, '4321', PosPaymentMethod::SPLIT, $summary],
            [$change->from_method, $change->from_note, $change->to_method, $change->to_note]);

        $alerts = $this->getJson('/api/admin/cash-calculation/alerts?outlet_id=' . $this->outlet->id)->assertOk()->json('data');
        $this->assertSame(['Card', 'Split'], [$alerts['method_changes'][0]['from'], $alerts['method_changes'][0]['to']]);
    }

    public function test_resplitting_the_same_way_is_refused(): void
    {
        $order = $this->cardAndCash();

        $this->changeMethod($order, PosPaymentMethod::SPLIT, null, [
            ['method' => '5', 'amount' => '2589', 'note' => ''],
            ['method' => '10', 'amount' => '3000.00', 'note' => '1234'],
        ])->assertStatus(422);

        $this->assertSame(0, PosSaleChange::count());
        $this->assertSame(2, CashEntry::count(), 'only the sale');
        $this->assertSame(2, PosPayment::where('order_id', $order->id)->count());
    }

    public function test_a_resplit_between_cash_and_other_is_a_method_move(): void
    {
        $response = $this->split([$this->row(PosPaymentMethod::CASH, 4589), $this->row(PosPaymentMethod::OTHER, 1000, 'Gift voucher')], 4589)->assertSuccessful();
        $order    = Order::findOrFail($response->json('data.id'));

        $this->changeMethod($order, PosPaymentMethod::SPLIT, null, [$this->row(PosPaymentMethod::CASH, 5089), $this->row(PosPaymentMethod::OTHER, 500, 'Gift voucher')])
            ->assertSuccessful();

        $this->assertEquals(5089, $this->balanceOf(CashAccount::DRAWER));
        $this->assertSame(1, $this->entries(CashEntryType::POS_SALE)->count(), 'the sale was posted once');
        $in = $this->entries(CashEntryType::POS_METHOD_IN)->sole();
        $this->assertSame([CashAccount::DRAWER, 500.0], [$in->account, (float) $in->amount]);
        $this->assertSame(0, $this->entries(CashEntryType::POS_SALE_REVERSAL)->count());
        $this->assertEquals(5089, $order->refresh()->pos_received_amount, 'the cash part, paid exactly');
    }

    public function test_a_split_change_needs_rows_that_add_up(): void
    {
        $order = $this->cardSale();

        $this->changeMethod($order, PosPaymentMethod::SPLIT, null, [$this->row(PosPaymentMethod::CARD, 100, '4321'), $this->row(PosPaymentMethod::CASH, 199)])
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');
        $this->changeMethod($order, PosPaymentMethod::SPLIT, null, [$this->row(PosPaymentMethod::CARD, 300, '4321')])
            ->assertStatus(422)->assertJsonValidationErrors('pos_payments');

        $this->assertSame(PosPaymentMethod::CARD, $order->refresh()->pos_payment_method);
        $this->assertEquals(300, $this->balanceOf(CashAccount::POS_CARD));
        $this->assertSame(0, PosSaleChange::count());
    }

    public function test_the_telegram_alerts_name_every_tender(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        Settings::group('telegram')->set(['telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123']);
        $order   = $this->cardAndCash();
        $summary = $order->pos_payment_note;

        app(PosOrderTelegramNotificationService::class)->send($order->id);
        $this->changeMethod($order, PosPaymentMethod::CASH, null, [], 'All of it was cash')->assertSuccessful();
        app(PosSaleChangeTelegramNotificationService::class)->send(PosSaleChange::sole()->id);

        $sent = Http::recorded()->map(fn($pair) => $pair[0]->data()['text'])->values()->all();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Payment Method: Split (' . $summary . ')', $sent[0]);
        $this->assertStringContainsString('Method: Split (' . $summary . ') → Cash', $sent[1]);
    }

    public function test_reports_label_a_split_sale_with_its_breakdown(): void
    {
        $order   = $this->cardAndCash();
        $summary = $order->pos_payment_note;

        $row = $this->getJson('/api/admin/store-sales-report?paginate=0')->assertOk()->json('data.0');
        $this->assertSame(['Split', $summary], [$row['pos_payment_method_name'], $row['pos_payment_note']]);

        $sales = new SalesReportExport(app(OrderService::class), PaginateRequest::create('/api/admin/sales-report', 'GET', ['paginate' => 0]));
        $this->assertSame('Split (' . $summary . ')', $sales->collection()->first()[5]);

        $store = new StoreSalesReportExport(app(StoreSalesReportService::class), PaginateRequest::create('/api/admin/store-sales-report', 'GET', ['paginate' => 0]));
        $this->assertSame('Split (' . $summary . ')', $store->collection()->first()[6]);
    }
}
