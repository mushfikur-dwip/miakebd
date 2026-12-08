<?php

namespace Tests\Feature;

use App\Enums\MenuType;
use App\Models\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Pins the migration that adds the Customer Searches sidebar entry: it
 * must land once, beside Products in the Product & Stock section, and stay
 * a no-op on a database that has never run the real seeder - the same
 * guard 2026_10_24_000003_add_customer_follow_up_menu.php uses for
 * Customer Follow-up, so an empty `menus` table (no 'products' row to
 * anchor on) must not insert anything.
 */
class CustomerSearchesMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * A small menus table with explicit ids - see
     * CustomerFollowUpMenuTest::seedMenus for why the real seeder cannot be
     * used here (it relies on auto-increment ids matching array position,
     * which a migration writing to the table first breaks).
     */
    private function seedMenus(): void
    {
        Menu::query()->delete();

        $rows = [
            ['id' => 1, 'name' => 'Product & Stock', 'language' => 'product_and_stock', 'url' => '#', 'parent' => 0, 'priority' => 100],
            ['id' => 2, 'name' => 'Products', 'language' => 'products', 'url' => 'products', 'parent' => 1, 'priority' => 100],
        ];

        foreach ($rows as $row) {
            DB::table('menus')->insert($row + [
                'icon' => 'lab lab-line-mail', 'type' => MenuType::BACKEND, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_10_29_000003_add_customer_searches_menu.php'))->up();
    }

    public function test_the_menu_entry_sits_beside_products(): void
    {
        $this->seedMenus();

        $this->runMigration();

        $rows = DB::table('menus')->where('url', 'customer-searches')->get();
        $this->assertCount(1, $rows);

        $row            = $rows->first();
        $productsParent = DB::table('menus')->where('url', 'products')->value('parent');

        $this->assertSame((int) $productsParent, (int) $row->parent);
        $this->assertSame(99, (int) $row->priority);
        $this->assertSame('customer_searches', $row->language);
    }

    public function test_running_the_migration_twice_adds_one_row(): void
    {
        $this->seedMenus();

        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, DB::table('menus')->where('url', 'customer-searches')->count());
    }

    public function test_the_migration_does_nothing_on_an_unseeded_database(): void
    {
        // Simulates a fresh install before MenuTableSeeder has ever run: the
        // menus table exists but is empty. No 'products' row means no
        // parent to anchor on.
        Menu::query()->delete();

        $this->runMigration();

        $this->assertSame(0, DB::table('menus')->count());
    }
}
