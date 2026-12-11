<?php

namespace Tests\Feature;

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
 * Settings > Role permissions. The screen's only gate is `settings`, and the
 * service synced whatever ids arrived onto whatever role was in the URL - so
 * a role created to let someone configure the shop could tick every box on
 * its own role (and could strip the owner role of everything). An Admin
 * caller keeps today's behaviour.
 */
class RolePermissionGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['settings', 'pos', 'customers_edit', 'administrators_edit'];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() looks roles up by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        Role::findById(EnumRole::ADMIN, 'sanctum')->syncPermissions(Permission::all());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(int $role): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name'         => 'user' . $n,
            'username'     => 'user' . $n,
            'email'        => 'user' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '17' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function signIn(User $user): User
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    private function id(string $permission): int
    {
        return (int) Permission::findByName($permission, 'sanctum')->id;
    }

    // ------------------------------------------------------------ cases

    public function test_a_settings_holder_cannot_tick_every_box_on_their_own_role(): void
    {
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['settings']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($this->user(EnumRole::STUFF));

        $this->putJson('/api/admin/setting/permission/' . EnumRole::STUFF, [
            'permissions' => Permission::pluck('id')->all(),
        ])->assertStatus(422);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame(1, Role::findById(EnumRole::STUFF, 'sanctum')->permissions()->count());
    }

    public function test_a_settings_holder_cannot_rewrite_the_admin_role(): void
    {
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['settings']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($this->user(EnumRole::STUFF));

        $before = Role::findById(EnumRole::ADMIN, 'sanctum')->permissions()->count();

        $this->putJson('/api/admin/setting/permission/' . EnumRole::ADMIN, ['permissions' => []])
            ->assertStatus(422);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame($before, Role::findById(EnumRole::ADMIN, 'sanctum')->permissions()->count());
    }

    public function test_a_settings_holder_cannot_grant_a_permission_they_do_not_hold(): void
    {
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['settings']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($this->user(EnumRole::STUFF));

        $this->putJson('/api/admin/setting/permission/' . EnumRole::MANAGER, [
            'permissions' => [$this->id('administrators_edit')],
        ])->assertStatus(422);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame(0, Role::findById(EnumRole::MANAGER, 'sanctum')->permissions()->count());
    }

    public function test_a_settings_holder_may_still_pass_on_a_permission_they_hold(): void
    {
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['settings', 'pos']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($this->user(EnumRole::STUFF));

        $this->putJson('/api/admin/setting/permission/' . EnumRole::MANAGER, [
            'permissions' => [$this->id('pos')],
        ])->assertSuccessful();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertTrue(Role::findById(EnumRole::MANAGER, 'sanctum')->hasPermissionTo('pos'));
    }

    public function test_an_admin_still_syncs_any_role(): void
    {
        $this->signIn($this->user(EnumRole::ADMIN));

        $this->putJson('/api/admin/setting/permission/' . EnumRole::MANAGER, [
            'permissions' => Permission::pluck('id')->all(),
        ])->assertSuccessful();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame(
            count(self::PERMISSIONS),
            Role::findById(EnumRole::MANAGER, 'sanctum')->permissions()->count()
        );
    }
}
