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
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductSearchTermsTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryStorage;
    private array $validForm;

    protected function setUp(): void
    {
        parent::setUp();

        // ProductService stages its barcode at storage/app/public/barcode.jpg.
        // Isolate that file as well as the final media disk from real uploads.
        $this->temporaryStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-product-search-terms-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->temporaryStorage . '/app/public');
        $this->app->useStoragePath($this->temporaryStorage);
        Storage::fake('public');
        config(['media-library.image_driver' => 'gd', 'media-library.image_optimizers' => []]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        // products_show (the show endpoint) and products (the index/list
        // endpoint accepts any of products|pos|promotions|product-sections)
        // are needed on top of ProductSaveValidationTest's own two, because
        // this test also reads the product back through show and the list.
        foreach (['products_create', 'products_edit', 'products_show', 'products'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::create([
            'name' => 'Product Manager', 'username' => 'product-manager',
            'email' => 'product-manager@example.test', 'password' => bcrypt('secret'),
            'status' => Status::ACTIVE,
        ]);
        $admin->assignRole(EnumRole::MANAGER);
        $admin->givePermissionTo(['products_create', 'products_edit', 'products_show', 'products']);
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
                && str_starts_with(basename($resolved), 'suglow-product-search-terms-')) {
                File::deleteDirectory($resolved);
            }
        }

        parent::tearDown();
    }

    public function test_search_words_save_and_come_back_in_the_admin_resource(): void
    {
        $id = $this->postJson('/api/admin/product', array_replace($this->validForm, ['name' => 'Nivea Soft Cream 100ml', 'search_terms' => 'নিভিয়া সফট, nibhiya krim']))
            ->assertSuccessful()->json('data.id');

        $this->assertSame('নিভিয়া সফট, nibhiya krim', Product::find($id)->search_terms);
        $this->assertSame('নিভিয়া সফট, nibhiya krim', $this->getJson('/api/admin/product/show/' . $id)->assertOk()->json('data.search_terms'));
        $this->assertSame('নিভিয়া সফট, nibhiya krim', $this->getJson('/api/admin/product?paginate=1&per_page=10')->assertOk()->json('data.0.search_terms'), 'the list row the edit form fills from');
    }

    public function test_search_words_are_limited_to_a_thousand_characters(): void
    {
        $this->postJson('/api/admin/product', array_replace($this->validForm, ['search_terms' => str_repeat('x', 1001)]))
            ->assertStatus(422)->assertJsonValidationErrors('search_terms');
    }

    public function test_a_product_saved_through_the_admin_api_is_found_at_once_by_its_search_words(): void
    {
        $this->postJson('/api/frontend/product/category-wise-products', ['name' => 'nivia soft', 'paginate' => 1, 'per_page' => 30])->assertOk()->assertJsonCount(0, 'data.products');

        $this->postJson('/api/admin/product', array_replace($this->validForm, ['name' => 'Enchanteur Perfumed Body Lotion 250ml', 'search_terms' => 'নিভিয়া সফট']))->assertSuccessful();

        // Neither "nivia" nor "soft" appears anywhere in the product's own name, so this match can only come from the transliterated Search words.
        $this->assertSame(['Enchanteur Perfumed Body Lotion 250ml'], array_column(
            $this->postJson('/api/frontend/product/category-wise-products', ['name' => 'nivia soft', 'paginate' => 1, 'per_page' => 30])->assertOk()->json('data.products'), 'name'
        ));
    }
}
