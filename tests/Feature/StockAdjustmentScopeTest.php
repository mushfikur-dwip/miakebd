<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\StockAdjustmentType;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\StockAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Stock adjustments are branch-scoped - the history list already is
 * (StockAdjustmentService::list uses BranchAccess) - but the two id-bound
 * endpoints were not: EnsureBranchAccess::BOUND knows outlet, order and
 * cashEntry, never {stockAdjustment}. A one-branch staff member could read
 * another branch's adjustment detail and delete a row belonging to two
 * branches they may not touch.
 *
 * The guard passes when EITHER side is theirs: their own outgoing transfer to
 * another branch must stay visible, which is a daily workflow.
 */
class StockAdjustmentScopeTest extends TestCase
{
    use RefreshDatabase;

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
        Permission::findOrCreate('stock', 'sanctum');
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(['stock']);
        Role::findById(EnumRole::ADMIN, 'sanctum')->syncPermissions(['stock']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->ramc  = $this->outlet('RAMC');
        $this->prime = $this->outlet('Prime');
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

    /** @param Outlet[] $branches the assignment; none = every branch */
    private function signIn(int $role, array $branches = []): User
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
        $user->outlets()->sync(collect($branches)->pluck('id')->all());

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    private function adjustment(int $type, ?Outlet $from, ?Outlet $to, string $reference): StockAdjustment
    {
        return StockAdjustment::create([
            'type'           => $type,
            'from_outlet_id' => $from?->id,
            'to_outlet_id'   => $to?->id,
            'date'           => now(),
            'reference_no'   => $reference,
        ]);
    }

    public function test_branch_staff_cannot_open_another_branchs_adjustment(): void
    {
        $other = $this->adjustment(StockAdjustmentType::ADD, null, $this->prime, 'PO-PRIME');
        $this->signIn(EnumRole::STUFF, [$this->ramc]);

        $response = $this->getJson('/api/admin/stock/adjustment/show/' . $other->id);

        $this->assertSame(403, $response->status());
        $this->assertSame(trans('all.message.branch_not_allowed'), $response->json('message'));
    }

    public function test_branch_staff_cannot_delete_another_branchs_adjustment(): void
    {
        $other = $this->adjustment(StockAdjustmentType::TRANSFER, $this->prime, $this->prime, 'TR-PRIME');
        $this->signIn(EnumRole::STUFF, [$this->ramc]);

        $this->deleteJson('/api/admin/stock/adjustment/' . $other->id)->assertStatus(403);

        $this->assertDatabaseHas('stock_adjustments', ['id' => $other->id]);
    }

    public function test_a_transfer_out_of_their_own_branch_stays_readable(): void
    {
        $mine = $this->adjustment(StockAdjustmentType::TRANSFER, $this->ramc, $this->prime, 'TR-MINE');
        $this->signIn(EnumRole::STUFF, [$this->ramc]);

        $this->getJson('/api/admin/stock/adjustment/show/' . $mine->id)
            ->assertOk()
            ->assertJsonPath('data.reference_no', 'TR-MINE');
    }

    public function test_an_admin_still_opens_every_branchs_adjustment(): void
    {
        $other = $this->adjustment(StockAdjustmentType::ADD, null, $this->prime, 'PO-PRIME');
        $this->signIn(EnumRole::ADMIN);

        $this->getJson('/api/admin/stock/adjustment/show/' . $other->id)
            ->assertOk()
            ->assertJsonPath('data.reference_no', 'PO-PRIME');
    }

    public function test_unassigned_staff_still_open_every_branchs_adjustment(): void
    {
        $other = $this->adjustment(StockAdjustmentType::ADD, null, $this->prime, 'PO-PRIME');
        $this->signIn(EnumRole::STUFF);

        $this->getJson('/api/admin/stock/adjustment/show/' . $other->id)
            ->assertOk()
            ->assertJsonPath('data.reference_no', 'PO-PRIME');
    }
}
