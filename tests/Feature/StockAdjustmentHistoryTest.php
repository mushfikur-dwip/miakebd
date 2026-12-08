<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Enums\StockAdjustmentType;
use App\Events\SendLowStockTelegram;
use App\Exports\StockExport;
use App\Http\Requests\PaginateRequest;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Stock Adjustment history (2026-10-31 audit): the list sorts only by a
 * column it knows, can be narrowed to one branch on either side of a
 * transfer, shows a branch-bound cashier only their own branch's movements,
 * and each row opens to the products it moved. The stock Excel export names a
 * variation after its product with a space, as the page does.
 */
class StockAdjustmentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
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

        $this->owner = $this->user('Owner', EnumRole::MANAGER);
        $this->owner->givePermissionTo('stock');
        Sanctum::actingAs($this->owner);

        $this->main   = $this->outlet('Main');
        $this->second = $this->outlet('Second');
        $this->soap   = $this->product('Soap');
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name, ?int $role = null): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => $name . ', Dhaka', 'status' => Status::ACTIVE,
        ]);
    }

    private function product(string $name): Product
    {
        return Product::create([
            'name' => $name, 'slug' => strtolower($name), 'sku' => strtoupper($name) . '1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function holds(Product $product, ?Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => $outlet?->id, 'model_type' => Product::class, 'model_id' => $product->id,
            'item_type' => Product::class, 'item_id' => $product->id, 'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function adjust(int $type, ?Outlet $from, ?Outlet $to, int $quantity, string $date, string $reference = ''): int
    {
        $response = $this->postJson('/api/admin/stock/adjustment', [
            'type' => $type, 'from_outlet_id' => $from?->id, 'to_outlet_id' => $to?->id, 'date' => $date,
            'reference_no' => $reference,
            'products' => json_encode([[
                'product_id' => $this->soap->id, 'variation_id' => 0, 'sku' => 'SOAP1', 'variation_names' => null, 'quantity' => $quantity,
            ]]),
        ]);
        $response->assertCreated();

        return (int) $response->json('data.id');
    }

    /** Three movements: goods into Main, some of them over to Second, more straight into Second. */
    private function threeMovements(): array
    {
        $this->holds($this->soap, $this->main, 10);

        return [
            'add_main'   => $this->adjust(StockAdjustmentType::ADD, null, $this->main, 5, '2026-10-01 10:00', 'PO-1'),
            'transfer'   => $this->adjust(StockAdjustmentType::TRANSFER, $this->main, $this->second, 4, '2026-10-10 10:00', 'TR-1'),
            'add_second' => $this->adjust(StockAdjustmentType::ADD, null, $this->second, 2, '2026-10-20 10:00', 'PO-2'),
        ];
    }

    private function references(array $query): array
    {
        return array_column(
            $this->getJson('/api/admin/stock/adjustment?' . http_build_query(['paginate' => 1, 'per_page' => 10] + $query))
                ->assertOk()
                ->json('data'),
            'reference_no'
        );
    }

    // -------------------------------------------------------------- list

    public function test_the_history_sorts_only_by_a_column_it_knows(): void
    {
        $this->threeMovements();

        // The default: newest first.
        $this->assertSame(['PO-2', 'TR-1', 'PO-1'], $this->references([]));
        $this->assertSame(['PO-1', 'TR-1', 'PO-2'], $this->references(['order_column' => 'date', 'order_type' => 'asc']));
        // A column the page never offers, and a direction that is not one: the default order, not an error.
        $this->assertSame(['PO-2', 'TR-1', 'PO-1'], $this->references(['order_column' => 'creator_type', 'order_type' => 'sideways']));
    }

    public function test_the_history_can_be_narrowed_to_a_branch_on_either_side(): void
    {
        $this->threeMovements();

        $this->assertSame(['PO-2', 'TR-1'], $this->references(['outlet_id' => $this->second->id]), 'into Second, and the transfer that reached it');
        $this->assertSame(['TR-1', 'PO-1'], $this->references(['outlet_id' => $this->main->id]), 'into Main, and the transfer that left it');
        $this->assertSame(['PO-2', 'PO-1'], $this->references(['type' => StockAdjustmentType::ADD]));
    }

    public function test_a_branch_bound_cashier_sees_only_movements_touching_their_branch(): void
    {
        $this->threeMovements();

        $cashier = $this->user('Second Cashier', EnumRole::STUFF);
        $cashier->givePermissionTo('stock');
        $cashier->outlets()->attach($this->second->id);
        Sanctum::actingAs($cashier);

        $this->assertSame(['PO-2', 'TR-1'], $this->references([]));
    }

    // -------------------------------------------------------------- show

    public function test_a_row_opens_to_the_products_it_moved(): void
    {
        $ids = $this->threeMovements();

        $this->getJson('/api/admin/stock/adjustment/show/' . $ids['transfer'])
            ->assertOk()
            ->assertJsonPath('data.type', StockAdjustmentType::TRANSFER)
            ->assertJsonPath('data.from_outlet', 'Main')
            ->assertJsonPath('data.to_outlet', 'Second')
            ->assertJsonPath('data.creator', 'Owner')
            ->assertJsonPath('data.reference_no', 'TR-1')
            // A transfer leaves one row per side; both name the product and the moved amount.
            ->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.products.0.product_name', 'Soap')
            ->assertJsonPath('data.products.0.quantity', 4)
            ->assertJsonPath('data.products.1.quantity', 4);
    }

    // ------------------------------------------------------------ export

    public function test_the_export_names_a_variation_after_its_product_with_a_space(): void
    {
        $rows = [
            ['product_name' => 'Soap', 'variation_names' => 'Red | 50ml', 'sku' => 'SOAP-R', 'stock' => 3, 'billed_beyond' => 0,
                'status' => Status::ACTIVE, 'outlet_stocks' => [['outlet_name' => 'Main', 'quantity' => 3, 'billed_beyond' => 0]]],
            ['product_name' => 'Toner', 'variation_names' => null, 'sku' => 'TONER1', 'stock' => 0, 'billed_beyond' => 2,
                'status' => Status::ACTIVE, 'outlet_stocks' => []],
        ];
        $service = new class($rows) extends StockService {
            public function __construct(private array $rows)
            {
            }

            public function list(PaginateRequest $request)
            {
                return $this->rows;
            }
        };
        $request = PaginateRequest::create('/api/admin/stock/export', 'GET', ['paginate' => 1, 'per_page' => 10]);
        $request->setContainer(app())->validateResolved();

        $sheet = (new StockExport($service, $request))->collection();

        $this->assertSame('Soap (Red | 50ml)', $sheet[0][0]);
        $this->assertSame('Toner', $sheet[1][0]);
        $this->assertSame('Main: 3', $sheet[0][4]);
        $this->assertSame(2, $sheet[1][3], 'what was billed beyond stock travels as its own column');
    }
}
