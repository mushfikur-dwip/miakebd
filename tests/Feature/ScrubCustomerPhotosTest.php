<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\ReturnOrderStatus;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ReturnAndRefund;
use App\Models\ReturnReason;
use App\Models\User;
use App\Support\CustomerPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Concerns\MakesTestImages;
use Tests\TestCase;

/**
 * photos:scrub - the customer photos stored before uploads were rebuilt on
 * arrival: their EXIF (a phone's GPS position) goes, they are turned upright
 * and get fresh thumbnails, and a name that is not what the bytes are gets a
 * random one that is.
 */
class ScrubCustomerPhotosTest extends TestCase
{
    use MakesTestImages, RefreshDatabase;

    private User $customer;
    private Product $product;
    private ProductReview $review;
    private ReturnAndRefund $returnRequest;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
        $this->review = ProductReview::create([
            'user_id' => $this->customer->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => 'Lovely',
        ]);
        $this->returnRequest = ReturnAndRefund::create([
            'return_reason_id' => ReturnReason::create(['title' => 'Damaged', 'status' => Status::ACTIVE])->id,
            'note' => '', 'order_id' => 1, 'user_id' => $this->customer->id, 'order_serial_no' => 1001,
            'status' => ReturnOrderStatus::PENDING,
        ]);
    }

    public function test_an_old_review_photo_is_rebuilt_upright_without_its_exif(): void
    {
        $media = $this->oldPhoto($this->review, 'product-review', 'IMG_0001.JPEG', self::withExif(self::testCard(), 6));
        // Gone now, so finding it afterwards shows the thumbnail was made again.
        Storage::disk('public')->delete($media->getPathRelativeToRoot('thumb'));

        $this->artisan('photos:scrub')->assertSuccessful();

        $media->refresh();
        $stored = $this->bytesOf($media);
        $this->assertSame('IMG_0001.JPEG', $media->file_name, 'a name that is what the bytes are stays');
        $this->assertNotContains(0xE1, self::jpegMarkers($stored));
        $this->assertStringNotContainsString('LeakyPhone', $stored);
        $this->assertSame([32, 64, 'image/jpeg'], self::sizeOf($stored), 'not turned upright');
        $this->assertSame(strlen($stored), (int) $media->size);
        $this->assertTrue(Storage::disk('public')->exists($media->getPathRelativeToRoot('thumb')), 'no fresh thumbnail');
    }

    public function test_a_photo_named_html_gets_a_random_name_of_what_its_bytes_are(): void
    {
        $media    = $this->oldPhoto($this->returnRequest, 'return', 'photo.html', self::png() . '<script>alert(document.domain)</script>');
        $original = $media->getPathRelativeToRoot();

        $this->artisan('photos:scrub')->assertSuccessful();

        $media->refresh();
        $disk = Storage::disk('public');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}[.]png$/', $media->file_name);
        $this->assertFalse($disk->exists($original));
        $this->assertStringNotContainsString('<script>', $this->bytesOf($media));
        $thumb = $media->getPathRelativeToRoot('thumb');
        $this->assertSame([$thumb], $disk->files(dirname($thumb)), 'the old thumbnail was left behind');
    }

    public function test_a_file_that_is_no_image_at_all_is_renamed_to_show_as_text(): void
    {
        // What the old review and return forms accepted before their file
        // rules were fixed; the profile collection takes any file to this day.
        $html  = '<html><script>alert(document.domain)</script></html>';
        $media = $this->oldPhoto($this->customer, 'profile', 'avatar.html', $html);

        $this->artisan('photos:scrub')->expectsOutputToContain('not an image')->assertSuccessful();

        $media->refresh();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}[.]txt$/', $media->file_name);
        $this->assertSame($html, $this->bytesOf($media), 'it is only renamed, never rewritten');
    }

    public function test_a_dry_run_lists_the_work_and_changes_nothing(): void
    {
        $photo  = $this->oldPhoto($this->review, 'product-review', 'IMG_0001.jpg', self::withExif(self::testCard(), 1));
        $named  = $this->oldPhoto($this->returnRequest, 'return', 'photo.html', self::png());
        $before = [$this->bytesOf($photo), $this->bytesOf($named)];

        $this->artisan('photos:scrub', ['--dry-run' => true])
            ->expectsOutputToContain('would rebuild')
            ->expectsOutputToContain('Dry run - nothing changed.')
            ->assertSuccessful();

        $photo->refresh();
        $named->refresh();
        $this->assertSame(['IMG_0001.jpg', 'photo.html'], [$photo->file_name, $named->file_name]);
        $this->assertSame($before, [$this->bytesOf($photo), $this->bytesOf($named)]);
        $this->assertFalse($photo->hasCustomProperty(CustomerPhoto::REBUILT));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $photo = $this->oldPhoto($this->review, 'product-review', 'IMG_0001.jpg', self::withExif(self::testCard(), 1));
        $named = $this->oldPhoto($this->customer, 'profile', 'avatar.html', '<html></html>');
        $this->artisan('photos:scrub')->assertSuccessful();
        $after = [$photo->fresh()->file_name, $this->bytesOf($photo->fresh()), $named->fresh()->file_name];

        $this->artisan('photos:scrub')->expectsOutputToContain('0 photo(s) rebuilt, 0 renamed')->assertSuccessful();

        $this->assertSame($after, [$photo->fresh()->file_name, $this->bytesOf($photo->fresh()), $named->fresh()->file_name]);
    }

    public function test_a_photo_rebuilt_on_upload_is_left_alone(): void
    {
        $media  = CustomerPhoto::add($this->review, $this->upload('IMG_0002.jpg', self::testCard()), 'product-review');
        $before = $this->bytesOf($media);

        $this->artisan('photos:scrub')->assertSuccessful();

        $this->assertSame($before, $this->bytesOf($media->fresh()), 'rebuilt a second time');
    }

    public function test_a_photo_that_cannot_be_rebuilt_is_reported_and_left_as_it_is(): void
    {
        $media = $this->oldPhoto($this->review, 'product-review', 'big.png', self::png());
        // Its stored file swapped for a pixel bomb: decoding it would exhaust
        // PHP's memory, so neither the rebuild nor its thumbnail may try.
        $bomb = self::pngClaiming(10000, 10000);
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $bomb);

        $this->artisan('photos:scrub')->expectsOutputToContain('could not be rebuilt')->assertSuccessful();

        $media->refresh();
        $this->assertSame('big.png', $media->file_name);
        $this->assertSame($bomb, $this->bytesOf($media));
        $this->assertFalse($media->hasCustomProperty(CustomerPhoto::REBUILT));
    }

    public function test_a_photo_named_html_is_renamed_even_when_it_cannot_be_rebuilt(): void
    {
        $media  = $this->oldPhoto($this->returnRequest, 'return', 'photo.html', self::png());
        $broken = self::pngWithBrokenData();
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $broken);

        $this->artisan('photos:scrub')->assertSuccessful();

        $media->refresh();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}[.]png$/', $media->file_name);
        $this->assertSame($broken, $this->bytesOf($media));
    }

    public function test_staff_photos_are_not_touched(): void
    {
        $jpeg  = self::withExif(self::testCard(), 1);
        $media = $this->product->addMedia($this->file($jpeg))->usingFileName('serum.jpg')->toMediaCollection('product');

        $this->artisan('photos:scrub')->assertSuccessful();

        $this->assertSame($jpeg, $this->bytesOf($media->fresh()));
    }

    public function test_a_missing_file_is_reported_and_the_rest_still_done(): void
    {
        $gone = $this->oldPhoto($this->review, 'product-review', 'gone.jpg', self::testCard());
        Storage::disk('public')->delete($gone->getPathRelativeToRoot());
        $photo = $this->oldPhoto($this->customer, 'profile', 'me.jpg', self::withExif(self::testCard(), 1));

        $this->artisan('photos:scrub')->expectsOutputToContain('file missing')->assertSuccessful();

        $this->assertNotContains(0xE1, self::jpegMarkers($this->bytesOf($photo->fresh())));
    }

    public function test_renaming_drops_the_cached_api_answers_that_carry_the_old_urls(): void
    {
        $this->oldPhoto($this->review, 'product-review', 'photo.html', self::png());
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->artisan('photos:scrub')->assertSuccessful();

        $this->assertGreaterThan($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1));
    }

    /** A photo stored the way uploads were before: as sent, under the client's name. */
    private function oldPhoto(HasMedia $model, string $collection, string $name, string $bytes): Media
    {
        return $model->addMedia($this->file($bytes))->usingFileName($name)->toMediaCollection($collection);
    }

    private function bytesOf(Media $media): string
    {
        return Storage::disk('public')->get($media->getPathRelativeToRoot());
    }
}
