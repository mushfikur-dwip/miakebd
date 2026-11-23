<?php

namespace Database\Seeders;

use App\Enums\Role as EnumRole;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;


class RolePermissionTableSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $adminRole = Role::find(EnumRole::ADMIN);
        $adminRole?->givePermissionTo(Permission::all());

        $branchManager = Role::find(3);
        if ($branchManager) {
            $branchManagerPermissions = [
                ['name' => 'dashboard'],
                ['name' => 'pos'],
                ['name' => 'pos-orders'],
                ['name' => 'online-orders'],
                ['name' => 'push-notifications'],
                ['name' => 'push-notifications_create'],
                ['name' => 'push-notifications_edit'],
                ['name' => 'push-notifications_delete'],
                ['name' => 'push-notifications_show'],
                ['name' => 'subscribers'],
                ['name' => 'customers'],
                ['name' => 'customers_create'],
                ['name' => 'customers_edit'],
                ['name' => 'customers_delete'],
                ['name' => 'customers_show'],
                // Same staff who work Customer Follow-up (holds `customers`)
                // also work the Incomplete Orders worklist - see
                // 2026_11_23_100002_add_incomplete_orders_permission_and_menu.php.
                ['name' => 'incomplete-orders'],
                ['name' => 'employees'],
                ['name' => 'employees_create'],
                ['name' => 'employees_edit'],
                ['name' => 'employees_delete'],
                ['name' => 'employees_show'],
                ['name' => 'attendance'],
                ['name' => 'wishlist-box'],
                ['name' => 'transactions'],
                ['name' => 'sales-report'],
                ['name' => 'store-sales-report'],
                ['name' => 'cash-calculation'],
                ['name' => 'cash-calculation_balance']
            ];
            $branchManagerPermissions = Permission::whereIn('name', $branchManagerPermissions)->get();
            $branchManager->givePermissionTo($branchManagerPermissions);
        }

        $posOperatorManager = Role::find(4);
        if ($posOperatorManager) {
            $posOperatorManagerPermissions = [
                ['name' => 'dashboard'],
                ['name' => 'pos'],
                ['name' => 'pos-orders'],
                ['name' => 'attendance'],
                ['name' => 'wishlist-box']
            ];
            $posOperatorManagerPermissions = Permission::whereIn('name', $posOperatorManagerPermissions)->get();
            $posOperatorManager->givePermissionTo($posOperatorManagerPermissions);
        }

        // The Stuff role had no permission at all, so staff signed in with it
        // could open nothing. The attendance data patch grants `attendance` to
        // every role but Customer, and the Wishlist Box patch does the same
        // (2026_11_16_000004); this keeps a fresh install the same. The Price
        // Sheet is deliberately in none of these lists: Admin only.
        $stuff = Role::find(EnumRole::STUFF);
        if ($stuff) {
            $stuff->givePermissionTo(Permission::whereIn('name', ['attendance', 'wishlist-box'])->get());
        }
    }
}
