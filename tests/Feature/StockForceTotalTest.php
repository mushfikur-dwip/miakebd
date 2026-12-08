<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Enums\StockAdjustmentType;
use App\Events\SendLowStockTelegram;
use App\Models\CashPinFailure;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Services\CashPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * "Force total correction" on the stock edit dialog (owner, 2026-10-21).
 *
 * The everyday edit only adds. This is the other way in: count the shelf,
 * type the real number, and that number becomes the branch's stock - lower
 * included. Because it can take stock away, it sits behind the branch cash
 * PIN, with the same lockout and failure log as the cash drawer.
 *
 * A refused request rolls back more than its own work under RefreshDatabase
 * (see the failed-request memory), so each refusal is its test's last request.
 */
class StockForceTotalTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Outlet $second;
    private Product $soap;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendLowStockTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('stock', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = $this->user('Owner', EnumRole::MANAGER);
        $owner->givePermissionTo('stock');
        Sanctum::actingAs($owner);

        $this->main   = $this->outlet('Main');
        $this->second = $this->outlet('Second');
        $this->soap   = Product::create([
            'name' => 'Soap', 'slug' => 'soap', 'sku' => 'SOAP1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name, int $role): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => $name . ', Dhaka', 'status' => Status::ACTIVE,
        ]);
    }

    private function holds(?Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => $outlet?->id, 'model_type' => Product::class,
            'model_id' => $this->soap->id, 'item_type' => Product::class, 'item_id' => $this->soap->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function onShelf(?Outlet $outlet): int
    {
        return (int) Stock::where('item_type', Product::class)->where('item_id', $this->soap->id)
            ->where('status', Status::ACTIVE)->where('outlet_id', $outlet?->id)->sum('quantity');
    }

    /** @param array<int, array{outlet_id: int|null, total: mixed}> $totals */
    private function force(array $totals, string $pin = CashPinService::DEFAULT_PIN)
    {
        return $this->postJson('/api/admin/stock/force-total', [
            'product_id' => $this->soap->id, 'variation_id' => 0,
            'outlet_id'  => $this->main->id, 'pin' => $pin,
            'totals'     => json_encode($totals),
        ]);
    }

    // ------------------------------------------------------------ the PIN

    public function test_a_wrong_pin_changes_nothing_and_is_logged(): void
    {
        $this->holds($this->main, 10);

        $this->force([['outlet_id' => $this->main->id, 'total' => 3]], '00000')->assertStatus(422);

        $this->assertSame(10, $this->onShelf($this->main));
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(1, CashPinFailure::where('action', 'stock_force_total')->count());
    }

    public function test_staff_without_the_stock_permission_cannot_force_a_total(): void
    {
        Sanctum::actingAs($this->user('Clerk', EnumRole::MANAGER));

        $this->force([['outlet_id' => $this->main->id, 'total' => 3]])->assertForbidden();
    }

    // -------------------------------------------------- what it writes

    public function test_the_typed_total_becomes_the_branch_stock_even_when_lower(): void
    {
        $this->holds($this->main, 10);

        $this->force([['outlet_id' => $this->main->id, 'total' => 7]])->assertOk();

        $this->assertSame(7, $this->onShelf($this->main));

        // On the record as its own correction: which branch, from what to what,
        // and who - so the history explains where the three units went.
        $adjustment = StockAdjustment::sole();
        $this->assertSame(StockAdjustmentType::RECALCULATE, $adjustment->type);
        $this->assertSame($this->main->id, $adjustment->to_outlet_id);
        $this->assertStringContainsString('Force total correction', $adjustment->note);
        $this->assertStringContainsString('10', $adjustment->note);
        $this->assertStringContainsString('7', $adjustment->note);
        $this->assertNotNull($adjustment->creator_id);
    }

    public function test_an_oversold_branch_is_set_to_what_was_counted(): void
    {
        $this->holds($this->main, -2);

        $this->force([['outlet_id' => $this->main->id, 'total' => 5]])->assertOk();

        $this->assertSame(5, $this->onShelf($this->main));
    }

    public function test_a_branch_left_out_is_untouched(): void
    {
        $this->holds($this->main, 4);
        $this->holds($this->second, 6);

        $this->force([['outlet_id' => $this->main->id, 'total' => 9]])->assertOk();

        $this->assertSame(9, $this->onShelf($this->main));
        $this->assertSame(6, $this->onShelf($this->second));
    }

    public function test_several_branches_are_corrected_in_one_save(): void
    {
        $this->holds($this->main, 4);
        $this->holds($this->second, 6);

        $this->force([
            ['outlet_id' => $this->main->id, 'total' => 0],
            ['outlet_id' => $this->second->id, 'total' => 11],
        ])->assertOk();

        $this->assertSame(0, $this->onShelf($this->main));
        $this->assertSame(11, $this->onShelf($this->second));
        $this->assertSame(2, StockAdjustment::count(), 'one record per branch');
    }

    public function test_a_total_that_matches_the_record_writes_nothing(): void
    {
        $this->holds($this->main, 4);

        $this->force([['outlet_id' => $this->main->id, 'total' => 4]])->assertOk();

        $this->assertSame(0, StockAdjustment::count());
    }

    /**
     * Delivery orders draw on the unassigned pool, which is why it runs below
     * zero. A physical count of the branches already reflects those parcels,
     * so the pool has to be clearable too, or the total could never match.
     */
    public function test_the_unassigned_pool_can_be_brought_back_to_zero(): void
    {
        $this->holds($this->main, 8);
        $this->holds(null, -3);

        $this->force([['outlet_id' => 0, 'total' => 0]])->assertOk();

        $this->assertSame(0, $this->onShelf(null));
        $this->assertSame(8, $this->onShelf($this->main));
    }

    // -------------------------------------------------- refused input

    public function test_a_negative_total_is_refused_before_the_pin_is_tried(): void
    {
        $this->holds($this->main, 4);

        $this->force([['outlet_id' => $this->main->id, 'total' => -1]])->assertStatus(422);

        $this->assertSame(4, $this->onShelf($this->main));
        $this->assertSame(0, CashPinFailure::count(), 'a typo is not a PIN attempt');
    }

    public function test_a_fractional_total_is_refused(): void
    {
        $this->force([['outlet_id' => $this->main->id, 'total' => 2.5]])->assertStatus(422);
    }

    public function test_the_same_branch_twice_is_refused(): void
    {
        $this->force([
            ['outlet_id' => $this->main->id, 'total' => 2],
            ['outlet_id' => $this->main->id, 'total' => 5],
        ])->assertStatus(422);
    }

    public function test_an_unknown_branch_is_refused(): void
    {
        $this->force([['outlet_id' => 9999, 'total' => 2]])->assertStatus(422);
    }
}
