<?php

namespace Tests\Feature\Concerns;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The people and the shelf the Price Sheet and Wishlist Box tests need: the
 * five roles (assignRole() looks them up by the ids App\Enums\Role fixes), a
 * user with chosen permissions, and plain products.
 */
trait MakesShopFixtures
{
    private int $fixtureSequence = 0;

    protected function makeRoles(array $permissions = []): void
    {
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function makeUser(int $role, array $permissions = [], array $more = []): User
    {
        $n    = ++$this->fixtureSequence;
        $slug = 'person' . $n;

        $user = User::create($more + [
            'name'         => 'Person ' . $n,
            'username'     => $slug,
            'email'        => $slug . '@example.test',
            'password'     => bcrypt('secret123'),
            'phone'        => '17' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        if ($permissions) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    protected function makeProduct(string $name, float $price, array $more = []): Product
    {
        $n = ++$this->fixtureSequence;

        return Product::create($more + [
            'name' => $name, 'slug' => 'product-' . $n, 'sku' => (string) (100000 + $n), 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::NO, 'show_stock_out' => Activity::DISABLE,
            'buying_price' => 1, 'selling_price' => $price, 'variation_price' => $price,
            'maximum_purchase_quantity' => 100,
        ]);
    }

    protected function makeCategory(string $name, ?ProductCategory $parent = null): ProductCategory
    {
        return ProductCategory::create([
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'status' => Status::ACTIVE,
            'parent_id' => $parent?->id,
        ]);
    }

    protected function makeBrand(string $name): ProductBrand
    {
        return ProductBrand::create([
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'status' => Status::ACTIVE,
        ]);
    }
}
