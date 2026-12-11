<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\CashAccount;
use App\Enums\OrderType;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Models\CashPinFailure;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Support\CashViewLock;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\StocksShelves;
use Tests\TestCase;

/**
 * The Cash Calculation page opens locked (owner, 2026-11-12: "total sales and
 * portfolio everything keeps locked, only show how much available in cash
 * drawer, but with branch pin can see"). A balance viewer sees the drawer's
 * available cash and nothing else until the branch PIN is typed - and then
 * only that branch, only for them, for a few minutes. The server holds the
 * line: a locked answer never carries the figures.
 */
class CashViewLockTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;

    private Outlet $outlet;
    private Product $product;
    private User $owner;
    private User $cashier;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class, SendOrderSms::class, SendOrderPush::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'pos-orders', 'cash-calculation', 'cash-calculation_balance'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->user('Owner', EnumRole::MANAGER);
        $this->owner->givePermissionTo(['pos', 'pos-orders', 'cash-calculation', 'cash-calculation_balance']);

        $this->cashier = $this->user('Cashier', EnumRole::POS_OPERATOR);
        $this->cashier->givePermissionTo(['pos', 'cash-calculation']);

        $this->outlet  = $this->outlet('Main');
        $this->product = Product::create([
            'name'            => 'Soap',
            'slug'            => 'soap',
            'sku'             => 'SOAP1',
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
        $this->stockUp($this->product, $this->outlet);

        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name, ?int $role = null): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name'     => $name,
            'username' => 'lock' . $n,
            'email'    => 'lock' . $n . '@example.test',
            'password' => bcrypt('secret'),
            'status'   => Status::ACTIVE,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name'     => $name,
            'email'    => str($name)->slug()->value() . '@example.test',
            'phone'    => '01700000000',
            'city'     => 'Dhaka',
            'state'    => 'Dhaka',
            'zip_code' => '1212',
            'address'  => $name . ', Dhaka',
            'status'   => Status::ACTIVE,
        ]);
    }

    private function ringUp(int $method, float $total): void
    {
        $this->postJson('/api/admin/pos', [
            'customer_id'         => $this->user('Walk In', EnumRole::CUSTOMER)->id,
            'outlet_id'           => $this->outlet->id,
            'subtotal'            => $total,
            'discount'            => 0,
            'tax'                 => 0,
            'total'               => $total,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => $method,
            'pos_payment_note'    => $method === PosPaymentMethod::CARD ? '1234' : '',
            'pos_received_amount' => $method === PosPaymentMethod::CASH ? $total : null,
            'products'            => json_encode([[
                'product_id'      => $this->product->id,
                'variation_id'    => 0,
                'variation_names' => null,
                'sku'             => $this->product->sku,
                'price'           => $total,
                'quantity'        => 1,
                'discount'        => 0,
                'total_tax'       => 0,
                'subtotal'        => $total,
                'total'           => $total,
                'taxes'           => [],
            ]]),
        ])->assertSuccessful();
    }

    private function add(float $amount, ?Outlet $outlet = null): void
    {
        $this->postJson('/api/admin/cash-calculation/add', [
            'outlet_id' => ($outlet ?? $this->outlet)->id,
            'account'   => CashAccount::DRAWER,
            'amount'    => $amount,
            'note'      => 'Opening balance',
        ])->assertSuccessful();
    }

    private function unlock(string $pin = '51920', ?Outlet $outlet = null)
    {
        return $this->postJson('/api/admin/cash-calculation/unlock', ['outlet_id' => ($outlet ?? $this->outlet)->id, 'pin' => $pin]);
    }

    private function summary(?string $token = null, ?Outlet $outlet = null): array
    {
        return $this->getJson('/api/admin/cash-calculation/summary?outlet_id=' . ($outlet ?? $this->outlet)->id, $token ? [CashViewLock::HEADER => $token] : [])
            ->assertOk()
            ->json('data');
    }

    private function assertLocked(array $summary, string $message = ''): void
    {
        $this->assertFalse($summary['can_see_balance'], $message);
        foreach (['drawer', 'sales', 'mfs', 'grand_total', 'uses_default_pin'] as $figure) {
            $this->assertArrayNotHasKey($figure, $summary, trim($message . ' - ' . $figure . ' is a figure'));
        }
    }

    // ------------------------------------------------------------ locked

    public function test_the_page_opens_on_the_drawers_available_cash_and_nothing_else(): void
    {
        $this->add(1000);
        $this->ringUp(PosPaymentMethod::CASH, 150);
        $this->ringUp(PosPaymentMethod::CARD, 300);

        $data = $this->getJson('/api/admin/cash-calculation/page?outlet_id=' . $this->outlet->id . '&date=' . today()->subDay()->format('Y-m-d'))
            ->assertOk()
            ->json('data');

        $summary = $data['summary'];
        $this->assertLocked($summary);
        $this->assertTrue($summary['can_unlock']);
        $this->assertEquals(1150, $summary['available_cash'], 'the drawer: 1000 added + a 150 cash sale; the card sale is not in it');
        $this->assertSame(today()->format('Y-m-d'), $summary['date'], 'an earlier day is figures too: locked, it is today');
        $this->assertSame(CashViewLock::MINUTES, $summary['unlock_minutes']);
        $this->assertNull($data['alerts'], 'no watch list');
        $this->assertSame([], $data['entries']['data'], 'no history: on a shared account "mine" would be every till sale');

        $this->getJson('/api/admin/cash-calculation/entries?outlet_id=' . $this->outlet->id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/cash-calculation/alerts?outlet_id=' . $this->outlet->id)->assertForbidden();
    }

    public function test_the_branch_pin_opens_every_figure(): void
    {
        $this->add(1000);
        $this->ringUp(PosPaymentMethod::CARD, 300);

        $unlock = $this->unlock()->assertOk()->json('data');
        $this->assertSame(CashViewLock::MINUTES * 60, $unlock['expires_in']);
        $header = [CashViewLock::HEADER => $unlock['token']];

        $data = $this->getJson('/api/admin/cash-calculation/page?outlet_id=' . $this->outlet->id, $header)->assertOk()->json('data');
        $this->assertTrue($data['summary']['can_see_balance']);
        $this->assertEquals(1000, $data['summary']['drawer']['closing']);
        $this->assertEquals(300, $data['summary']['sales']['day']['methods']['card']);
        $this->assertEquals(1000, $data['summary']['grand_total']['total']);
        $this->assertTrue($data['summary']['uses_default_pin']);
        $this->assertSame('today', $data['alerts']['period']);
        $this->assertEquals([300, 1000], array_column($data['entries']['data'], 'balance_after'), 'the card sale\'s row, then the drawer\'s');

        $this->getJson('/api/admin/cash-calculation/alerts?outlet_id=' . $this->outlet->id, $header)->assertOk();
        $this->assertSame(0, CashPinFailure::count(), 'a right PIN is not a failure');
    }

    public function test_an_unlocked_page_can_look_at_an_earlier_day(): void
    {
        $token = $this->unlock()->assertOk()->json('data.token');
        $yesterday = today()->subDay()->format('Y-m-d');

        $summary = $this->getJson('/api/admin/cash-calculation/summary?outlet_id=' . $this->outlet->id . '&date=' . $yesterday, [CashViewLock::HEADER => $token])
            ->assertOk()->json('data');

        $this->assertSame($yesterday, $summary['date']);
        $this->assertFalse($summary['is_today']);
    }

    public function test_a_wrong_pin_is_refused_logged_and_counts_towards_the_pin_lock(): void
    {
        $this->unlock('00000')->assertStatus(422);
        $this->assertSame(1, CashPinFailure::where('action', 'unlock')->where('user_id', $this->owner->id)->count());
        $this->assertLocked($this->summary());

        foreach (range(2, 4) as $try) {
            $this->unlock('00000')->assertStatus(422);
        }
        $this->unlock('00000')->assertStatus(429);

        // Locked out: not even the right PIN opens the page now.
        $this->unlock('51920')->assertStatus(429);
        $this->assertGreaterThan(0, $this->summary()['pin_locked_minutes']);
    }

    // ------------------------------------------------------------ the unlock's reach

    public function test_an_unlock_opens_only_its_own_branch(): void
    {
        $prime = $this->outlet('Prime');
        $token = $this->unlock()->assertOk()->json('data.token');

        $this->assertTrue($this->summary($token)['can_see_balance']);
        $this->assertLocked($this->summary($token, $prime), 'Main\'s unlock on Prime');
        $this->getJson('/api/admin/cash-calculation/alerts?outlet_id=' . $prime->id, [CashViewLock::HEADER => $token])->assertForbidden();
        $this->getJson('/api/admin/cash-calculation/page?outlet_id=' . $prime->id, [CashViewLock::HEADER => $token])
            ->assertOk()->assertJsonPath('data.summary.can_see_balance', false);
    }

    public function test_an_unlock_opens_only_for_the_person_who_typed_the_pin(): void
    {
        $token = $this->unlock()->assertOk()->json('data.token');

        $manager = $this->user('Manager Two', EnumRole::MANAGER);
        $manager->givePermissionTo(['cash-calculation', 'cash-calculation_balance']);
        Sanctum::actingAs($manager);

        $this->assertLocked($this->summary($token), 'someone else\'s unlock');
    }

    public function test_an_unlock_lasts_ten_minutes(): void
    {
        Carbon::setTestNow('2026-11-12 10:00:00');
        $token = $this->unlock()->assertOk()->json('data.token');

        Carbon::setTestNow('2026-11-12 10:09:30');
        $this->assertTrue($this->summary($token)['can_see_balance']);

        Carbon::setTestNow('2026-11-12 10:10:00');
        $this->assertLocked($this->summary($token), 'ten minutes on');
    }

    public function test_a_doctored_unlock_opens_nothing(): void
    {
        $token = $this->unlock()->assertOk()->json('data.token');
        [$outlet, $expires, $mac] = explode('.', $token);

        foreach ([
            'garbage'               => 'garbage',
            'no signature'          => $outlet . '.' . $expires,
            'a later expiry'        => $outlet . '.' . ($expires + 3600) . '.' . $mac,
            'another branch'        => ($outlet + 1) . '.' . $expires . '.' . $mac,
            'a changed signature'   => $outlet . '.' . $expires . '.' . strrev($mac),
            'extra parts'           => $token . '.1',
        ] as $case => $forged) {
            $this->assertLocked($this->summary($forged), $case);
        }
    }

    public function test_staff_restricted_to_one_branch_cannot_unlock_another(): void
    {
        $prime   = $this->outlet('Prime');
        $manager = $this->user('Main Manager', EnumRole::MANAGER);
        $manager->givePermissionTo(['cash-calculation', 'cash-calculation_balance']);
        $manager->outlets()->attach($this->outlet->id);
        Sanctum::actingAs($manager);

        $this->unlock('51920', $prime)->assertForbidden();
        $this->unlock('51920')->assertOk();
    }

    // ------------------------------------------------------------ cashier

    // Owner, 2026-11-13: "show it to cashiers" - the drawer's available cash,
    // and still nothing else; the PIN opens nothing for them.
    public function test_a_cashier_sees_the_drawers_available_cash_but_cannot_unlock(): void
    {
        $this->add(500);
        Sanctum::actingAs($this->cashier);

        $this->unlock()->assertForbidden();

        $summary = $this->summary();
        $this->assertLocked($summary);
        $this->assertFalse($summary['can_unlock']);
        $this->assertEquals(500, $summary['available_cash']);

        $data = $this->getJson('/api/admin/cash-calculation/page?outlet_id=' . $this->outlet->id)->assertOk()->json('data');
        $this->assertEquals(500, $data['summary']['available_cash']);
        $this->assertNull($data['alerts']);
    }

    public function test_a_cashier_still_sees_their_own_entries(): void
    {
        Sanctum::actingAs($this->cashier);
        $this->add(50);

        $this->getJson('/api/admin/cash-calculation/entries?outlet_id=' . $this->outlet->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.balance_after', null);
    }

    // ------------------------------------------------------------ answers to saves

    public function test_a_count_shows_what_was_expected_only_when_unlocked(): void
    {
        $this->add(1000);
        $count = fn(array $headers = []) => $this->postJson('/api/admin/cash-calculation/count', [
            'outlet_id'     => $this->outlet->id,
            'account'       => CashAccount::DRAWER,
            'denominations' => ['500' => 2],
        ], $headers)->assertOk()->json('data');

        $locked = $count();
        $this->assertTrue($locked['matched']);
        $this->assertArrayNotHasKey('expected', $locked);
        $this->assertArrayNotHasKey('variance', $locked);

        $token  = $this->unlock()->assertOk()->json('data.token');
        $opened = $count([CashViewLock::HEADER => $token]);
        $this->assertEquals(1000, $opened['expected']);
        $this->assertEquals(0, $opened['variance']);
    }

    public function test_a_save_answers_with_the_running_balance_only_when_unlocked(): void
    {
        $this->postJson('/api/admin/cash-calculation/add', [
            'outlet_id' => $this->outlet->id, 'account' => CashAccount::DRAWER, 'amount' => 100, 'note' => 'Float',
        ])->assertOk()->assertJsonPath('data.0.balance_after', null);

        $token = $this->unlock()->assertOk()->json('data.token');
        $this->postJson('/api/admin/cash-calculation/add', [
            'outlet_id' => $this->outlet->id, 'account' => CashAccount::DRAWER, 'amount' => 50, 'note' => 'Float',
        ], [CashViewLock::HEADER => $token])->assertOk()->assertJsonPath('data.0.balance_after', 150);
    }

    public function test_a_too_big_withdrawal_names_the_balance_only_when_unlocked(): void
    {
        $this->add(100);
        $token = $this->unlock()->assertOk()->json('data.token');

        $message = $this->postJson('/api/admin/cash-calculation/withdraw', [
            'outlet_id' => $this->outlet->id, 'account' => CashAccount::DRAWER, 'amount' => 500,
            'party' => 'Owner', 'note' => 'Bank', 'pin' => '51920',
        ])->assertStatus(422)->json('message');

        $this->assertStringNotContainsString('100', $message, 'locked: no balance in the refusal');

        $message = $this->postJson('/api/admin/cash-calculation/withdraw', [
            'outlet_id' => $this->outlet->id, 'account' => CashAccount::DRAWER, 'amount' => 500,
            'party' => 'Owner', 'note' => 'Bank', 'pin' => '51920',
        ], [CashViewLock::HEADER => $token])->assertStatus(422)->json('message');

        $this->assertStringContainsString('100.00', $message);
    }
}
