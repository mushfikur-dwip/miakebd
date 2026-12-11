<?php

namespace Tests\Feature;

use App\Enums\MenuType;
use App\Enums\Role as EnumRole;
use App\Models\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The data patch that brings the Incomplete Orders admin page to an install
 * that already exists: its permission, who gets it, and its sidebar row.
 *
 * Whoever already works Customer Follow-up (holds `customers`) also works
 * this worklist - except the Customer role, which must never see it.
 */
class IncompleteOrdersMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole()/givePermissionTo() look roles up by id (App\Enums\Role).
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** A seeded install in miniature: the Online Orders row, and `customers` held by Admin + Manager. */
    private function seedInstall(): void
    {
        Permission::findOrCreate('dashboard', 'sanctum');
        $customers = Permission::findOrCreate('customers', 'sanctum');
        Menu::query()->delete();

        $rows = [
            ['id' => 1, 'name' => 'POS', 'language' => 'pos_section', 'url' => '#', 'parent' => 0],
            ['id' => 2, 'name' => 'Online Orders', 'language' => 'online_orders', 'url' => 'online-orders', 'parent' => 1],
        ];

        foreach ($rows as $row) {
            DB::table('menus')->insert($row + [
                'icon' => 'lab lab-line-online-orders', 'type' => MenuType::BACKEND, 'priority' => 100, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo($customers);
        Role::findById(EnumRole::MANAGER, 'sanctum')->givePermissionTo($customers);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_11_23_100002_add_incomplete_orders_permission_and_menu.php'))->up();
    }

    private function rolesHolding(string $permission): array
    {
        $id = DB::table('permissions')->where('name', $permission)->value('id');

        return DB::table('role_has_permissions')->where('permission_id', $id)->orderBy('role_id')
            ->pluck('role_id')->map(fn ($role) => (int) $role)->all();
    }

    public function test_the_page_gets_a_permission_and_a_sidebar_row(): void
    {
        $this->seedInstall();

        $this->runMigration();

        $permission = DB::table('permissions')->where('name', 'incomplete-orders')->first();
        $this->assertSame(['Incomplete Orders', 'incomplete-orders', 'sanctum', 0], [
            $permission->title, $permission->url, $permission->guard_name, (int) $permission->parent,
        ]);

        $menu = DB::table('menus')->where('url', 'incomplete-orders')->first();
        // "Beside" Online Orders: same section (parent), not nested under it.
        $this->assertSame(1, (int) $menu->parent, 'beside Online Orders');
        $this->assertSame(['incomplete_orders', 'lab lab-line-online-orders', 100], [
            $menu->language, $menu->icon, (int) $menu->priority,
        ]);
        $this->assertSame(MenuType::BACKEND, (int) $menu->type);
    }

    public function test_every_role_holding_customers_gets_it_and_customer_never_does(): void
    {
        $this->seedInstall();

        $this->runMigration();

        $this->assertSame([EnumRole::ADMIN, EnumRole::MANAGER], $this->rolesHolding('incomplete-orders'));
    }

    public function test_a_role_given_customers_after_the_fact_is_not_retroactively_granted(): void
    {
        // The migration reads role_has_permissions once, at run time - it is
        // not a standing rule, so a role given `customers` later needs its
        // own follow-up patch.
        $this->seedInstall();
        Role::findById(EnumRole::POS_OPERATOR, 'sanctum')->givePermissionTo('dashboard');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->runMigration();

        $this->assertSame([EnumRole::ADMIN, EnumRole::MANAGER], $this->rolesHolding('incomplete-orders'));
    }

    public function test_running_the_migration_twice_adds_nothing(): void
    {
        $this->seedInstall();

        $this->runMigration();
        $counts = [DB::table('permissions')->count(), DB::table('role_has_permissions')->count(), DB::table('menus')->count()];
        $this->runMigration();

        $this->assertSame($counts, [DB::table('permissions')->count(), DB::table('role_has_permissions')->count(), DB::table('menus')->count()]);
    }

    public function test_nothing_is_added_to_an_unseeded_database(): void
    {
        // A fresh install: the seeders own permissions and menus, and a row
        // inserted here first would collide with theirs.
        Menu::query()->delete();

        $this->runMigration();

        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('menus')->count());
    }

    public function test_a_fresh_install_is_seeded_with_the_same_permission_and_menu_row(): void
    {
        $permissions = file_get_contents(database_path('seeders/PermissionTableSeeder.php'));
        $menus       = file_get_contents(database_path('seeders/MenuTableSeeder.php'));
        $grants      = file_get_contents(database_path('seeders/RolePermissionTableSeeder.php'));

        $this->assertStringContainsString("'name'       => 'incomplete-orders'", $permissions);
        $this->assertStringContainsString("'url'        => 'incomplete-orders'", $menus);
        $this->assertStringContainsString("'language'   => 'incomplete_orders'", $menus);
        $this->assertStringContainsString("'name' => 'incomplete-orders'", $grants);
    }
}
