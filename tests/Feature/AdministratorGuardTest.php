<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Administrators screen writes to users.{name,email,phone,password}. Every
 * other method on that controller refuses a target that is not an Admin, and
 * destroy() additionally refuses the shop owner's row - update() did not, and
 * its route binds a plain User, so `administrators_edit` was a licence to
 * rewrite the login of the owner or of any shopper.
 */
class AdministratorGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() resolves roles by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['administrators_edit', 'administrators_show'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(int $role, int $guest = Ask::NO): User
    {
        $slug = 'user' . random_int(1, 999999);

        $user = User::create([
            'name'         => $slug,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => Hash::make('secret123'),
            'phone'        => '017' . random_int(10000000, 99999999),
            'country_code' => '+880',
            'is_guest'     => $guest,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function payload(): array
    {
        return [
            'name'                  => 'Taken Over',
            'email'                 => 'attacker' . random_int(1, 999999) . '@example.com',
            'phone'                 => '019' . random_int(10000000, 99999999),
            'country_code'          => '+880',
            'status'                => Status::ACTIVE,
            'password'              => 'attacker123',
            'password_confirmation' => 'attacker123',
        ];
    }

    public function test_administrator_update_refuses_a_target_without_the_admin_role(): void
    {
        $owner    = $this->user(EnumRole::ADMIN);      // id 1
        $customer = $this->user(EnumRole::CUSTOMER);
        $staff    = $this->user(EnumRole::STUFF);
        Role::findById(EnumRole::STUFF, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($staff);

        $this->postJson("/api/admin/administrator/{$customer->id}", $this->payload())
            ->assertStatus(422);

        $fresh = $customer->fresh();
        $this->assertSame($customer->email, $fresh->email);
        $this->assertTrue(Hash::check('secret123', $fresh->password));
        $this->assertSame(1, (int) $owner->id);
    }

    public function test_administrator_update_refuses_the_owner_row_for_anyone_else(): void
    {
        $owner = $this->user(EnumRole::ADMIN);         // id 1
        $other = $this->user(EnumRole::ADMIN);
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($other);

        $this->assertSame(1, (int) $owner->id);

        $this->postJson("/api/admin/administrator/{$owner->id}", $this->payload())
            ->assertStatus(422);

        $fresh = $owner->fresh();
        $this->assertSame($owner->email, $fresh->email);
        $this->assertTrue(Hash::check('secret123', $fresh->password));
    }

    public function test_the_owner_can_still_edit_their_own_row(): void
    {
        $owner = $this->user(EnumRole::ADMIN);         // id 1
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($owner);

        $this->assertSame(1, (int) $owner->id);

        $this->postJson("/api/admin/administrator/{$owner->id}", $this->payload())
            ->assertOk();

        $this->assertSame('Taken Over', $owner->fresh()->name);
    }

    public function test_resetting_an_administrators_password_needs_the_edit_permission(): void
    {
        $owner  = $this->user(EnumRole::ADMIN);        // id 1
        $viewer = $this->user(EnumRole::ADMIN);
        $target = $this->user(EnumRole::ADMIN);
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_show');
        Sanctum::actingAs($viewer);

        $this->postJson("/api/admin/administrator/change-password/{$target->id}", [
            'password'              => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('secret123', $target->fresh()->password));
        $this->assertSame(1, (int) $owner->id);
    }

    public function test_a_password_reset_signs_the_target_out_everywhere(): void
    {
        $owner  = $this->user(EnumRole::ADMIN);        // id 1
        $caller = $this->user(EnumRole::ADMIN);
        $target = $this->user(EnumRole::ADMIN);
        $target->createToken('panel');
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($caller);

        $this->assertSame(1, $target->tokens()->count());

        $this->postJson("/api/admin/administrator/change-password/{$target->id}", [
            'password'              => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertOk();

        $this->assertTrue(Hash::check('newsecret', $target->fresh()->password));
        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame(1, (int) $owner->id);
    }

    public function test_only_the_owner_may_reset_the_owners_password(): void
    {
        $owner  = $this->user(EnumRole::ADMIN);        // id 1
        $caller = $this->user(EnumRole::ADMIN);
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($caller);

        $this->assertSame(1, (int) $owner->id);

        $this->postJson("/api/admin/administrator/change-password/{$owner->id}", [
            'password'              => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('secret123', $owner->fresh()->password));
    }

    public function test_an_admin_can_still_edit_another_admin(): void
    {
        $owner  = $this->user(EnumRole::ADMIN);        // id 1
        $caller = $this->user(EnumRole::ADMIN);
        $target = $this->user(EnumRole::ADMIN);
        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo('administrators_edit');
        Sanctum::actingAs($caller);

        $this->postJson("/api/admin/administrator/{$target->id}", $this->payload())
            ->assertOk();

        $this->assertSame('Taken Over', $target->fresh()->name);
        $this->assertSame(1, (int) $owner->id);
    }
}
