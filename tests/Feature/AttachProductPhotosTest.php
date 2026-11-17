<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * products:attach-photos - the one-off that gives products with no photo the
 * cleaned-up, watermarked photo found for them (storage/app/product-photos/
 * <product id>.jpg). It must never replace a photo staff uploaded, must skip
 * anything that is not a product photo, and must be safe to run twice.
 */
class AttachProductPhotosTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        // Thumb/cover/preview conversions are queued; they are not under test.
        Queue::fake();

        $this->dir = sys_get_temp_dir() . '/suglow-photo-test-' . uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function product(string $name, array $extra = []): Product
    {
        $slug = \Illuminate\Support\Str::slug($name);

        return Product::create($extra + [
            'name' => $name, 'slug' => $slug, 'sku' => strtoupper($slug), 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500,
            'variation_price' => 500,
        ]);
    }

    /** A real (tiny) JPEG named <id>.jpg in the photo folder. */
    private function photoFor(int $id, ?string $name = null): string
    {
        $image = imagecreatetruecolor(40, 40);
        imagefill($image, 0, 0, imagecolorallocate($image, 250, 240, 235));
        $path = $this->dir . '/' . ($name ?? $id . '.jpg');
        imagejpeg($image, $path, 80);
        imagedestroy($image);

        return $path;
    }

    private function attach(array $options = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('products:attach-photos', ['--dir' => $this->dir] + $options);
    }

    public function test_photo_is_attached_to_a_product_without_one(): void
    {
        $serum = $this->product('Vitamin C Serum');
        $this->photoFor($serum->id);

        $this->attach()->expectsOutputToContain('1 product(s) given a photo.')->assertSuccessful();

        $media = $serum->fresh()->getMedia('product');
        $this->assertCount(1, $media);
        // Named after the product, not the id: image search reads file names.
        $this->assertSame('vitamin-c-serum.jpg', $media->first()->file_name);
        $this->assertSame(sha1_file($this->dir . '/' . $serum->id . '.jpg'), $media->first()->getCustomProperty('suglow_photo_sha1'));
        // Copied, not moved: the folder can be checked again afterwards.
        $this->assertFileExists($this->dir . '/' . $serum->id . '.jpg');
    }

    public function test_product_with_a_photo_is_left_alone(): void
    {
        $toner = $this->product('Rice Toner');
        $toner->addMedia($this->photoFor($toner->id, 'staff.jpg'))->preservingOriginal()
            ->usingFileName('staff-upload.jpg')->toMediaCollection('product');
        $this->photoFor($toner->id);

        $this->attach()->expectsOutputToContain('has a photo - left alone')->assertSuccessful();

        $media = $toner->fresh()->getMedia('product');
        $this->assertCount(1, $media);
        $this->assertSame('staff-upload.jpg', $media->first()->file_name);
    }

    public function test_file_for_a_missing_product_is_skipped(): void
    {
        $gone = $this->product('Old Cream');
        $this->photoFor($gone->id);
        $gone->delete();
        $this->photoFor(999999);

        $this->attach()->expectsOutputToContain('no such product')->assertSuccessful();

        $this->assertCount(0, Product::withTrashed()->find($gone->id)->getMedia('product'));
    }

    public function test_non_photo_files_are_skipped(): void
    {
        $mask = $this->product('Sheet Mask');
        File::put($this->dir . '/notes.txt', 'hello');
        File::put($this->dir . '/' . $mask->id . 'a.jpg', 'x');
        // Named like a photo, but not a JPEG inside.
        File::put($this->dir . '/' . $mask->id . '.jpg', 'not really a picture');

        $this->attach()->expectsOutputToContain('not a JPEG')->assertSuccessful();

        $this->assertCount(0, $mask->fresh()->getMedia('product'));
    }

    public function test_second_run_adds_nothing(): void
    {
        $balm = $this->product('Lip Balm');
        $this->photoFor($balm->id);

        $this->attach()->assertSuccessful();
        $this->attach()->expectsOutputToContain('0 product(s) given a photo.')->assertSuccessful();

        $this->assertCount(1, $balm->fresh()->getMedia('product'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $oil = $this->product('Body Oil');
        $this->photoFor($oil->id);

        $this->attach(['--dry-run' => true])
            ->expectsOutputToContain('would attach')
            ->expectsOutputToContain('Dry run - nothing changed.')
            ->assertSuccessful();

        $this->assertCount(0, $oil->fresh()->getMedia('product'));
    }

    public function test_hidden_and_pos_only_products_get_their_photo_too(): void
    {
        $hidden = $this->product('Hidden Powder', ['status' => Status::INACTIVE]);
        $till = $this->product('Till Lipstick', ['pos_only' => Ask::YES]);
        $this->photoFor($hidden->id);
        $this->photoFor($till->id);

        $this->attach()->expectsOutputToContain('2 product(s) given a photo.')->assertSuccessful();

        $this->assertCount(1, $hidden->fresh()->getMedia('product'));
        $this->assertCount(1, $till->fresh()->getMedia('product'));
    }

    public function test_one_failing_photo_does_not_stop_the_rest(): void
    {
        $broken = $this->product('Broken Gel');
        $good = $this->product('Good Gel');
        $this->photoFor($broken->id);
        $this->photoFor($good->id);
        // ~800 photos go in one run on the server; one bad one must not
        // leave the other several hundred undone.
        \Spatie\MediaLibrary\MediaCollections\Models\Media::creating(function ($media) use ($broken) {
            if ((int) $media->model_id === $broken->id) {
                throw new \RuntimeException('disk full');
            }
        });

        $this->attach()
            ->expectsOutputToContain('failed - disk full')
            ->expectsOutputToContain('1 product(s) given a photo.')
            ->expectsOutputToContain('1 failed')
            ->assertFailed();

        $this->assertCount(0, $broken->fresh()->getMedia('product'));
        $this->assertCount(1, $good->fresh()->getMedia('product'));
    }

    public function test_a_half_made_photo_is_removed_so_a_second_run_retries_it(): void
    {
        $gel = $this->product('Aloe Gel');
        $this->photoFor($gel->id);
        // Fails after the media row is saved, as a resized copy failing would.
        $fail = true;
        \Spatie\MediaLibrary\MediaCollections\Models\Media::created(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('resize failed');
            }
        });

        $this->attach()->expectsOutputToContain('failed - resize failed')->assertFailed();
        $this->assertCount(0, \Spatie\MediaLibrary\MediaCollections\Models\Media::where('model_id', $gel->id)->get());

        $fail = false;
        $this->attach()->expectsOutputToContain('1 product(s) given a photo.')->assertSuccessful();
        $this->assertCount(1, $gel->fresh()->getMedia('product'));
    }

    public function test_progress_is_printed_per_photo(): void
    {
        $first = $this->product('First Cream');
        $second = $this->product('Second Cream');
        $this->photoFor($first->id);
        $this->photoFor($second->id);

        $this->attach()
            ->expectsOutputToContain("[1/2] {$first->id}  First Cream  attached")
            ->expectsOutputToContain("[2/2] {$second->id}  Second Cream  attached")
            ->assertSuccessful();
    }

    public function test_a_missing_folder_is_an_error(): void
    {
        $this->artisan('products:attach-photos', ['--dir' => $this->dir . '/nope'])
            ->expectsOutputToContain('No photo folder')
            ->assertFailed();
    }
}
