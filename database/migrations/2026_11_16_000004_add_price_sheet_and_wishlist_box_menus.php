<?php

use App\Enums\MenuType;
use App\Enums\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The data patch that brings the Price Sheet and the Wishlist Box to an
 * install that already exists: a permission for each, who gets it, and the
 * two sidebar rows.
 *
 * `price-sheet` goes to the Admin role alone. Whoever opens that page can
 * change what every customer pays in one click, so it is the owner's until
 * the owner ticks it for another role under Role & Permissions.
 *
 * `wishlist-box` goes to every role but Customer, as Attendance does: noting
 * down what a customer at the counter asks for is the cashier's job, and the
 * page shows nothing the till's own customer list does not.
 *
 * Mirrored in PermissionTableSeeder, RolePermissionTableSeeder and
 * MenuTableSeeder, so a fresh install matches a migrated one.
 */
return new class extends Migration
{
    private const PAGES = [
        [
            'title'    => 'Price Sheet',
            'name'     => 'price-sheet',
            'language' => 'price_sheet',
            'icon'     => 'lab lab-fill-offers',
            // In the section that holds Products, after its other rows.
            'beside'   => 'products',
            'priority' => 100,
            'everyone' => false,
        ],
        [
            'title'    => 'Wishlist Box',
            'name'     => 'wishlist-box',
            'language' => 'wishlist_box',
            'icon'     => 'lab lab-line-heart',
            // In the section that holds Customers, up with Customer Follow-up
            // (102) and Customer Message (101), the other customer tools.
            'beside'   => 'customers',
            'priority' => 101,
            'everyone' => true,
        ],
    ];

    public function up(): void
    {
        // Data patch for existing installs only. On a fresh database the
        // seeders own permissions and menus, and inserting here first
        // collides on permissions.name - which breaks `migrate:fresh --seed`.
        if (DB::table('permissions')->count() === 0) {
            return;
        }

        foreach (self::PAGES as $page) {
            $permissionId = DB::table('permissions')->where('name', $page['name'])->value('id');

            if (!$permissionId) {
                $permissionId = DB::table('permissions')->insertGetId([
                    'title'      => $page['title'],
                    'name'       => $page['name'],
                    'guard_name' => 'sanctum',
                    'url'        => $page['name'],
                    'parent'     => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach (DB::table('roles')->pluck('id') as $roleId) {
                $roleId = (int) $roleId;

                if ($roleId === Role::CUSTOMER || (!$page['everyone'] && $roleId !== Role::ADMIN)) {
                    continue;
                }

                $granted = DB::table('role_has_permissions')
                    ->where('permission_id', $permissionId)
                    ->where('role_id', $roleId)
                    ->exists();

                if (!$granted) {
                    DB::table('role_has_permissions')->insert([
                        'permission_id' => $permissionId,
                        'role_id'       => $roleId,
                    ]);
                }
            }

            // The column is `parent` and it holds the parent menu's id. No
            // row to sit beside means an unseeded menu - nothing to anchor on.
            $parent = DB::table('menus')->where('url', $page['beside'])->value('parent');

            if ($parent && !DB::table('menus')->where('url', $page['name'])->exists()) {
                DB::table('menus')->insert([
                    'name'       => $page['title'],
                    'language'   => $page['language'],
                    'url'        => $page['name'],
                    'icon'       => $page['icon'],
                    'parent'     => $parent,
                    'type'       => MenuType::BACKEND,
                    'priority'   => $page['priority'],
                    'status'     => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // The deploy clears caches before it migrates, so without this the
        // cached permission list would not know the two rows above for a day.
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (self::PAGES as $page) {
            DB::table('menus')->where('url', $page['name'])->delete();

            $permissionId = DB::table('permissions')->where('name', $page['name'])->value('id');

            if ($permissionId) {
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }
    }
};
