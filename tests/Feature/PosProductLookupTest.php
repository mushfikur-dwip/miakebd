<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The till opens one product at a time through admin/product/pos-product/{id}
 * (a barcode scan, or a tap on a tile). The service behind it serves ACTIVE
 * rows only, so a product the office has switched off resolves to null and the
 * resource used to read a property on null: a 500 at the till instead of a
 * message. These pin the 404 and that a live product still answers.
 */
class PosProductLookupTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, string $status = Status::ACTIVE): Product
    {
        return Product::create([
            'name'            => $name,
            'slug'            => Str::slug($name) . '-' . ++$this->sequence,
            'sku'             => 'SKU' . $this->sequence,
            'status'          => $status,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
    }

    private function outlet(): Outlet
    {
        return Outlet::create([
            'name'     => 'Main',
            'email'    => 'main' . ++$this->sequence . '@example.test',
            'phone'    => '01700000000',
            'city'     => 'Dhaka',
            'state'    => 'Dhaka',
            'zip_code' => '1212',
            'address'  => 'Main, Dhaka',
            'status'   => Status::ACTIVE,
        ]);
    }

    private function cashier(): User
    {
        $user = User::create([
            'name'     => 'Cashier',
            'username' => 'cashier' . ++$this->sequence,
            'email'    => 'cashier' . $this->sequence . '@example.test',
            'password' => bcrypt('secret'),
            'status'   => Status::ACTIVE,
        ]);

        Permission::findOrCreate('pos', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->givePermissionTo('pos');

        return $user;
    }

    public function test_a_disabled_product_scanned_at_the_till_is_a_not_found(): void
    {
        $product = $this->product('Retired Soap', Status::INACTIVE);

        Sanctum::actingAs($this->cashier());

        $this->getJson('/api/admin/product/pos-product/' . $product->id)->assertNotFound();
    }

    public function test_a_live_product_still_opens_at_the_till(): void
    {
        $outlet  = $this->outlet();
        $product = $this->product('Rose Soap');

        Stock::create([
            'product_id' => $product->id,
            'outlet_id'  => $outlet->id,
            'model_type' => Product::class,
            'model_id'   => $product->id,
            'item_type'  => Product::class,
            'item_id'    => $product->id,
            'quantity'   => 5,
            'status'     => Status::ACTIVE,
        ]);

        Sanctum::actingAs($this->cashier());

        $this->getJson('/api/admin/product/pos-product/' . $product->id . '?outlet_id=' . $outlet->id)
            ->assertOk()
            ->assertJsonPath('data.name', 'Rose Soap');
    }
}
