<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The product gallery's phone-size photo: a 600px-wide `phone` conversion,
 * exposed as `phone_images` beside `images`, falling back to the preview for
 * every photo that has no phone copy on disk (the whole catalogue until
 * media-library:regenerate --only=phone has run).
 */
class ProductPhoneImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function show(): array
    {
        CachePublicResponse::flush();

        return $this->getJson('/api/frontend/product/show/toner')->assertOk()->json('data');
    }

    public function test_the_phone_copy_is_600px_wide_whatever_the_shape(): void
    {
        $product = $this->product();
        foreach ([[1200, 1800], [1600, 1600], [1800, 1200]] as $i => [$w, $h]) {
            $product->addMedia(UploadedFile::fake()->image("photo$i.jpg", $w, $h))->toMediaCollection('product');
        }

        $sizes = $product->fresh()->getMedia('product')->map(fn ($media) => array_slice(getimagesize($media->getPath('phone')), 0, 2))->all();

        $this->assertSame([[600, 900], [600, 600], [600, 400]], $sizes);
    }

    public function test_the_api_lists_each_photos_phone_copy_in_gallery_order(): void
    {
        $product = $this->product();
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 1200, 1200))->toMediaCollection('product');
        $product->addMedia(UploadedFile::fake()->image('back.jpg', 1200, 1200))->toMediaCollection('product');

        $data = $this->show();

        $this->assertCount(2, $data['phone_images']);
        foreach ($data['images'] as $i => $preview) {
            $this->assertStringContainsString('-preview.', $preview);
            $this->assertSame(str_replace('-preview.', '-phone.', $preview), $data['phone_images'][$i]);
        }
    }

    public function test_a_photo_without_a_phone_copy_keeps_its_preview(): void
    {
        $product = $this->product();
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 1200, 1200))->toMediaCollection('product');
        $product->addMedia(UploadedFile::fake()->image('back.jpg', 1200, 1200))->toMediaCollection('product');
        $product->getMedia('product')->last()->markAsConversionNotGenerated('phone');

        $data = $this->show();

        $this->assertStringContainsString('-phone.', $data['phone_images'][0]);
        $this->assertSame($data['images'][1], $data['phone_images'][1]);
    }

    public function test_only_product_photos_get_a_phone_copy(): void
    {
        $product = $this->product();
        $barcode = $product->addMedia(UploadedFile::fake()->image('barcode.png', 800, 300))->toMediaCollection('product-barcode');

        $this->assertFalse($barcode->fresh()->hasGeneratedConversion('phone'));
    }
}
