<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ReturnAndRefund;
use App\Models\ReturnReason;
use App\Models\Stock;
use App\Models\User;
use App\Support\CustomerPhoto;
use App\Support\ReviewLink;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\MakesTestImages;
use Tests\TestCase;

/**
 * Every photo a customer can send - review photos (write-review page, the
 * edit page's add-a-photo, the rate link), return-request photos and the
 * profile photo - is stored under a random name with the extension of what
 * its bytes are, and rebuilt from its pixels so nothing else from the file
 * reaches original_url: no EXIF (a phone's GPS position), no XMP or PNG text,
 * no script riding behind the image data.
 */
class CustomerPhotoTest extends TestCase
{
    use MakesTestImages, RefreshDatabase;

    private Product $product;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['app.api_key' => 'test-key']);
        Storage::fake('public');

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);
    }

    // --- every customer upload path ---------------------------------------

    public static function uploadPaths(): array
    {
        return [
            'review, write-review page' => ['review'],
            'review, photo added later' => ['reviewPhoto'],
            'review, rate link'         => ['rateLink'],
            'return request'            => ['returnRequest'],
            'profile form'              => ['profile'],
            'profile photo'             => ['profilePhoto'],
        ];
    }

    #[DataProvider('uploadPaths')]
    public function test_a_png_named_html_is_stored_under_a_random_png_name(string $path): void
    {
        // Real PNG bytes pass image|mimes (they sniff the content), so only
        // the stored name decides whether public/storage serves it as a page.
        $polyglot = self::png() . '<script>alert(document.domain)</script>';

        $this->send($path, $this->upload('photo.html', $polyglot))->assertSuccessful();

        $media = $this->stored($path);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}[.]png$/', $media->file_name);
        $this->assertStringNotContainsString('<script>', $this->bytesOf($media));
    }

    #[DataProvider('uploadPaths')]
    public function test_a_jpeg_is_stored_without_its_exif(string $path): void
    {
        $jpeg = self::withExif(self::testCard(), 1);

        $this->send($path, $this->upload('IMG_0001.jpg', $jpeg))->assertSuccessful();

        $stored = $this->bytesOf($this->stored($path));
        $this->assertNotContains(0xE1, self::jpegMarkers($stored), 'an APP1 (EXIF) segment survived');
        $this->assertContains(0xDA, self::jpegMarkers($stored), 'not a JPEG any more');
        $this->assertStringNotContainsString('LeakyPhone', $stored);
    }

    public function test_a_photo_too_large_to_rebuild_is_refused_and_nothing_is_kept(): void
    {
        $this->send('review', $this->upload('photo.png', self::pngClaiming(10000, 10000)))
            ->assertStatus(422)
            ->assertJsonPath('message', 'The photo failed to upload.');

        $this->assertSame(0, ProductReview::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_one_unusable_photo_leaves_none_of_the_others_on_disk(): void
    {
        $this->deliveredOrder();
        Sanctum::actingAs($this->customer);

        $this->post('/api/frontend/product-review', [
            'product_id' => $this->product->id, 'star' => 5,
            'images'     => [$this->upload('good.png', self::png()), $this->upload('bomb.png', self::pngClaiming(10000, 10000))],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public static function profilePaths(): array
    {
        return ['profile form' => ['profile'], 'profile photo' => ['profilePhoto']];
    }

    #[DataProvider('profilePaths')]
    public function test_a_refused_profile_photo_leaves_the_old_one_in_place(string $path): void
    {
        $old = $this->customer->addMedia(UploadedFile::fake()->image('old.png', 10, 10))->toMediaCollection('profile');

        $this->send($path, $this->upload('photo.png', self::pngClaiming(10000, 10000)))->assertStatus(422);

        $this->assertSame([$old->id], $this->customer->fresh()->getMedia('profile')->pluck('id')->all());
    }

    #[DataProvider('profilePaths')]
    public function test_a_new_profile_photo_replaces_the_old_one(string $path): void
    {
        $old = $this->customer->addMedia(UploadedFile::fake()->image('old.png', 10, 10))->toMediaCollection('profile');

        $this->send($path, $this->upload('photo.png', self::png()))->assertSuccessful();

        $kept = $this->customer->fresh()->getMedia('profile');
        $this->assertCount(1, $kept);
        $this->assertNotSame($old->id, $kept->first()->id);
    }

    // --- the rebuild itself -----------------------------------------------

    public function test_the_exif_a_phone_writes_is_gone_after_the_rebuild(): void
    {
        $path = $this->file(self::withExif(self::testCard(), 1));
        if (function_exists('exif_read_data')) {
            // The fixture really is EXIF with a position in it.
            $before = exif_read_data($path);
            $this->assertSame('LeakyPhone', $before['Make']);
            $this->assertSame('N', $before['GPSLatitudeRef']);
        }

        CustomerPhoto::rebuild($path, 'jpg');

        $after = file_get_contents($path);
        $this->assertNotContains(0xE1, self::jpegMarkers($after));
        $this->assertStringNotContainsString('LeakyPhone', $after);
        $this->assertSame([64, 32, 'image/jpeg'], self::sizeOf($after));
    }

    /**
     * The 64x32 test card is red | green over blue | white. Each case is how
     * a browser shows it with that EXIF orientation - which the rebuilt file,
     * having no EXIF left, has to show by its pixels alone.
     */
    public static function orientations(): array
    {
        return [
            'no EXIF at all'           => [null, 'MM', [64, 32], ['red', 'green', 'blue', 'white']],
            '1 as taken'               => [1, 'MM', [64, 32], ['red', 'green', 'blue', 'white']],
            '2 mirrored'               => [2, 'MM', [64, 32], ['green', 'red', 'white', 'blue']],
            '3 upside down'            => [3, 'MM', [64, 32], ['white', 'blue', 'green', 'red']],
            '4 flipped'                => [4, 'MM', [64, 32], ['blue', 'white', 'red', 'green']],
            '5 transposed'             => [5, 'MM', [32, 64], ['red', 'blue', 'green', 'white']],
            '6 portrait'               => [6, 'MM', [32, 64], ['blue', 'red', 'white', 'green']],
            '7 transversed'            => [7, 'MM', [32, 64], ['white', 'green', 'blue', 'red']],
            '8 portrait the other way' => [8, 'MM', [32, 64], ['green', 'white', 'red', 'blue']],
            '6 in Intel byte order'    => [6, 'II', [32, 64], ['blue', 'red', 'white', 'green']],
        ];
    }

    /**
     * @param int[]    $size     width, height
     * @param string[] $quadrants top-left, top-right, bottom-left, bottom-right
     */
    #[DataProvider('orientations')]
    public function test_a_photo_is_turned_upright_before_its_exif_goes(?int $orientation, string $byteOrder, array $size, array $quadrants): void
    {
        $card = self::testCard();
        $path = $this->file($orientation === null ? $card : self::withExif($card, $orientation, $byteOrder));

        CustomerPhoto::rebuild($path, 'jpg');

        $after = file_get_contents($path);
        $this->assertSame([...$size, 'image/jpeg'], self::sizeOf($after));
        [$width, $height] = $size;
        $this->assertSame($quadrants, [
            self::colourAt($after, intdiv($width, 4), intdiv($height, 4)),
            self::colourAt($after, intdiv($width * 3, 4), intdiv($height, 4)),
            self::colourAt($after, intdiv($width, 4), intdiv($height * 3, 4)),
            self::colourAt($after, intdiv($width * 3, 4), intdiv($height * 3, 4)),
        ]);
    }

    public function test_a_png_loses_its_text_and_exif_chunks_but_keeps_its_transparency(): void
    {
        $path = $this->file(self::pngWithMetadata());

        CustomerPhoto::rebuild($path, 'png');

        $after = file_get_contents($path);
        $this->assertSame([], array_intersect(['tEXt', 'zTXt', 'iTXt', 'eXIf'], self::pngChunks($after)));
        $this->assertStringNotContainsString('LeakyPhone', $after);
        $this->assertSame([8, 8, 'image/png'], self::sizeOf($after));

        $image = imagecreatefromstring($after);
        $this->assertSame(127, (imagecolorat($image, 0, 0) >> 24) & 0x7F, 'the transparent pixel turned opaque');
        $this->assertSame(0, (imagecolorat($image, 4, 4) >> 24) & 0x7F);
        $this->assertSame('red', self::colourAt($after, 4, 4));
    }

    public function test_a_webp_loses_its_exif_chunk(): void
    {
        $path = $this->file(self::webpWithExif());
        $this->assertContains('EXIF', self::riffChunks(file_get_contents($path)));

        CustomerPhoto::rebuild($path, 'webp');

        $after = file_get_contents($path);
        $this->assertNotContains('EXIF', self::riffChunks($after));
        $this->assertStringNotContainsString('LeakyPhone', $after);
        $this->assertSame([8, 8, 'image/webp'], self::sizeOf($after));
    }

    public function test_a_script_behind_the_image_data_does_not_survive(): void
    {
        $path = $this->file(self::png() . '<script>alert(document.domain)</script>');

        CustomerPhoto::rebuild($path, 'png');

        $this->assertStringNotContainsString('<script>', file_get_contents($path));
    }

    public static function unusable(): array
    {
        return [
            'too many pixels to decode' => [fn () => self::pngClaiming(10000, 10000), 'png'],
            'image data that is broken' => [fn () => self::pngWithBrokenData(), 'png'],
            'a type it does not rebuild' => [fn () => self::gif(), 'gif'],
        ];
    }

    #[DataProvider('unusable')]
    public function test_a_photo_that_cannot_be_rebuilt_is_refused_untouched(\Closure $bytes, string $extension): void
    {
        $original = $bytes();
        $path     = $this->file($original);

        try {
            CustomerPhoto::rebuild($path, $extension);
            $this->fail('the photo was accepted');
        } catch (Exception $exception) {
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertSame($original, file_get_contents($path));
    }

    // --- sending through the real endpoints -------------------------------

    private function send(string $path, UploadedFile $photo): TestResponse
    {
        $headers = ['Accept' => 'application/json', 'x-api-key' => 'test-key'];

        if ($path === 'rateLink') {
            $order = $this->deliveredOrder();

            return $this->post("/api/frontend/rate/{$order->id}/" . ReviewLink::token($order->id), [
                'product_id' => $this->product->id, 'star' => 5, 'images' => [$photo],
            ], $headers);
        }

        Sanctum::actingAs($this->customer);

        switch ($path) {
            case 'review':
                $this->deliveredOrder();

                return $this->post('/api/frontend/product-review', [
                    'product_id' => $this->product->id, 'star' => 5, 'review' => 'Lovely', 'images' => [$photo],
                ], $headers);

            case 'reviewPhoto':
                $this->deliveredOrder();
                $review = ProductReview::create([
                    'user_id' => $this->customer->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => 'Lovely',
                ]);

                return $this->post("/api/frontend/product-review/upload-image/{$review->id}", ['image' => $photo], $headers);

            case 'returnRequest':
                $order  = $this->deliveredOrder();
                $reason = ReturnReason::create(['title' => 'Damaged', 'status' => Status::ACTIVE]);

                return $this->post("/api/frontend/return-order/request/{$order->id}", [
                    'return_reason_id' => $reason->id,
                    'note'             => 'The seal was broken',
                    'order_id'         => $order->id,
                    'order_serial_no'  => $order->order_serial_no,
                    'products'         => json_encode([['product_id' => $this->product->id, 'has_variation' => false, 'variation_id' => 0, 'quantity' => 1]]),
                    'image'            => [$photo],
                ], $headers);

            case 'profile':
                return $this->post('/api/profile', [
                    'name' => 'Rima', 'email' => 'rima@example.com', 'phone' => '1711111111', 'country_code' => '+880', 'image' => $photo,
                ], $headers);

            case 'profilePhoto':
                return $this->post('/api/profile/change-image', ['image' => $photo], $headers);
        }

        throw new \LogicException("unknown upload path {$path}");
    }

    private function stored(string $path): Media
    {
        $media = match ($path) {
            'review', 'reviewPhoto', 'rateLink' => ProductReview::sole()->getFirstMedia('product-review'),
            'returnRequest'                     => ReturnAndRefund::sole()->getFirstMedia('return'),
            'profile', 'profilePhoto'           => $this->customer->fresh()->getFirstMedia('profile'),
        };
        $this->assertNotNull($media, 'nothing was stored');

        return $media;
    }

    private function bytesOf(Media $media): string
    {
        return Storage::disk('public')->get($media->getPathRelativeToRoot());
    }

    /** A delivered web order for two of $this->product, with its stock row. */
    private function deliveredOrder(): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1095,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => OrderStatus::DELIVERED, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => 'SN' . $order->id]);

        Stock::create([
            'product_id' => $this->product->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->product->id, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'status' => Status::ACTIVE,
        ]);

        return $order;
    }
}
