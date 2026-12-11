<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\BarcodeType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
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

/**
 * Variants chosen on the Add Product form (owner, 2026-12-11: "product ar
 * varient ami add product page theke add korte parbo ... only size ... size
 * and color ... alada varient a alada price").
 *
 * Before this a variant could only be added after the product was saved, on
 * its Variations tab, one combination per pop-up. The form now sends every
 * chosen combination with the product, and the server writes the same rows
 * the pop-up writes - the till, the website and the stock pages read those.
 */
class ProductVariantsOnCreateTest extends TestCase
{
    use RefreshDatabase;

    private string $temporaryStorage;
    private array $validForm;
    private ProductAttribute $size;
    private ProductAttribute $colour;
    /** Option name => id, for both types. */
    private array $option = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The barcode pictures are staged at storage/app/public/barcode.jpg:
        // keep that file and the media disk away from real uploads.
        $this->temporaryStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-product-variants-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->temporaryStorage . '/app/public');
        $this->app->useStoragePath($this->temporaryStorage);
        Storage::fake('public');
        config(['media-library.image_driver' => 'gd', 'media-library.image_optimizers' => []]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['products', 'products_create', 'products_edit', 'settings'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($this->staff('product-manager', ['products', 'products_create', 'products_edit']));

        $category = ProductCategory::create(['name' => 'Fashion', 'slug' => 'fashion', 'status' => Status::ACTIVE]);
        $unit     = Unit::create(['name' => 'Piece', 'code' => 'pc', 'status' => Status::ACTIVE]);
        DB::table('barcodes')->insert([
            ['id' => BarcodeType::EAN_13, 'name' => 'EAN-13'],
            ['id' => BarcodeType::UPC_A, 'name' => 'UPC-A'],
        ]);

        // Size is the older type (lower id): it is the first choice a shopper
        // makes, exactly as the Variations pop-up has always ordered them.
        $this->size   = ProductAttribute::create(['name' => 'Size']);
        $this->colour = ProductAttribute::create(['name' => 'Color']);
        foreach (['S', 'M', 'L'] as $name) {
            $this->option[$name] = ProductAttributeOption::create(['product_attribute_id' => $this->size->id, 'name' => $name])->id;
        }
        foreach (['Red', 'Blue'] as $name) {
            $this->option[$name] = ProductAttributeOption::create(['product_attribute_id' => $this->colour->id, 'name' => $name])->id;
        }

        $this->validForm = [
            'name' => 'Cotton Panjabi', 'sku' => '01234567890123456789',
            'product_category_id' => $category->id, 'product_brand_id' => ProductBrand::defaultId(),
            'barcode_id' => BarcodeType::EAN_13, 'unit_id' => $unit->id,
            'buying_price' => '300', 'selling_price' => '500', 'tax_id' => [],
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES, 'pos_only' => Ask::NO,
            'show_stock_out' => Activity::ENABLE, 'refundable' => Ask::YES,
            'maximum_purchase_quantity' => '10', 'low_stock_quantity_warning' => '2',
            'weight' => '', 'warranty' => '', 'tags' => '[]', 'description' => '',
        ];
    }

    protected function tearDown(): void
    {
        if (isset($this->temporaryStorage)) {
            $resolved = realpath($this->temporaryStorage);
            $tempRoot = realpath(sys_get_temp_dir());
            if ($resolved !== false && $tempRoot !== false
                && dirname($resolved) === $tempRoot
                && str_starts_with(basename($resolved), 'suglow-product-variants-')) {
                File::deleteDirectory($resolved);
            }
        }

        parent::tearDown();
    }

    private function staff(string $username, array $permissions): User
    {
        $user = User::create([
            'name' => $username, 'username' => $username, 'email' => $username . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::MANAGER);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** A row as the form sends it: option names here, ids on the wire. */
    private function row(array $names, $price = '500', $sku = ''): array
    {
        return [
            'options' => array_map(fn ($name) => $this->option[$name] ?? 999999, $names),
            'price'   => $price,
            'sku'     => $sku,
        ];
    }

    private function save(array $rows, array $changes = [])
    {
        return $this->postJson('/api/admin/product', array_replace($this->validForm, $changes, ['variations' => $rows]));
    }

    private function leaves(int $productId)
    {
        return ProductVariation::where('product_id', $productId)->whereNotNull('sku')->orderBy('id')->get();
    }

    public function test_a_product_saved_with_no_variants_has_none(): void
    {
        $id = $this->save([])->assertSuccessful()->json('data.id');

        $this->assertSame(0, ProductVariation::count());
        $this->assertSame('500.000000', Product::findOrFail($id)->variation_price);
    }

    public function test_sizes_only_become_one_variant_each_with_its_own_price(): void
    {
        $id = $this->save([
            $this->row(['S'], '450'),
            $this->row(['M'], '480'),
            $this->row(['L'], '520.50'),
        ])->assertSuccessful()->json('data.id');

        $rows = ProductVariation::where('product_id', $id)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([$this->option['S'], $this->option['M'], $this->option['L']], $rows->pluck('product_attribute_option_id')->all());
        $this->assertSame(['450.000000', '480.000000', '520.500000'], $rows->pluck('price')->all());
        foreach ($rows as $row) {
            $this->assertNull($row->parent_id);
            $this->assertSame($this->size->id, $row->product_attribute_id);
            $this->assertNotNull($row->sku);
        }

        // The website lists the product from its cheapest variant; the
        // selling price typed on the form stays what it was.
        $product = Product::findOrFail($id);
        $this->assertSame('450.000000', $product->variation_price);
        $this->assertSame('500.000000', $product->selling_price);
    }

    public function test_size_and_colour_become_every_chosen_combination(): void
    {
        // M / Blue was taken out on the form. One row arrives colour first:
        // the order the form lists the two ids in must not matter.
        $id = $this->save([
            $this->row(['S', 'Red'], '450'),
            $this->row(['S', 'Blue'], '460'),
            $this->row(['Red', 'M'], '470'),
        ])->assertSuccessful()->json('data.id');

        $roots = ProductVariation::where('product_id', $id)->whereNull('parent_id')->orderBy('id')->get();
        $this->assertSame([$this->option['S'], $this->option['M']], $roots->pluck('product_attribute_option_id')->all());
        foreach ($roots as $root) {
            $this->assertSame($this->size->id, $root->product_attribute_id);
            $this->assertNull($root->sku, 'a size that still needs a colour is not sellable by itself');
        }

        $leaves = $this->leaves($id);
        $this->assertCount(3, $leaves);
        $this->assertSame(
            [
                [$roots[0]->id, $this->option['Red'], '450.000000'],
                [$roots[0]->id, $this->option['Blue'], '460.000000'],
                [$roots[1]->id, $this->option['Red'], '470.000000'],
            ],
            $leaves->map(fn ($leaf) => [$leaf->parent_id, $leaf->product_attribute_option_id, $leaf->price])->all()
        );
        $this->assertSame([$this->colour->id], $leaves->pluck('product_attribute_id')->unique()->values()->all());
        $this->assertSame(5, ProductVariation::where('product_id', $id)->count());
        $this->assertSame('450.000000', Product::findOrFail($id)->variation_price);
    }

    public function test_a_typed_sku_is_kept_and_an_empty_one_is_made_up(): void
    {
        $id = $this->save([
            $this->row(['S'], '450', '8801234567893'),
            $this->row(['M'], '450', ''),
            $this->row(['L'], '450'),
        ])->assertSuccessful()->json('data.id');

        $skus = $this->leaves($id)->pluck('sku')->all();
        $this->assertSame('8801234567893', $skus[0]);
        foreach ([$skus[1], $skus[2]] as $made) {
            $this->assertMatchesRegularExpression('/^\d{20}$/', $made);
        }
        $this->assertCount(3, array_unique($skus));
        $this->assertNotContains($this->validForm['sku'], $skus);
    }

    public static function barcodeTypes(): array
    {
        return ['EAN-13' => [BarcodeType::EAN_13], 'UPC-A' => [BarcodeType::UPC_A]];
    }

    /**
     * The Variations tab opens a variant's barcode picture, so every sellable
     * variant needs one - for the 20-digit automatic SKU too, which the
     * barcode drawer refuses when it is handed the whole number.
     */
    #[DataProvider('barcodeTypes')]
    public function test_every_sellable_variant_gets_a_barcode_picture(int $barcodeType): void
    {
        $id = $this->save([
            $this->row(['S', 'Red'], '450', '11111111111111111112'),
            $this->row(['S', 'Blue'], '450', '8801234567893'),
            $this->row(['M', 'Red'], '450', '8801234567890'),
            $this->row(['M', 'Blue'], '450'),
        ], ['barcode_id' => $barcodeType])->assertSuccessful()->json('data.id');

        $leaves = $this->leaves($id);
        $this->assertCount(4, $leaves);
        foreach ($leaves as $leaf) {
            $picture = $leaf->getFirstMedia('product-variation-barcode');
            $this->assertNotNull($picture, 'variant ' . $leaf->sku . ' has no barcode picture');
            $this->assertSame('image/jpeg', $picture->mime_type);
        }
        // The two sizes are only steps towards a colour.
        $this->assertSame(4, DB::table('media')->where('collection_name', 'product-variation-barcode')->count());
    }

    public function test_the_variations_tab_and_the_till_read_what_the_form_saved(): void
    {
        $id = $this->save([
            $this->row(['S', 'Red'], '450'),
            $this->row(['S', 'Blue'], '460'),
            $this->row(['M', 'Red'], '470'),
        ])->assertSuccessful()->json('data.id');

        $tab = $this->getJson('/api/admin/product/variation/' . $id . '/single-tree')->assertOk()->json('data');
        $this->assertSame(
            [['Size' => 'S', 'Color' => 'Red'], ['Size' => 'S', 'Color' => 'Blue'], ['Size' => 'M', 'Color' => 'Red']],
            array_column($tab, 'options')
        );

        $first = $this->getJson('/api/admin/product/initial-variation/' . $id)->assertOk()->json('data');
        $this->assertSame(['S', 'M'], array_column($first, 'product_attribute_option_name'));
        $this->assertSame(['Size'], array_values(array_unique(array_column($first, 'product_attribute_name'))));

        $second = $this->getJson('/api/admin/product/children-variation/' . $first[0]['id'])->assertOk()->json('data');
        $this->assertSame(['Red', 'Blue'], array_column($second, 'product_attribute_option_name'));
        $this->assertEquals([450, 460], array_map('floatval', array_column($second, 'old_price')));
    }

    public static function refusedLists(): array
    {
        return [
            'no price'                      => [[[['S'], '']], 'variations.0.price'],
            'a price of zero'               => [[[['S'], '0']], 'variations.0.price'],
            'a price that is not a number'  => [[[['S'], 'abc']], 'variations.0.price'],
            'no option at all'              => [[[[], '450']], 'variations.0.options'],
            'an option that does not exist' => [[[['S'], '450'], [['Nope'], '450']], 'variations.1.options'],
            'two sizes in one variant'      => [[[['S', 'M'], '450']], 'variations.0.options'],
            'size only next to size+colour' => [[[['S', 'Red'], '450'], [['M'], '450']], 'variations.1.options'],
            'the same combination twice'    => [[[['S', 'Red'], '450'], [['Red', 'S'], '460']], 'variations.1.options'],
            'letters in a sku'              => [[[['S'], '450', 'AB12']], 'variations.0.sku'],
            'a sku longer than 20 digits'   => [[[['S'], '450', '123456789012345678901']], 'variations.0.sku'],
            'the product\'s own sku'        => [[[['S'], '450', '01234567890123456789']], 'variations.0.sku'],
            'one sku on two variants'       => [[[['S'], '450', '5550001'], [['M'], '450', '5550001']], 'variations.1.sku'],
            'another product\'s sku'        => [[[['S'], '450', '7770001']], 'variations.0.sku'],
            'another variation\'s sku'      => [[[['S'], '450', '7770002']], 'variations.0.sku'],
        ];
    }

    #[DataProvider('refusedLists')]
    public function test_a_wrong_variant_list_saves_nothing_and_names_the_row(array $rows, string $error): void
    {
        $other = Product::create([
            'name' => 'Older Shirt', 'slug' => 'older-shirt', 'sku' => '7770001', 'status' => Status::ACTIVE,
            'buying_price' => 1, 'selling_price' => 100, 'maximum_purchase_quantity' => 5,
        ]);
        ProductVariation::create([
            'product_id' => $other->id, 'product_attribute_id' => $this->size->id,
            'product_attribute_option_id' => $this->option['S'], 'price' => 100, 'sku' => '7770002',
        ]);

        $this->save(array_map(fn ($row) => $this->row(...$row), $rows))
            ->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertSame(1, Product::count(), 'the product must not be saved without its variants');
        $this->assertSame(1, ProductVariation::count());
        $this->assertSame(0, DB::table('media')->count());
    }

    public function test_more_than_a_hundred_variants_are_refused(): void
    {
        $this->save(array_fill(0, 101, $this->row(['S'], '450')))
            ->assertUnprocessable()->assertJsonValidationErrors('variations');

        $this->assertSame(0, Product::count());
    }

    public function test_a_refused_row_says_which_variant_it_is(): void
    {
        $messages = $this->save([$this->row(['S'], '450'), $this->row(['M'], '')])
            ->assertUnprocessable()->json('errors');

        $this->assertStringContainsString('2', $messages['variations.1.price'][0]);
        $this->assertStringNotContainsString('variations.1', $messages['variations.1.price'][0]);
    }

    /**
     * The edit form has no variant builder: a product's variants are changed
     * on its Variations tab. A list sent with an edit must change nothing.
     */
    public function test_editing_a_product_ignores_a_variant_list(): void
    {
        $id = $this->save([$this->row(['S'], '450')])->assertSuccessful()->json('data.id');

        $this->postJson('/api/admin/product/' . $id, array_replace($this->validForm, [
            'selling_price' => '600',
            'variations'    => [$this->row(['M'], '10'), $this->row(['L'], 'not a price')],
        ]))->assertSuccessful();

        $this->assertSame(1, ProductVariation::count());
        $product = Product::findOrFail($id);
        $this->assertSame('600.000000', $product->selling_price);
        $this->assertSame('450.000000', $product->variation_price);
    }

    /**
     * The Variations pop-up proposes a 20-digit SKU. On an EAN-13 product the
     * barcode drawer read digit 13 of it as a check digit and refused nine
     * numbers in ten, so the variant was not saved at all.
     */
    public function test_the_variations_pop_up_saves_an_automatic_sku_on_an_ean_13_product(): void
    {
        $id = $this->save([])->assertSuccessful()->json('data.id');

        foreach (['S' => '11111111111111111112', 'M' => '20202020202020202027', 'L' => '31313131313131313135'] as $name => $sku) {
            $this->postJson('/api/admin/product/variation/' . $id . '/store', ['attribute' => json_encode([[
                'product_attribute_id' => $this->size->id, 'product_attribute_option_id' => $this->option[$name],
                'price' => '450', 'sku' => $sku,
            ]])])->assertSuccessful();
        }

        $leaves = $this->leaves($id);
        $this->assertSame(['11111111111111111112', '20202020202020202027', '31313131313131313135'], $leaves->pluck('sku')->all());
        foreach ($leaves as $leaf) {
            $this->assertNotNull($leaf->getFirstMedia('product-variation-barcode'));
        }
    }

    /**
     * "+ New" on the form saves a size or a colour straight into Settings,
     * like the brand quick-add: whoever may add products may add one.
     * Renaming and deleting stay with Settings.
     */
    public function test_whoever_adds_products_can_add_a_variant_type_and_a_value(): void
    {
        $typeId = $this->postJson('/api/admin/setting/product-attribute', ['name' => 'Shade'])
            ->assertSuccessful()->json('data.id');
        $this->postJson('/api/admin/setting/product-attribute-option/' . $typeId, ['name' => 'Ivory'])
            ->assertSuccessful()->assertJsonPath('data.name', 'Ivory');

        $this->assertDatabaseHas('product_attribute_options', ['product_attribute_id' => $typeId, 'name' => 'Ivory']);

        $this->putJson('/api/admin/setting/product-attribute/' . $typeId, ['name' => 'Tone'])->assertForbidden();
        $this->deleteJson('/api/admin/setting/product-attribute/' . $typeId)->assertForbidden();
        $this->deleteJson('/api/admin/setting/product-attribute-option/' . $typeId . '/' . ProductAttributeOption::where('name', 'Ivory')->value('id'))
            ->assertForbidden();
        $this->assertDatabaseHas('product_attributes', ['id' => $typeId, 'name' => 'Shade']);
    }

    public function test_staff_who_cannot_add_products_cannot_add_a_variant_value(): void
    {
        Sanctum::actingAs($this->staff('viewer', ['products']));

        $this->postJson('/api/admin/setting/product-attribute', ['name' => 'Shade'])->assertForbidden();
        $this->postJson('/api/admin/setting/product-attribute-option/' . $this->size->id, ['name' => 'XXL'])->assertForbidden();

        $this->assertDatabaseMissing('product_attribute_options', ['name' => 'XXL']);
    }
}
