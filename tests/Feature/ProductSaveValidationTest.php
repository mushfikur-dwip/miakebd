<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\BarcodeType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\Tax;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductSaveValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryStorage;
    private array $validForm;

    protected function setUp(): void
    {
        parent::setUp();

        // ProductService stages its barcode at storage/app/public/barcode.jpg.
        // Isolate that file as well as the final media disk from real uploads.
        $this->temporaryStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-product-save-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->temporaryStorage . '/app/public');
        $this->app->useStoragePath($this->temporaryStorage);
        Storage::fake('public');
        config(['media-library.image_driver' => 'gd', 'media-library.image_optimizers' => []]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['products_create', 'products_edit'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::create([
            'name' => 'Product Manager', 'username' => 'product-manager',
            'email' => 'product-manager@example.test', 'password' => bcrypt('secret'),
            'status' => Status::ACTIVE,
        ]);
        $admin->assignRole(EnumRole::MANAGER);
        $admin->givePermissionTo(['products_create', 'products_edit']);
        Sanctum::actingAs($admin);

        $category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $unit = Unit::create(['name' => 'Piece', 'code' => 'pc', 'status' => Status::ACTIVE]);
        DB::table('barcodes')->insert([
            ['id' => BarcodeType::EAN_13, 'name' => 'EAN-13'],
            ['id' => BarcodeType::UPC_A, 'name' => 'UPC-A'],
        ]);

        $this->validForm = [
            'name' => 'New Face Wash', 'sku' => '01234567890123456789',
            'product_category_id' => $category->id, 'product_brand_id' => ProductBrand::defaultId(),
            'barcode_id' => BarcodeType::EAN_13, 'unit_id' => $unit->id,
            'buying_price' => '120.50', 'selling_price' => '180.75', 'tax_id' => [],
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES, 'pos_only' => Ask::NO,
            'show_stock_out' => Activity::ENABLE, 'refundable' => Ask::YES,
            'maximum_purchase_quantity' => '10', 'low_stock_quantity_warning' => '2',
            'weight' => '', 'warranty' => '', 'tags' => '[]',
            'description' => '<p>Gentle daily cleanser.</p>',
        ];
    }

    protected function tearDown(): void
    {
        if (isset($this->temporaryStorage)) {
            $resolved = realpath($this->temporaryStorage);
            $tempRoot = realpath(sys_get_temp_dir());
            if ($resolved !== false && $tempRoot !== false
                && dirname($resolved) === $tempRoot
                && str_starts_with(basename($resolved), 'suglow-product-save-')) {
                File::deleteDirectory($resolved);
            }
        }

        parent::tearDown();
    }

    private function save(array $changes = [])
    {
        return $this->postJson('/api/admin/product', array_replace($this->validForm, $changes));
    }

    public static function barcodeTypes(): array
    {
        return ['EAN-13' => [BarcodeType::EAN_13], 'UPC-A' => [BarcodeType::UPC_A]];
    }

    #[DataProvider('barcodeTypes')]
    public function test_a_complete_product_form_saves_with_a_barcode_and_selected_taxes(int $barcodeType): void
    {
        $tax = Tax::create(['name' => 'VAT', 'code' => 'VAT', 'tax_rate' => 5, 'status' => Status::ACTIVE]);
        $response = $this->save(['barcode_id' => $barcodeType, 'tax_id' => [$tax->id]])->assertSuccessful();
        $product = Product::findOrFail($response->json('data.id'));

        $this->assertSame($this->validForm['sku'], $product->sku);
        $this->assertSame('180.750000', $product->selling_price);
        $this->assertSame($this->validForm['description'], $product->description);
        $this->assertDatabaseHas('product_taxes', ['product_id' => $product->id, 'tax_id' => $tax->id]);
        $this->assertFileExists($product->getFirstMedia('product-barcode')->getPath());
        $this->assertSame('image/jpeg', $product->getFirstMedia('product-barcode')->mime_type);
    }

    public function test_an_existing_product_can_keep_its_own_name_and_sku_when_edited(): void
    {
        $id = $this->save()->assertSuccessful()->json('data.id');

        $this->postJson('/api/admin/product/' . $id, array_replace($this->validForm, [
            'selling_price' => '195.25', 'description' => '<p>Updated details.</p>',
        ]))->assertSuccessful()->assertJsonPath('data.id', $id);

        $this->assertSame(1, Product::count());
        $this->assertSame('195.250000', Product::findOrFail($id)->selling_price);
    }

    /**
     * The storefront sorts and filters by variation_price. An edit of the
     * price used to leave it at the old price, so "Price low to high" listed
     * a product where it stood before the edit (see VariationPriceSyncTest).
     */
    public function test_editing_the_price_moves_the_price_the_storefront_sorts_by(): void
    {
        $id = $this->save()->assertSuccessful()->json('data.id');
        $this->assertSame('180.750000', Product::findOrFail($id)->variation_price);

        $this->postJson('/api/admin/product/' . $id, array_replace($this->validForm, [
            'selling_price' => '195.25',
        ]))->assertSuccessful();

        $this->assertSame('195.250000', Product::findOrFail($id)->variation_price);
    }

    /**
     * A deleted product's barcode can be used again (owner, 2026-10-24: "product
     * with barcode was saved, then I deleted it, then can not save again").
     * The deleted row keeps existing, with its SKU moved aside.
     */
    public function test_a_deleted_products_sku_can_be_used_again(): void
    {
        $sku = $this->validForm['sku'];
        $deletedId = $this->save()->assertSuccessful()->json('data.id');
        Product::findOrFail($deletedId)->delete();

        $newId = $this->save()->assertSuccessful()->json('data.id');

        $this->assertNotSame($deletedId, $newId);
        $this->assertSame((string) $sku, (string) Product::findOrFail($newId)->sku);
        $deleted = Product::withTrashed()->findOrFail($deletedId);
        $this->assertTrue($deleted->trashed());
        $this->assertSame($sku . '-deleted-' . $deletedId, $deleted->sku);
        $this->assertSame(2, Product::withTrashed()->count());
    }

    public function test_an_edit_can_take_a_deleted_products_sku_but_never_a_live_ones(): void
    {
        $deletedId = $this->save()->assertSuccessful()->json('data.id');
        Product::findOrFail($deletedId)->delete();
        $liveId = $this->save(['name' => 'Live Face Wash', 'sku' => '90000000000000000002'])->assertSuccessful()->json('data.id');
        $otherId = $this->save(['name' => 'Other Face Wash', 'sku' => '90000000000000000003'])->assertSuccessful()->json('data.id');

        // Taking the deleted product's barcode works...
        $this->putJson('/api/admin/product/' . $otherId, array_replace($this->validForm, ['name' => 'Other Face Wash']))
            ->assertSuccessful();
        $this->assertSame((string) $this->validForm['sku'], (string) Product::findOrFail($otherId)->sku);

        // ...a live product's barcode is still refused.
        $this->putJson('/api/admin/product/' . $otherId, array_replace($this->validForm, ['name' => 'Other Face Wash', 'sku' => '90000000000000000002']))
            ->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->assertSame('90000000000000000002', (string) Product::findOrFail($liveId)->sku);
    }

    public function test_a_live_products_sku_is_still_refused(): void
    {
        $this->save()->assertSuccessful();

        $this->save(['name' => 'Different Face Wash'])
            ->assertUnprocessable()->assertJsonValidationErrors('sku');

        $this->assertSame(1, Product::withTrashed()->count());
    }

    public function test_an_edit_cannot_take_another_products_name_or_sku_using_a_body_id(): void
    {
        $firstId = $this->save()->assertSuccessful()->json('data.id');
        $otherForm = array_replace($this->validForm, ['name' => 'Other Face Wash', 'sku' => '90000000000000000001']);
        $otherId = $this->postJson('/api/admin/product', $otherForm)->assertSuccessful()->json('data.id');

        $this->postJson('/api/admin/product/' . $firstId, $otherForm + ['id' => $otherId, 'product.id' => $otherId])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'sku']);

        $this->assertSame($this->validForm['sku'], Product::findOrFail($firstId)->sku);
    }

    public function test_invalid_tax_selection_on_edit_keeps_the_existing_product_and_tax(): void
    {
        $tax = Tax::create(['name' => 'VAT', 'code' => 'VAT', 'tax_rate' => 5, 'status' => Status::ACTIVE]);
        $id = $this->save(['tax_id' => [$tax->id]])->assertSuccessful()->json('data.id');

        $this->postJson('/api/admin/product/' . $id, array_replace($this->validForm, [
            'selling_price' => '999.00', 'tax_id' => [999999],
        ]))->assertUnprocessable()->assertJsonValidationErrors('tax_id.0');

        $this->assertSame('180.750000', Product::findOrFail($id)->selling_price);
        $this->assertDatabaseHas('product_taxes', ['product_id' => $id, 'tax_id' => $tax->id]);
        $this->assertDatabaseCount('product_taxes', 1);
    }

    public static function invalidSelections(): array
    {
        return [
            'missing category' => ['product_category_id', 999999, 'product_category_id'],
            'missing barcode' => ['barcode_id', 999999, 'barcode_id'],
            'missing unit' => ['unit_id', 999999, 'unit_id'],
            'missing brand' => ['product_brand_id', 999999, 'product_brand_id'],
            'tax is a scalar' => ['tax_id', '1', 'tax_id'],
            'tax is missing' => ['tax_id', [999999], 'tax_id.0'],
            'tax is not an id' => ['tax_id', ['invalid'], 'tax_id.0'],
        ];
    }

    #[DataProvider('invalidSelections')]
    public function test_invalid_selections_return_field_errors_without_creating_a_product(string $field, mixed $value, string $error): void
    {
        $this->save([$field => $value])->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertSame(0, Product::count());
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('product_taxes', 0);
    }

    public function test_required_fields_and_price_validation_are_preserved(): void
    {
        $this->save([
            'product_brand_id' => null, 'maximum_purchase_quantity' => '',
            'low_stock_quantity_warning' => '', 'buying_price' => '0',
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'product_brand_id', 'maximum_purchase_quantity', 'low_stock_quantity_warning', 'buying_price',
        ]);

        $this->assertDatabaseCount('products', 0);
    }
}
