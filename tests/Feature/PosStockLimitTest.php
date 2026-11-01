<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Support\StockPolicy;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Sold beyond stock (2026-10-31): with the "stock cannot be zero" switch on,
 * the till must stop a counted product at what the branch holds before
 * checkout. The server tells it which products are limited and which are out.
 */
class PosStockLimitTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('pos', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $cashier = User::create([
            'name' => 'Cashier', 'username' => 'cashier', 'email' => 'cashier@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $cashier->assignRole(EnumRole::POS_OPERATOR);
        $cashier->givePermissionTo('pos');
        Sanctum::actingAs($cashier);

        $this->main = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => 'Main, Dhaka', 'status' => Status::ACTIVE,
        ]);
        $this->product('Mask', Ask::YES, 0);
        $this->product('Toner', Ask::YES, 5);
        $this->product('Gift', Ask::NO, 0);
    }

    private function product(string $name, int $counted, int $held): void
    {
        $product = Product::create([
            'name' => $name, 'slug' => strtolower($name), 'sku' => strtoupper($name) . '1', 'status' => Status::ACTIVE,
            'can_purchasable' => $counted, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
        if ($held) {
            Stock::create([
                'product_id' => $product->id, 'outlet_id' => $this->main->id, 'model_type' => Product::class,
                'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
                'quantity' => $held, 'status' => Status::ACTIVE,
            ]);
        }
    }

    /** name => [stock_limited, stock_out] as the till's product grid receives them. */
    private function flags(): array
    {
        $rows = $this->getJson('/api/admin/product/pos-products?paginate=0&status=' . Status::ACTIVE . '&outlet_id=' . $this->main->id)
            ->assertOk()->json('data');

        return collect($rows)->mapWithKeys(fn($row) => [$row['name'] => [$row['stock_limited'] ?? null, $row['stock_out'] ?? null]])
            ->sortKeys()->all();
    }

    public function test_with_the_switch_on_counted_products_are_limited_and_empty_ones_out(): void
    {
        $this->assertSame([
            'Gift'  => [false, false], // uncounted: never refused
            'Mask'  => [true, true],
            'Toner' => [true, false],
        ], $this->flags());
    }

    public function test_with_the_switch_off_nothing_is_limited(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();

        $this->assertSame([
            'Gift'  => [false, false],
            'Mask'  => [false, false],
            'Toner' => [false, false],
        ], $this->flags());
    }

    public function test_the_product_popup_gets_the_same_flags(): void
    {
        $mask = Product::where('name', 'Mask')->firstOrFail();

        $data = $this->getJson('/api/admin/product/pos-product/' . $mask->id . '?outlet_id=' . $this->main->id)->assertOk()->json('data');
        $this->assertSame([true, true], [$data['stock_limited'] ?? null, $data['stock_out'] ?? null]);
    }
}
