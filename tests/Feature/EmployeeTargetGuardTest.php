<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * WHO an employee write may be aimed at, as opposed to what it hands out
 * (EmployeeGuardTest).
 *
 * employees_edit used to reach every non-admin row in the shop: a branch
 * manager could reset the password of a cashier in another branch - a branch
 * they may not even book a sale in - or of a colleague whose role carries
 * permissions the manager does not hold, and then sign in as them. Delete and
 * the photo were open the same way.
 *
 * Admins keep full freedom, and so does a manager with no branch assignment,
 * who is not branch-limited at all (App\Support\BranchAccess).
 */
class EmployeeTargetGuardTest extends TestCase
{
    use RefreshDatabase;

    /** Manager holds these; POS Operator holds `settings`, which the Manager does not. */
    private const MANAGER_PERMISSIONS = ['employees', 'employees_create', 'employees_edit', 'employees_show', 'employees_delete', 'pos'];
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

    private function payload(User $employee, array $extra = []): array
    {
        return $extra + [
            'name'                  => 'Renamed',
            'email'                 => $employee->email,
            'phone'                 => $employee->phone,
            'country_code'          => '+880',
            'status'                => Status::ACTIVE,
            'role_id'               => EnumRole::STUFF,
            'password'              => '',
            'password_confirmation' => '',
        ];
    }

    private function newPassword(User $employee): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/employee/change-password/' . $employee->id, [
            'password'              => 'takenOver123',
            'password_confirmation' => 'takenOver123',
        ]);
    }

    private function stillSecret(User $employee): void
    {
        $this->assertTrue(password_verify('secret123', User::findOrFail($employee->id)->password));
    }

    // ------------------------------------- upwards: a role the caller lacks

    public function test_a_manager_cannot_reset_the_password_of_a_colleague_who_holds_more(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $senior = $this->user('RAMC senior', EnumRole::POS_OPERATOR, [$this->ramc]);

        $this->newPassword($senior)->assertStatus(422);

        $this->stillSecret($senior);
    }

    public function test_a_manager_cannot_edit_a_colleague_who_holds_more(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $senior = $this->user('RAMC senior', EnumRole::POS_OPERATOR, [$this->ramc]);

        // role_id STUFF on its own passes the "what may I hand out" rule, so
        // only the target's own role stands in the way.
        $this->putJson('/api/admin/employee/' . $senior->id, $this->payload($senior, [
            'outlet_ids' => [$this->ramc->id],
        ]))->assertStatus(422);

        $this->assertSame('RAMC senior', User::findOrFail($senior->id)->name);
    }

    public function test_a_manager_cannot_delete_a_colleague_who_holds_more(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $senior = $this->user('RAMC senior', EnumRole::POS_OPERATOR, [$this->ramc]);

        $this->deleteJson('/api/admin/employee/' . $senior->id)->assertStatus(422);

        $this->assertNotNull(User::find($senior->id));
    }

    public function test_a_manager_cannot_set_the_photo_of_a_colleague_who_holds_more(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $senior = $this->user('RAMC senior', EnumRole::POS_OPERATOR, [$this->ramc]);

        $this->post('/api/admin/employee/change-image/' . $senior->id, [
            'image' => UploadedFile::fake()->image('face.jpg', 60, 60),
        ])->assertStatus(422);
    }

    // ------------------------------------- across: another branch's employee

    public function test_a_branch_manager_cannot_reset_a_password_in_another_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('Prime cashier', EnumRole::STUFF, [$this->prime]);

        $this->newPassword($cashier)->assertStatus(422);

        $this->stillSecret($cashier);
    }

    public function test_a_branch_manager_cannot_edit_an_employee_of_another_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('Prime cashier', EnumRole::STUFF, [$this->prime]);

        // Moving somebody else's cashier into one's own branch: the branches
        // asked for are the caller's own, so assertMayAssign() is happy.
        $this->putJson('/api/admin/employee/' . $cashier->id, $this->payload($cashier, [
            'outlet_ids' => [$this->ramc->id],
        ]))->assertStatus(422);

        $this->assertSame([$this->prime->id], User::findOrFail($cashier->id)->outlets()->pluck('outlets.id')->all());
    }

    public function test_a_branch_manager_cannot_delete_an_employee_of_another_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('Prime cashier', EnumRole::STUFF, [$this->prime]);

        $this->deleteJson('/api/admin/employee/' . $cashier->id)->assertStatus(422);

        $this->assertNotNull(User::find($cashier->id));
    }

    /**
     * The one case the shop owner will ring about, pinned on purpose: a
     * colleague with NO branch assignment works in every branch, so they share
     * none of a branch manager's own and the manager cannot touch them. Such a
     * row needs an Admin, or a branch assignment of its own.
     */
    public function test_a_branch_manager_cannot_reset_the_password_of_an_unassigned_colleague(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $everywhere = $this->user('Floating cashier', EnumRole::STUFF);

        $this->newPassword($everywhere)->assertStatus(422);

        $this->stillSecret($everywhere);
    }

    public function test_a_branch_manager_cannot_set_the_photo_of_an_employee_of_another_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('Prime cashier', EnumRole::STUFF, [$this->prime]);

        $this->post('/api/admin/employee/change-image/' . $cashier->id, [
            'image' => UploadedFile::fake()->image('face.jpg', 60, 60),
        ])->assertStatus(422);
    }

    // ------------------------------------------------- what stays possible

    public function test_a_branch_manager_still_resets_a_password_in_their_own_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->newPassword($cashier)->assertOk();

        $this->assertTrue(password_verify('takenOver123', User::findOrFail($cashier->id)->password));
    }

    public function test_an_unassigned_manager_still_resets_a_password_in_any_branch(): void
    {
        $this->signIn($this->user('Head office manager', EnumRole::MANAGER));
        $cashier = $this->user('Prime cashier', EnumRole::STUFF, [$this->prime]);

        $this->newPassword($cashier)->assertOk();

        $this->assertTrue(password_verify('takenOver123', User::findOrFail($cashier->id)->password));
    }

    public function test_an_admin_still_resets_the_password_of_a_senior_in_another_branch(): void
    {
        $this->signIn($this->user('Owner', EnumRole::ADMIN, [$this->ramc]));
        $senior = $this->user('Prime senior', EnumRole::POS_OPERATOR, [$this->prime]);

        $this->newPassword($senior)->assertOk();

        $this->assertTrue(password_verify('takenOver123', User::findOrFail($senior->id)->password));
    }

    public function test_a_manager_still_deletes_a_cashier_of_their_own_branch(): void
    {
        $this->signIn($this->user('RAMC manager', EnumRole::MANAGER, [$this->ramc]));
        $cashier = $this->user('RAMC cashier', EnumRole::STUFF, [$this->ramc]);

        $this->deleteJson('/api/admin/employee/' . $cashier->id)->assertStatus(202);

        $this->assertNull(User::find($cashier->id));
    }
}
