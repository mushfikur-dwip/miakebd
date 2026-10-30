<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The admin Customers page takes any user id, and CustomerService decided
 * "is this a customer?" by comparing a constant against a constant - always
 * yes. So a staff member with nothing but the customers permission could set
 * a new password on the Admin account and sign in as the owner. Every method
 * there now checks the TARGET's roles: a plain customer, nothing else.
 */
class CustomerRoleGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['customers', 'customers_edit', 'customers_show', 'customers_delete'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The admin first, the customer last: destroy() keeps user id 2 as a
        // demo account, so the customer must not land on that id.
        $this->admin = $this->user('owner', EnumRole::ADMIN);
        $clerk       = $this->user('clerk', EnumRole::STUFF);
        $this->customer = $this->user('rima', EnumRole::CUSTOMER);

        $clerk->givePermissionTo(['customers', 'customers_edit', 'customers_show', 'customers_delete']);
        Sanctum::actingAs($clerk);
    }

    private function user(string $slug, int $role): User
    {
        $user = User::create([
            'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('secret123'),
            'phone' => '17' . random_int(10000000, 99999999), 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function profile(User $user, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Renamed', 'email' => $user->email, 'phone' => $user->phone, 'country_code' => '+880',
            'status' => Status::ACTIVE,
        ];
    }

    private function newPassword(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/customer/change-password/' . $user->id, [
            'password' => 'owned-now-1', 'password_confirmation' => 'owned-now-1',
        ]);
    }

    public function test_staff_cannot_change_an_admins_password(): void
    {
        $this->newPassword($this->admin)
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.permission_denied'));

        $this->assertTrue(Hash::check('secret123', $this->admin->fresh()->password));
    }

    public function test_staff_cannot_rewrite_an_admins_profile(): void
    {
        $this->postJson('/api/admin/customer/' . $this->admin->id, $this->profile($this->admin, [
            'email' => 'taken@example.com', 'password' => 'owned-now-1', 'password_confirmation' => 'owned-now-1',
        ]))->assertStatus(422)->assertJsonPath('message', trans('all.message.permission_denied'));

        $admin = $this->admin->fresh();
        $this->assertSame('owner@example.com', $admin->email);
        $this->assertTrue(Hash::check('secret123', $admin->password));
    }

    public function test_staff_cannot_read_photograph_or_delete_an_admin_through_the_customers_page(): void
    {
        $this->getJson('/api/admin/customer/show/' . $this->admin->id)->assertStatus(422);

        $this->post('/api/admin/customer/change-image/' . $this->admin->id, [
            'image' => UploadedFile::fake()->image('owner.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->deleteJson('/api/admin/customer/' . $this->admin->id)->assertStatus(422);

        $this->assertNotNull(User::find($this->admin->id));
        $this->assertSame(0, $this->admin->fresh()->getMedia('profile')->count());
    }

    /** Holding the Customer role as well does not make a staff account a customer. */
    public function test_a_staff_member_who_also_shops_here_is_still_not_a_customer_record(): void
    {
        $this->admin->assignRole(EnumRole::CUSTOMER);

        $this->newPassword($this->admin)->assertStatus(422);

        $this->assertTrue(Hash::check('secret123', $this->admin->fresh()->password));
    }

    public function test_the_same_requests_still_manage_a_real_customer(): void
    {
        $this->newPassword($this->customer)->assertOk();
        $this->assertTrue(Hash::check('owned-now-1', $this->customer->fresh()->password));

        $this->postJson('/api/admin/customer/' . $this->customer->id, $this->profile($this->customer))->assertOk();
        $this->assertSame('Renamed', $this->customer->fresh()->name);

        $this->getJson('/api/admin/customer/show/' . $this->customer->id)->assertOk();
        $this->deleteJson('/api/admin/customer/' . $this->customer->id)->assertStatus(202);
        $this->assertNull(User::find($this->customer->id));
    }
}
