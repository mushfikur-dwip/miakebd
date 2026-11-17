<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Setting a CUSTOMER's password or photo from the Customers page is a write,
 * and it used to be guarded by `customers` - the plain menu/read permission
 * every role that may open the page holds. So a read-only clerk could give
 * themselves the password of any shopper's account (and, since the same reset
 * signs that shopper out everywhere, take it over quietly) or replace the
 * photograph on the row.
 *
 * The administrator and employee pages were repaired the same way
 * (authz-admin-3/4): the write asks for the _edit permission, the read ones
 * stay where they were.
 */
class CustomerWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['customers', 'customers_show', 'customers_edit'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->customer = $this->user('rima', EnumRole::CUSTOMER);
    }

    private function user(string $slug, int $role): User
    {
        $user = User::create([
            'name'         => $slug,
            'username'     => $slug . random_int(1, 999999),
            'email'        => $slug . random_int(1, 999999) . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => '17' . random_int(10000000, 99999999),
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** A clerk who may open the Customers page and read a row, and nothing more. */
    private function readOnlyClerk(): User
    {
        $clerk = $this->user('clerk', EnumRole::STUFF);
        $clerk->givePermissionTo(['customers', 'customers_show']);

        return $clerk;
    }

    private function editingClerk(): User
    {
        $clerk = $this->user('editor', EnumRole::STUFF);
        $clerk->givePermissionTo(['customers', 'customers_show', 'customers_edit']);

        return $clerk;
    }

    private function actAs(User $staff): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($staff);
    }

    // ------------------------------------------------------------ cases

    public function test_a_read_only_clerk_cannot_set_a_customers_password(): void
    {
        $this->actAs($this->readOnlyClerk());

        $this->postJson('/api/admin/customer/change-password/' . $this->customer->id, [
            'password'              => 'takenOver123',
            'password_confirmation' => 'takenOver123',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('secret123', $this->customer->fresh()->password));
    }

    public function test_a_read_only_clerk_cannot_replace_a_customers_photo(): void
    {
        $this->actAs($this->readOnlyClerk());

        $this->post('/api/admin/customer/change-image/' . $this->customer->id, [
            'image' => UploadedFile::fake()->image('face.jpg', 60, 60),
        ])->assertForbidden();
    }

    public function test_a_read_only_clerk_can_still_read_a_customer(): void
    {
        $this->actAs($this->readOnlyClerk());

        $this->getJson('/api/admin/customer/show/' . $this->customer->id)
            ->assertOk()
            ->assertJsonPath('data.id', $this->customer->id);
    }

    public function test_a_clerk_with_the_edit_tick_still_sets_the_password(): void
    {
        $this->actAs($this->editingClerk());

        $this->postJson('/api/admin/customer/change-password/' . $this->customer->id, [
            'password'              => 'brandNew123',
            'password_confirmation' => 'brandNew123',
        ])->assertOk();

        $this->assertTrue(Hash::check('brandNew123', $this->customer->fresh()->password));
    }
}
