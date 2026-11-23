<?php

use App\Enums\MenuType;
use App\Enums\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The data patch that brings the Incomplete Orders admin page to an install
 * that already exists: a permission for it, who gets it, and the sidebar
 * row. Mirrored in PermissionTableSeeder, RolePermissionTableSeeder and
 * MenuTableSeeder so a fresh install matches a migrated one.
 *
 * `incomplete-orders` goes to every role that currently holds `customers`
 * (the Customer Follow-up roles) - whoever already works a lapsed customer
 * also works an abandoned checkout - except the Customer role itself, which
 * must never see this page no matter what it is granted elsewhere.
 */
return new class extends Migration
{
    private const PERMISSION = 'incomplete-orders';
    private const TITLE      = 'Incomplete Orders';
    private const LANGUAGE   = 'incomplete_orders';
    private const ICON       = 'lab lab-line-online-orders';
    // In the section that holds Online Orders, after its other rows.
    private const BESIDE     = 'online-orders';
    private const PRIORITY   = 100;

    public function up(): void
    {
        // Data patch for existing installs only. On a fresh database the
        // seeders own permissions and menus, and inserting here first
        // collides on permissions.name - which breaks `migrate:fresh --seed`.
        if (DB::table('permissions')->count() === 0) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');

        if (!$permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'title'      => self::TITLE,
                'name'       => self::PERMISSION,
                'guard_name' => 'sanctum',
                'url'        => self::PERMISSION,
                'parent'     => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($this->rolesHoldingCustomers() as $roleId) {
            if ($roleId === Role::CUSTOMER) {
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

        // The column is `parent` and it holds the parent menu's id. No row to
        // sit beside means an unseeded menu - nothing to anchor on.
        $parent = DB::table('menus')->where('url', self::BESIDE)->value('parent');

        if ($parent && !DB::table('menus')->where('url', self::PERMISSION)->exists()) {
            DB::table('menus')->insert([
                'name'       => self::TITLE,
                'language'   => self::LANGUAGE,
                'url'        => self::PERMISSION,
                'icon'       => self::ICON,
                'parent'     => $parent,
                'type'       => MenuType::BACKEND,
                'priority'   => self::PRIORITY,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The deploy clears caches before it migrates, so without this the
        // cached permission list would not know the new row above for a day.
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('menus')->where('url', self::PERMISSION)->delete();

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');

        if ($permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }

    /** Every role id currently holding `customers`, dynamic so a future change there is picked up here too. */
    private function rolesHoldingCustomers(): array
    {
        $customersId = DB::table('permissions')->where('name', 'customers')->value('id');

        if (!$customersId) {
            return [];
        }

        return DB::table('role_has_permissions')
            ->where('permission_id', $customersId)
            ->pluck('role_id')
            ->map(fn ($roleId) => (int) $roleId)
            ->all();
    }
};
