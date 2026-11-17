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
 * The data patch that brings the Price Sheet and the Wishlist Box to an
 * install that already exists: their permissions, who gets them, and their
 * sidebar rows.
 *
 * The Price Sheet can change what every customer pays, so only the Admin role
 * is given it; the owner shares it from Role & Permissions. The Wishlist Box
 * is for the counter, so every staff role gets it, as Attendance does.
 */
class PriceSheetWishlistMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() and the grants look roles up by id (App\Enums\Role).
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** A seeded install in miniature: two sections, each with the row the new ones sit beside. */
    private function seedInstall(): void
    {
        Permission::findOrCreate('dashboard', 'sanctum');
        Menu::query()->delete();

        $rows = [
            ['id' => 1, 'name' => 'Product & Stock', 'language' => 'product_and_stock', 'url' => '#', 'parent' => 0],
            ['id' => 2, 'name' => 'Products', 'language' => 'products', 'url' => 'products', 'parent' => 1],
            ['id' => 3, 'name' => 'Users', 'language' => 'users', 'url' => '#', 'parent' => 0],
            ['id' => 4, 'name' => 'Customers', 'language' => 'customers', 'url' => 'customers', 'parent' => 3],
        ];

        foreach ($rows as $row) {
            DB::table('menus')->insert($row + [
                'icon' => 'lab lab-line-items', 'type' => MenuType::BACKEND, 'priority' => 100, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_11_16_000004_add_price_sheet_and_wishlist_box_menus.php'))->up();
    }

    private function rolesHolding(string $permission): array
    {
        $id = DB::table('permissions')->where('name', $permission)->value('id');

        return DB::table('role_has_permissions')->where('permission_id', $id)->orderBy('role_id')
            ->pluck('role_id')->map(fn ($role) => (int) $role)->all();
    }

    public function test_both_pages_get_a_permission_and_a_sidebar_row(): void
    {
        $this->seedInstall();

        $this->runMigration();

        $price = DB::table('permissions')->where('name', 'price-sheet')->first();
        $this->assertSame(['Price Sheet', 'price-sheet', 'sanctum', 0], [$price->title, $price->url, $price->guard_name, (int) $price->parent]);

        $wish = DB::table('permissions')->where('name', 'wishlist-box')->first();
        $this->assertSame(['Wishlist Box', 'wishlist-box', 'sanctum', 0], [$wish->title, $wish->url, $wish->guard_name, (int) $wish->parent]);

        $priceMenu = DB::table('menus')->where('url', 'price-sheet')->first();
        $this->assertSame(1, (int) $priceMenu->parent, 'beside Products');
        $this->assertSame(['price_sheet', 'lab lab-fill-offers', 100], [$priceMenu->language, $priceMenu->icon, (int) $priceMenu->priority]);
        $this->assertSame(MenuType::BACKEND, (int) $priceMenu->type);

        $wishMenu = DB::table('menus')->where('url', 'wishlist-box')->first();
        $this->assertSame(3, (int) $wishMenu->parent, 'beside Customers');
        $this->assertSame(['wishlist_box', 'lab lab-line-heart', 101], [$wishMenu->language, $wishMenu->icon, (int) $wishMenu->priority]);
    }

    public function test_the_price_sheet_is_for_the_admin_role_only(): void
    {
        $this->seedInstall();

        $this->runMigration();

        $this->assertSame([EnumRole::ADMIN], $this->rolesHolding('price-sheet'));
    }

    public function test_the_wishlist_box_opens_for_every_staff_role_and_never_for_customers(): void
    {
        $this->seedInstall();

        $this->runMigration();

        $this->assertSame(
            [EnumRole::ADMIN, EnumRole::MANAGER, EnumRole::POS_OPERATOR, EnumRole::STUFF],
            $this->rolesHolding('wishlist-box')
        );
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

    public function test_a_fresh_install_is_seeded_with_the_same_rows(): void
    {
        $permissions = file_get_contents(database_path('seeders/PermissionTableSeeder.php'));
        $menus       = file_get_contents(database_path('seeders/MenuTableSeeder.php'));
        $grants      = file_get_contents(database_path('seeders/RolePermissionTableSeeder.php'));

        foreach (['price-sheet', 'wishlist-box'] as $name) {
            $this->assertStringContainsString("'name'       => '" . $name . "'", $permissions, $name . ' permission');
            $this->assertStringContainsString("'url'        => '" . $name . "'", $menus, $name . ' menu row');
        }

        // Admin is given every permission; the other staff roles are listed.
        $this->assertSame(3, substr_count($grants, "'wishlist-box'"), 'manager, POS operator and stuff');
        $this->assertStringNotContainsString("'price-sheet'", $grants);
    }
}
