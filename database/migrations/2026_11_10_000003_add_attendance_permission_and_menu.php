<?php

use App\Enums\MenuType;
use App\Enums\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The data patch that brings Attendance to an install that already exists: the
 * `attendance` permission, a grant for every role but Customer, and the
 * sidebar row directly below Employees.
 *
 * The permission goes to every role because the screen shows only names and
 * today's state, and it has to open under whatever account the shop computer
 * happens to be signed in with - a cashier's included. The owner can untick it
 * per role afterwards. Everything that changes a record is behind the
 * attendance PIN, not behind this permission.
 *
 * Mirrored in PermissionTableSeeder, RolePermissionTableSeeder and
 * MenuTableSeeder, so a fresh install matches a migrated one.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Data patch for existing installs only. On a fresh database the
        // seeders own permissions/menus, and inserting here first collides on
        // permissions.name - which is what breaks `migrate:fresh --seed`.
        if (DB::table('permissions')->count() === 0) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', 'attendance')->value('id');

        if (!$permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'title'      => 'Attendance',
                'name'       => 'attendance',
                'guard_name' => 'sanctum',
                'url'        => 'attendance',
                'parent'     => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (DB::table('roles')->pluck('id') as $roleId) {
            if ((int) $roleId === Role::CUSTOMER) {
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

        // The deploy clears caches before it migrates, so without this the
        // cached permission list would not know the row above for a day.
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        // The column is `parent` and it holds the parent menu's id. No
        // Employees row means an unseeded database - nothing to anchor under.
        $parent = DB::table('menus')->where('url', 'employees')->value('parent');

        if ($parent && !DB::table('menus')->where('url', 'attendance')->exists()) {
            // Priority 100 is what every seeded row carries, and the sidebar
            // sorts a section's children by priority then id - so the newest
            // row with that priority lands directly below Employees.
            DB::table('menus')->insert([
                'name'       => 'Attendance',
                'language'   => 'attendance',
                'url'        => 'attendance',
                'icon'       => 'lab lab-line-calendar',
                'parent'     => $parent,
                'type'       => MenuType::BACKEND,
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menus')->where('url', 'attendance')->delete();

        $permissionId = DB::table('permissions')->where('name', 'attendance')->value('id');

        if ($permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
