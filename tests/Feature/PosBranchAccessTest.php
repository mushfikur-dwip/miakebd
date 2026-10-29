<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Services\CashPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\StocksShelves;
use Tests\TestCase;

/**
 * Branch-scoped staff. The Employees page assigns an employee one or more
 * branches; the POS, the cash page and the stock, order and report screens
 * then answer for those branches only, and any admin request that names
 * another branch is refused (EnsureBranchAccess). Employees with no
 * assignment, and admins, see everything as before.
 *
 * Also the "sales tracking only" switch: an employee who is offered in the
 * till's "Sale By" picker but can never sign in.
 */
class PosBranchAccessTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;

    private const PERMISSIONS = [
        'pos', 'pos-orders', 'stock', 'purchase', 'store-sales-report', 'cash-calculation',
        'cash-calculation_balance', 'employees', 'employees_create', 'employees_edit', 'employees_show',
        'dashboard', 'settings',
    ];

    private Outlet $ramc;
    private Outlet $prime;
    private Product $product;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class]);
        config(['app.api_key' => 'test-key']);

        // assignRole() looks roles up by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->ramc    = $this->outlet('RAMC');
        $this->prime   = $this->outlet('Prime');
        $this->product = Product::create([
            'name'            => 'Soap',
            'slug'            => 'soap',
            'sku'             => 'SOAP1',
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            // The POS product detail reports stock only for products that
            // hide "out of stock" (SimpleProductDetailsResource).
            'show_stock_out'  => Activity::DISABLE,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
        $this->stockUp($this->product, $this->ramc, 50);
        $this->stockUp($this->product, $this->prime, 20);
    }

    // ------------------------------------------------------------ helpers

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

    /** @param Outlet[] $branches the assignment; none = every branch */
    private function user(string $name, int $role, array $permissions = [], array $branches = []): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name'         => $name,
            'username'     => 'user' . $n,
            'email'        => 'user' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '17' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
        ]);
        $user->assignRole($role);
        if ($permissions) {
            $user->givePermissionTo($permissions);
        }
        $user->outlets()->sync(collect($branches)->pluck('id')->all());

        return $user;
    }

    private function signIn(User $user): User
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    /** A cashier of RAMC only: may run the till and the cash page there. */
    private function ramcCashier(array $extraPermissions = []): User
    {
        return $this->signIn($this->user('RAMC cashier', EnumRole::POS_OPERATOR, array_merge(
            ['pos', 'pos-orders', 'stock', 'purchase', 'store-sales-report', 'cash-calculation', 'dashboard'],
            $extraPermissions
        ), [$this->ramc]));
    }

    private function owner(): User
    {
        return $this->signIn($this->user('Owner', EnumRole::ADMIN, self::PERMISSIONS));
    }

    private function ringUp(Outlet $outlet, array $extra = [])
    {
        return $this->postJson('/api/admin/pos', $extra + [
            'customer_id'         => $this->user('Walk In', EnumRole::CUSTOMER)->id,
            'outlet_id'           => $outlet->id,
            'subtotal'            => 150,
            'discount'            => 0,
            'tax'                 => 0,
            'total'               => 150,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => PosPaymentMethod::CASH,
            'pos_received_amount' => 200,
            'products'            => json_encode([[
                'product_id'      => $this->product->id,
                'variation_id'    => 0,
                'variation_names' => null,
                'sku'             => 'SOAP1',
                'price'           => 150,
                'quantity'        => 1,
                'discount'        => 0,
                'total_tax'       => 0,
                'subtotal'        => 150,
                'total'           => 150,
                'taxes'           => [],
            ]]),
        ]);
    }

    private function employeePayload(array $extra = []): array
    {
        return $extra + [
            'name'                  => 'Rahim',
            'email'                 => 'rahim@example.test',
            'phone'                 => '1799999999',
            'country_code'          => '+880',
            'status'                => Status::ACTIVE,
            'role_id'               => EnumRole::STUFF,
            'password'              => 'secret123',
            'password_confirmation' => 'secret123',
        ];
    }

    private function assertBranchRefused($response, string $what): void
    {
        $this->assertSame(403, $response->status(), $what);
        $this->assertSame(trans('all.message.branch_not_allowed'), $response->json('message'), $what);
    }

    // ------------------------------------------------------------ employees page

    public function test_an_admin_assigns_branches_and_login_access_to_an_employee(): void
    {
        $this->owner();

        $created = $this->postJson('/api/admin/employee', $this->employeePayload([
            'outlet_ids' => [$this->ramc->id],
            'can_login'  => false,
            'password'   => '', 'password_confirmation' => '',
        ]))->assertSuccessful();

        $created->assertJsonPath('data.outlet_ids', [$this->ramc->id])
            ->assertJsonPath('data.outlets.0.name', 'RAMC')
            ->assertJsonPath('data.can_login', false);

        $rahim = User::findOrFail($created->json('data.id'));
        $this->assertFalse($rahim->can_login);
        $this->assertSame([$this->ramc->id], $rahim->outlets()->pluck('outlets.id')->all());

        // The list and the detail page show the assignment.
        $this->getJson('/api/admin/employee?paginate=1&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.0.outlets.0.name', 'RAMC')
            ->assertJsonPath('data.0.can_login', false);
        $this->getJson('/api/admin/employee/show/' . $rahim->id)
            ->assertOk()
            ->assertJsonPath('data.outlet_ids', [$this->ramc->id]);

        // Edited back to every branch, signing in allowed again.
        $this->putJson('/api/admin/employee/' . $rahim->id, $this->employeePayload([
            'outlet_ids' => [$this->ramc->id, $this->prime->id],
            'can_login'  => true,
            'password'   => '', 'password_confirmation' => '',
        ]))->assertSuccessful()
            ->assertJsonPath('data.can_login', true)
            ->assertJsonCount(2, 'data.outlet_ids');

        $this->putJson('/api/admin/employee/' . $rahim->id, $this->employeePayload([
            'outlet_ids' => [],
            'password'   => '', 'password_confirmation' => '',
        ]))->assertSuccessful()->assertJsonPath('data.outlet_ids', []);

        $this->assertSame(0, $rahim->outlets()->count());
    }

    public function test_a_branch_that_does_not_exist_cannot_be_assigned(): void
    {
        $this->owner();

        $this->postJson('/api/admin/employee', $this->employeePayload(['outlet_ids' => [999]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('outlet_ids.0');
    }

    public function test_a_sales_tracking_only_employee_cannot_sign_in_but_is_offered_as_sale_by(): void
    {
        $karim = $this->user('Karim', EnumRole::STUFF);
        $karim->forceFill(['can_login' => false])->save();

        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/login', ['email' => $karim->email, 'password' => 'secret123'])
            ->assertStatus(400)
            ->assertJsonPath('errors.validation', trans('all.message.login_not_allowed'));
        $this->assertSame(0, $karim->tokens()->count());

        $this->signIn($this->user('Cashier', EnumRole::POS_OPERATOR, ['pos']));
        $names = collect($this->getJson('/api/admin/pos/employees')->assertOk()->json('data'))->pluck('name');
        $this->assertTrue($names->contains('Karim'));
    }

    public function test_withdrawing_sign_in_ends_a_live_session(): void
    {
        $karim = $this->user('Karim', EnumRole::STUFF, ['pos']);
        $token = $karim->createToken('till')->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/admin/pos/employees')->assertOk();

        $this->owner();
        $this->putJson('/api/admin/employee/' . $karim->id, $this->employeePayload([
            'email' => $karim->email, 'phone' => $karim->phone, 'can_login' => false,
            'password' => '', 'password_confirmation' => '',
        ]))->assertSuccessful();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/admin/pos/employees')->assertStatus(401);
        $this->assertSame(0, $karim->tokens()->count());
    }

    // ------------------------------------------------------------ the lists a restricted cashier sees

    public function test_restricted_staff_see_only_their_branches(): void
    {
        $this->ramcCashier();

        $this->getJson('/api/admin/setting/outlet?paginate=0&order_column=id&order_type=asc&status=' . Status::ACTIVE)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'RAMC');

        $this->getJson('/api/admin/cash-calculation/outlets')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'RAMC');

        // The page with no branch asked for opens on theirs.
        $this->getJson('/api/admin/cash-calculation/page')
            ->assertOk()->assertJsonPath('data.summary.outlet.id', $this->ramc->id)->assertJsonCount(1, 'data.outlets');

        // Their branch's stock when they ask for none, never the company-wide 70.
        $this->getJson('/api/admin/product/pos-products?paginate=0&status=' . Status::ACTIVE)
            ->assertOk()->assertJsonPath('data.0.stock', 50);
        $this->getJson('/api/admin/product/pos-product/' . $this->product->id)
            ->assertOk()->assertJsonPath('data.stock', 50);

        // The stock page: their branch's column and total only.
        $stock = $this->getJson('/api/admin/stock?paginate=0')->assertOk()->json('data.0');
        $this->assertSame(50, (int) $stock['stock']);
        $this->assertSame(['RAMC'], array_column($stock['outlet_stocks'], 'outlet_name'));

        $this->getJson('/api/admin/dashboard/branch-sales-summary')->assertOk()->assertJsonMissing(['branch_name' => 'Prime']);
    }

    public function test_restricted_staff_can_work_their_own_branch(): void
    {
        $this->ramcCashier();

        $sale = Order::findOrFail($this->ringUp($this->ramc)->assertSuccessful()->json('data.id'));
        $this->assertSame($this->ramc->id, (int) $sale->outlet_id);
        $this->getJson('/api/admin/product/pos-products?paginate=0&outlet_id=' . $this->ramc->id)->assertOk()->assertJsonPath('data.0.stock', 49);
        $this->getJson('/api/admin/pos/summary?outlet_id=' . $this->ramc->id)->assertOk()->assertJsonPath('data.count', 1);
        $this->getJson('/api/admin/cash-calculation/summary?outlet_id=' . $this->ramc->id)->assertOk();
        $this->getJson('/api/admin/stock/item-quantity?product_id=' . $this->product->id . '&outlet_id=' . $this->ramc->id)
            ->assertOk()->assertJsonPath('data.quantity', 49);
    }

    // ------------------------------------------------------------ the lock

    public function test_restricted_staff_cannot_touch_another_branch(): void
    {
        $this->ramcCashier();
        $prime = $this->prime->id;

        $this->assertBranchRefused($this->ringUp($this->prime), 'a sale at Prime');
        $this->assertSame(0, Order::count());

        $this->assertBranchRefused($this->getJson('/api/admin/product/pos-products?paginate=0&outlet_id=' . $prime), 'the Prime product grid');
        $this->assertBranchRefused($this->getJson('/api/admin/product/pos-product/' . $this->product->id . '?outlet_id=' . $prime), 'a Prime product');
        $this->assertBranchRefused($this->getJson('/api/admin/pos/summary?outlet_id=' . $prime), "Prime's day");
        $this->assertBranchRefused($this->getJson('/api/admin/pos/employees?outlet_id=' . $prime), "Prime's people");

        $this->assertBranchRefused($this->getJson('/api/admin/cash-calculation/page?outlet_id=' . $prime), 'the Prime cash page');
        $this->assertBranchRefused($this->getJson('/api/admin/cash-calculation/summary?outlet_id=' . $prime), 'the Prime cash summary');
        $this->assertBranchRefused($this->getJson('/api/admin/cash-calculation/entries?outlet_id=' . $prime), 'the Prime cash history');
        $this->assertBranchRefused($this->postJson('/api/admin/cash-calculation/add', ['outlet_id' => $prime, 'account' => 1, 'amount' => 500]), 'cash into Prime');
        $this->assertBranchRefused($this->postJson('/api/admin/cash-calculation/pin', ['outlet_id' => $prime, 'current_pin' => '51920', 'new_pin' => '12345']), "Prime's PIN");

        $this->assertBranchRefused($this->getJson('/api/admin/stock/item-quantity?product_id=' . $this->product->id . '&outlet_id=' . $prime), 'Prime stock');
        $this->assertBranchRefused($this->getJson('/api/admin/stock?paginate=0&outlet_id=' . $prime), 'the Prime stock list');
        $this->assertBranchRefused($this->getJson('/api/admin/stock?paginate=0&outlet_id=0'), 'the unassigned pool');
        $this->assertBranchRefused($this->postJson('/api/admin/stock/adjustment', ['to_outlet_id' => $prime]), 'a Prime adjustment');
        $this->assertBranchRefused($this->postJson('/api/admin/stock/adjustment', ['from_outlet_id' => $prime, 'to_outlet_id' => $this->ramc->id]), 'a transfer out of Prime');
        $this->assertBranchRefused($this->postJson('/api/admin/purchase', ['outlet_id' => $prime]), 'a Prime purchase');
        $this->assertBranchRefused($this->getJson('/api/admin/store-sales-report?outlet_id=' . $prime), "Prime's sales report");
        $this->assertBranchRefused($this->getJson('/api/admin/setting/outlet/show/' . $prime), 'the Prime branch itself');
    }

    public function test_a_force_total_count_cannot_reach_another_branch(): void
    {
        $this->ramcCashier();

        $this->postJson('/api/admin/stock/force-total', [
            'product_id' => $this->product->id,
            'outlet_id'  => $this->ramc->id,
            'pin'        => CashPinService::DEFAULT_PIN,
            'totals'     => json_encode([['outlet_id' => $this->prime->id, 'total' => 0]]),
        ])->assertStatus(422)->assertJsonPath('errors.global.0', trans('all.message.branch_not_allowed'));

        $this->assertSame(20, (int) $this->getJson('/api/admin/stock/item-quantity?product_id=' . $this->product->id . '&outlet_id=' . $this->ramc->id)->json('data.quantity') - 30);
    }

    public function test_another_branchs_till_sales_are_out_of_reach(): void
    {
        $this->owner();
        $atPrime = Order::findOrFail($this->ringUp($this->prime)->assertSuccessful()->json('data.id'));
        $atRamc  = Order::findOrFail($this->ringUp($this->ramc)->assertSuccessful()->json('data.id'));

        $this->ramcCashier();

        $ids = collect($this->getJson('/api/admin/pos-order?paginate=0&order_type=' . OrderType::POS)->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($atRamc->id));
        $this->assertFalse($ids->contains($atPrime->id));

        $this->getJson('/api/admin/pos-order/show/' . $atRamc->id)->assertOk();
        $this->assertBranchRefused($this->getJson('/api/admin/pos-order/show/' . $atPrime->id), "opening Prime's sale");
        $this->assertBranchRefused($this->postJson('/api/admin/pos-order/reverse/' . $atPrime->id, ['reason' => 'x', 'pin' => '51920']), "reversing Prime's sale");
        $this->assertBranchRefused($this->getJson('/api/admin/pos-order?paginate=0&outlet_id=' . $this->prime->id), "listing Prime's sales");

        $this->assertFalse($atPrime->fresh()->is_reversed ?? false);
    }

    // ------------------------------------------------------------ nobody else changes

    public function test_admins_and_unassigned_staff_still_see_every_branch(): void
    {
        // An admin is never restricted, even with rows in the assignment table.
        $owner = $this->owner();
        $owner->outlets()->sync([$this->ramc->id]);

        $this->getJson('/api/admin/setting/outlet?paginate=0')->assertOk()->assertJsonCount(2, 'data');
        $this->ringUp($this->prime)->assertSuccessful();

        $this->signIn($this->user('Manager', EnumRole::MANAGER, ['pos', 'cash-calculation', 'stock']));
        $this->getJson('/api/admin/setting/outlet?paginate=0')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/cash-calculation/outlets')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/product/pos-products?paginate=0&status=' . Status::ACTIVE)->assertOk()->assertJsonPath('data.0.stock', 69);
        $this->ringUp($this->prime)->assertSuccessful();
    }

    // ------------------------------------------------------------ Sale By

    public function test_sale_by_offers_the_branchs_people_and_refuses_the_others(): void
    {
        $primeOnly = $this->user('Prime Salma', EnumRole::STUFF, [], [$this->prime]);
        $ramcOnly  = $this->user('RAMC Rina', EnumRole::STUFF, [], [$this->ramc]);
        $everyone  = $this->user('Floating Fahim', EnumRole::STUFF);

        // The owner is an admin, so not in the list themselves.
        $this->owner();

        $names = fn($url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Floating Fahim', 'RAMC Rina'], $names('/api/admin/pos/employees?outlet_id=' . $this->ramc->id));
        $this->assertCount(3, $names('/api/admin/pos/employees'), 'no branch asked for: everyone');

        $this->ringUp($this->ramc, ['sales_by_id' => $primeOnly->id])
            ->assertStatus(422)->assertJsonPath('errors.sales_by_id.0', trans('all.message.sales_by_not_in_branch'));
        $this->assertSame(0, Order::count());

        $this->ringUp($this->ramc, ['sales_by_id' => $ramcOnly->id])->assertSuccessful()->assertJsonPath('data.sales_by_name', 'RAMC Rina');
        $this->ringUp($this->ramc, ['sales_by_id' => $everyone->id])->assertSuccessful();

        // A cashier limited to RAMC gets RAMC's people without asking - and
        // is one of them.
        $this->ramcCashier();
        $this->assertSame(['Floating Fahim', 'RAMC Rina', 'RAMC cashier'], $names('/api/admin/pos/employees'));
    }

    // ------------------------------------------------------------ the strip under the branch picker

    public function test_the_days_summary_counts_for_cashiers_and_totals_for_balance_viewers(): void
    {
        $this->owner();
        $this->ringUp($this->ramc)->assertSuccessful();
        $this->ringUp($this->ramc, ['pos_payment_method' => PosPaymentMethod::MOBILE_BANKING, 'pos_payment_note' => 'TRX1', 'pos_received_amount' => null])->assertSuccessful();
        $this->ringUp($this->prime)->assertSuccessful();

        $this->getJson('/api/admin/pos/summary?outlet_id=' . $this->ramc->id)
            ->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.can_see_totals', true)
            ->assertJsonPath('data.total', 300)
            ->assertJsonPath('data.methods.cash', 150)
            ->assertJsonPath('data.methods.mfs', 150);

        $this->ramcCashier();
        $this->getJson('/api/admin/pos/summary?outlet_id=' . $this->ramc->id)
            ->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.can_see_totals', false)
            ->assertJsonPath('data.total', null)
            ->assertJsonPath('data.methods', null);

        $this->ramcCashier(['cash-calculation_balance']);
        $this->getJson('/api/admin/pos/summary?outlet_id=' . $this->ramc->id)->assertOk()->assertJsonPath('data.total', 300);
    }

    public function test_the_summary_needs_the_pos_permission(): void
    {
        $this->signIn($this->user('Clerk', EnumRole::STUFF, ['stock']));

        $this->getJson('/api/admin/pos/summary?outlet_id=' . $this->ramc->id)->assertForbidden();
    }
}
