<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The POS screen fills its branch picker from the Settings > Branches list,
 * and that endpoint asked for the settings permission - so a manager or
 * cashier who may run the till but may not change settings got a 403 the
 * screen swallowed, and an empty picker with nothing to select. Reading the
 * branch list is part of running the till; changing branches is not.
 */
class PosBranchListTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'settings', 'customers', 'stock', 'pos-orders', 'purchase', 'store-sales-report'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->main = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => 'Main, Rangpur', 'status' => Status::ACTIVE,
        ]);
    }

    private function staff(int $role, array $permissions): User
    {
        $slug = 'user' . random_int(1, 999999);
        $user = User::create([
            'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('secret123'),
            'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);
        Sanctum::actingAs($user);

        return $user;
    }

    /** The request PosComponent::outletList() makes. */
    private function branches(): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/admin/setting/outlet?paginate=0&order_column=id&order_type=asc&status=' . Status::ACTIVE);
    }

    public function test_a_manager_with_the_pos_permission_can_list_the_branches(): void
    {
        $this->staff(EnumRole::MANAGER, ['pos']);

        $this->branches()->assertOk()->assertJsonPath('data.0.name', 'Main');
    }

    public function test_a_cashier_with_the_pos_permission_can_list_the_branches(): void
    {
        $this->staff(EnumRole::POS_OPERATOR, ['pos']);

        $this->branches()->assertOk()->assertJsonCount(1, 'data');
    }

    /**
     * Every other page with a branch dropdown: the stock list and stock
     * adjustment (stock), the POS orders list, purchases and the store sales
     * report.
     */
    public function test_every_page_with_a_branch_dropdown_can_list_the_branches(): void
    {
        foreach (['stock', 'pos-orders', 'purchase', 'store-sales-report'] as $permission) {
            $this->app['auth']->forgetGuards();
            $this->staff(EnumRole::STUFF, [$permission]);

            $this->branches()->assertOk()->assertJsonPath('data.0.name', 'Main');
        }
    }

    public function test_the_stock_permission_does_not_open_the_branch_settings(): void
    {
        $this->staff(EnumRole::STUFF, ['stock']);

        $this->deleteJson('/api/admin/setting/outlet/' . $this->main->id)->assertForbidden();
        $this->assertSame(1, Outlet::count());
    }

    public function test_the_settings_permission_still_lists_them(): void
    {
        $this->staff(EnumRole::ADMIN, ['settings']);

        $this->branches()->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_staff_with_neither_permission_cannot(): void
    {
        $this->staff(EnumRole::STUFF, ['customers']);

        $this->branches()->assertForbidden();
    }

    /** Running the till never lets anyone change the branches themselves. */
    public function test_the_pos_permission_does_not_open_the_branch_settings(): void
    {
        $this->staff(EnumRole::MANAGER, ['pos']);

        $payload = [
            'name' => 'Banani', 'email' => 'banani@example.test', 'phone' => '01700000001', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1213', 'address' => 'Road 11', 'status' => Status::ACTIVE,
        ];

        $this->postJson('/api/admin/setting/outlet', $payload)->assertForbidden();
        $this->putJson('/api/admin/setting/outlet/' . $this->main->id, $payload)->assertForbidden();
        $this->deleteJson('/api/admin/setting/outlet/' . $this->main->id)->assertForbidden();
        $this->getJson('/api/admin/setting/outlet/show/' . $this->main->id)->assertForbidden();

        $this->assertSame(1, Outlet::count());
        $this->assertSame('Main', $this->main->fresh()->name);
    }
}
