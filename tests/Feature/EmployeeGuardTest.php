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
 * Who a staff member may create and edit on the Employees page.
 *
 * employees_edit used to mean "any non-admin row, any role, any branches":
 * a branch manager could PATCH their own row into a higher role and clear
 * their branch assignment, which BranchAccess reads as "every branch" - the
 * exact limit EnsureBranchAccess exists to impose. Admins keep full freedom.
 */
class EmployeeGuardTest extends TestCase
{
    use RefreshDatabase;

    /** Manager holds these; POS Operator holds one the Manager does not. */
    private const MANAGER_PERMISSIONS = ['employees', 'employees_create', 'employees_edit', 'employees_show', 'pos'];
    private const CASHIER_PERMISSIONS = ['pos'];
    private const SENIOR_PERMISSIONS  = ['pos', 'settings'];

    private Outlet $ramc;
    private Outlet $prime;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() looks roles up by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (array_unique(array_merge(self::MANAGER_PERMISSIONS, self::SENIOR_PERMISSIONS)) as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }

        // Manager: the branch persona. Stuff: strictly fewer permissions.
        // POS Operator: holds `settings`, which the Manager does not.
        Role::findById(EnumRole::ADMIN, 'sanctum')->syncPermissions(Permission::all());
        Role::findById(EnumRole::MANAGER, 'sanctum')->syncPermissions(self::MANAGER_PERMISSIONS);
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(self::CASHIER_PERMISSIONS);
        Role::findById(EnumRole::POS_OPERATOR, 'sanctum')->syncPermissions(self::SENIOR_PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->ramc  = $this->outlet('RAMC');
        $this->prime = $this->outlet('Prime');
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
    private function user(string $name, int $role, array $branches = []): User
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
        $user->outlets()->sync(collect($branches)->pluck('id')->all());

        return $user;
    }

    private function signIn(User $user): User
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    private function payload(array $extra = []): array
    {
        $n = ++$this->sequence;

        return $extra + [
            'name'                  => 'Rahim',
            'email'                 => 'rahim' . $n . '@example.test',
            'phone'                 => '18' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'country_code'          => '+880',
            'status'                => Status::ACTIVE,
            'role_id'               => EnumRole::STUFF,
            'password'              => '',
            'password_confirmation' => '',
        ];
    }

    // ------------------------------------------------------------ cases

    public function test_a_branch_manager_cannot_promote_themselves_and_shed_their_branches(): void
    {
        $manager = $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));

        $this->putJson('/api/admin/employee/' . $manager->id, $this->payload([
            'role_id'    => EnumRole::POS_OPERATOR,
            'outlet_ids' => [],
        ]))->assertStatus(422);

        $this->assertTrue($manager->fresh()->hasRole(EnumRole::MANAGER));
        $this->assertSame([$this->ramc->id], $manager->outlets()->pluck('outlets.id')->all());
    }

    /**
     * The case above is refused by the subset rule as well (POS Operator holds
     * `settings`, which the Manager does not). This one isolates the self-edit
     * rule: the new role carries strictly fewer permissions, no branches are
     * sent, so nothing but "nobody re-roles their own account" stands in the
     * way - and a role swap on one's own row is how a self-promotion would be
     * dressed up once the role ids are known.
     */
    public function test_a_manager_cannot_re_role_their_own_row_even_downwards(): void
    {
        $manager = $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));

        $this->putJson('/api/admin/employee/' . $manager->id, $this->payload([
            'role_id' => EnumRole::STUFF,
        ]))->assertStatus(422);

        $this->assertTrue($manager->fresh()->hasRole(EnumRole::MANAGER));
        $this->assertSame([$this->ramc->id], $manager->outlets()->pluck('outlets.id')->all());
    }

    public function test_a_branch_manager_cannot_grant_a_role_they_do_not_hold_themselves(): void
    {
        $manager = $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->putJson('/api/admin/employee/' . $cashier->id, $this->payload([
            'role_id'    => EnumRole::POS_OPERATOR,
            'outlet_ids' => [$this->ramc->id],
        ]))->assertStatus(422);

        $this->assertTrue($cashier->fresh()->hasRole(EnumRole::STUFF));
    }

    public function test_a_branch_manager_cannot_assign_a_branch_outside_their_own(): void
    {
        $manager = $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->putJson('/api/admin/employee/' . $cashier->id, $this->payload([
            'role_id'    => EnumRole::STUFF,
            'outlet_ids' => [$this->prime->id],
        ]))->assertStatus(422);

        $this->assertSame([$this->ramc->id], $cashier->outlets()->pluck('outlets.id')->all());
    }

    public function test_a_branch_manager_cannot_create_an_employee_without_a_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));

        $this->postJson('/api/admin/employee', $this->payload([
            'role_id'               => EnumRole::STUFF,
            'outlet_ids'            => [],
            'password'              => 'secret123',
            'password_confirmation' => 'secret123',
        ]))->assertStatus(422);

        $this->assertSame(0, User::where('name', 'Rahim')->count());
    }

    public function test_a_branch_manager_still_creates_a_cashier_in_their_own_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));

        $created = $this->postJson('/api/admin/employee', $this->payload([
            'role_id'               => EnumRole::STUFF,
            'outlet_ids'            => [$this->ramc->id],
            'password'              => 'secret123',
            'password_confirmation' => 'secret123',
        ]))->assertSuccessful();

        $rahim = User::findOrFail($created->json('data.id'));
        $this->assertTrue($rahim->hasRole(EnumRole::STUFF));
        $this->assertSame([$this->ramc->id], $rahim->outlets()->pluck('outlets.id')->all());
    }

    public function test_an_admin_still_clears_an_employees_branches(): void
    {
        $this->signIn($this->user('Owner', EnumRole::ADMIN));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->putJson('/api/admin/employee/' . $cashier->id, $this->payload([
            'role_id'    => EnumRole::POS_OPERATOR,
            'outlet_ids' => [],
        ]))->assertSuccessful();

        $this->assertTrue($cashier->fresh()->hasRole(EnumRole::POS_OPERATOR));
        $this->assertSame(0, $cashier->outlets()->count());
    }

    public function test_resetting_a_colleagues_password_needs_the_edit_permission(): void
    {
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['employees']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($this->user('Staff list viewer', EnumRole::STUFF));
        $manager = $this->user('Head office manager', EnumRole::MANAGER);

        $this->postJson('/api/admin/employee/change-password/' . $manager->id, [
            'password'              => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertForbidden();

        $this->assertTrue(password_verify('secret123', $manager->fresh()->password));
    }

    public function test_a_password_reset_signs_the_employee_out_everywhere(): void
    {
        $this->signIn($this->user('Owner', EnumRole::ADMIN));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);
        $cashier->createToken('till');

        $this->assertSame(1, $cashier->tokens()->count());

        $this->postJson('/api/admin/employee/change-password/' . $cashier->id, [
            'password'              => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertOk();

        $this->assertTrue(password_verify('newsecret', $cashier->fresh()->password));
        $this->assertSame(0, $cashier->tokens()->count());
    }

    public function test_an_unassigned_manager_is_not_branch_limited(): void
    {
        $this->signIn($this->user('Head office manager', EnumRole::MANAGER));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->putJson('/api/admin/employee/' . $cashier->id, $this->payload([
            'role_id'    => EnumRole::STUFF,
            'outlet_ids' => [$this->prime->id],
        ]))->assertSuccessful();

        $this->assertSame([$this->prime->id], $cashier->outlets()->pluck('outlets.id')->all());
    }
}
