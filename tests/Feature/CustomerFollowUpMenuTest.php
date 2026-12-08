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
 * Pins the migration that adds the Customer Follow-up sidebar entry: it
 * must land once, in the Customers section, and stay a no-op on a database
 * that has never run the real seeder - the same guard
 * 2026_09_17_000004_create_sms_campaigns_table.php uses for Customer
 * Message, so an empty `menus` table (no 'customers' row to anchor on)
 * must not insert anything.
 */
class CustomerFollowUpMenuTest extends TestCase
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
     * SmsCampaignTest::seedMenus for why the real seeder cannot be used
     * here (it relies on auto-increment ids matching array position, which
     * a migration writing to the table first breaks).
     */
    private function seedMenus(): void
    {
        Menu::query()->delete();

        $rows = [
            ['id' => 1, 'name' => 'Users', 'language' => 'users', 'url' => '#', 'parent' => 0, 'priority' => 100],
            ['id' => 2, 'name' => 'Administrators', 'language' => 'administrators', 'url' => 'administrators', 'parent' => 1, 'priority' => 100],
            ['id' => 3, 'name' => 'Customers', 'language' => 'customers', 'url' => 'customers', 'parent' => 1, 'priority' => 100],
            ['id' => 4, 'name' => 'Employees', 'language' => 'employees', 'url' => 'employees', 'parent' => 1, 'priority' => 100],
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
        (require database_path('migrations/2026_10_24_000003_add_customer_follow_up_menu.php'))->up();
    }

    public function test_the_menu_entry_sits_in_the_customers_section(): void
    {
        $this->seedMenus();

        $this->runMigration();

        $rows = DB::table('menus')->where('url', 'customer-follow-up')->get();
        $this->assertCount(1, $rows);

        $row             = $rows->first();
        $customersParent = DB::table('menus')->where('url', 'customers')->value('parent');

        $this->assertSame((int) $customersParent, (int) $row->parent);
        $this->assertSame(102, (int) $row->priority);
        $this->assertSame('customer_follow_up', $row->language);
    }

    public function test_running_the_migration_twice_adds_one_row(): void
    {
        $this->seedMenus();

        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, DB::table('menus')->where('url', 'customer-follow-up')->count());
    }

    public function test_the_migration_does_nothing_on_an_unseeded_database(): void
    {
        // Simulates a fresh install before MenuTableSeeder has ever run: the
        // menus table exists but is empty. (RefreshDatabase's own migration
        // pass leaves an unrelated 'mobile-section' row behind - see
        // 2026_01_15_005855_add_mobile_section_to_menus_table.php, which
        // inserts unconditionally - so this clears the table explicitly
        // rather than trusting that baseline.) No 'customers' row means no
        // parent to anchor on.
        Menu::query()->delete();

        $this->runMigration();

        $this->assertSame(0, DB::table('menus')->count());
    }
}
