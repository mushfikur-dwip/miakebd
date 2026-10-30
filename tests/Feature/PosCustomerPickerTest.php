<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The till's customer box loads from /api/admin/users, which asked for the
 * customers permission alone. A manager or cashier who may run the till but
 * not manage customers got a 403 and an empty box - no customer, no sale.
 * Running the till is enough to pick a customer now; without the customers
 * permission the list only ever holds customers, never the staff roster.
 */
class PosCustomerPickerTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'pos-orders', 'customers', 'stock'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->person('Rima Akter', EnumRole::CUSTOMER);
        $this->person('Owner', EnumRole::ADMIN);
    }

    private function person(string $name, int $role, array $permissions = []): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '171111111' . $n, 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function names(string $query = ''): array
    {
        return collect($this->getJson('/api/admin/users' . $query)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    }

    /** The request PosComponent::customerList() makes. */
    private function tillQuery(): string
    {
        return '?order_column=id&order_type=asc&status=' . Status::ACTIVE . '&role_id=' . EnumRole::CUSTOMER;
    }

    public function test_a_manager_with_the_pos_permission_gets_the_customers_for_the_till(): void
    {
        Sanctum::actingAs($this->person('Manager', EnumRole::MANAGER, ['pos']));

        $this->assertSame(['Rima Akter'], $this->names($this->tillQuery()));
    }

    public function test_the_pos_orders_page_can_fill_its_customer_filter(): void
    {
        Sanctum::actingAs($this->person('Clerk', EnumRole::STUFF, ['pos-orders']));

        $this->assertSame(['Rima Akter'], $this->names($this->tillQuery()));
    }

    /** Leaving out role_id, or asking for another role, still shows customers only. */
    public function test_the_pos_permission_never_lists_staff(): void
    {
        Sanctum::actingAs($this->person('Manager', EnumRole::MANAGER, ['pos']));

        $this->assertSame(['Rima Akter'], $this->names());
        $this->assertSame(['Rima Akter'], $this->names('?role_id=' . EnumRole::ADMIN));
    }

    public function test_the_customers_permission_still_sees_every_account(): void
    {
        Sanctum::actingAs($this->person('Manager', EnumRole::MANAGER, ['customers']));

        $this->assertSame(['Manager', 'Owner', 'Rima Akter'], $this->names());
    }

    public function test_staff_with_neither_permission_cannot_list_anyone(): void
    {
        Sanctum::actingAs($this->person('Storeman', EnumRole::STUFF, ['stock']));

        $this->getJson('/api/admin/users' . $this->tillQuery())->assertForbidden();
    }
}
