<?php

namespace Tests\Feature;

use App\Console\Commands\AttachBrandArt;
use App\Enums\Status;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * brands:attach-art - the one-off that gives every brand without a picture
 * its logo from public/images/art/brands/<slug>.webp. It must never replace a
 * picture staff uploaded, and must be safe to run twice.
 */
class AttachBrandArtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        // Thumbnail/cover conversions are queued; they are not under test.
        Queue::fake();
    }

    private function brand(string $name, string $slug): ProductBrand
    {
        return ProductBrand::create(['name' => $name, 'slug' => $slug, 'status' => Status::ACTIVE]);
    }

    public function test_it_gives_a_brand_without_a_picture_its_logo(): void
    {
        $cosrx = $this->brand('Cosrx', 'cosrx');

        $this->artisan('brands:attach-art')->assertSuccessful();

        $media = $cosrx->fresh()->getMedia('product-brand');
        $this->assertCount(1, $media);
        $this->assertSame('cosrx.webp', $media->first()->file_name);
        // The shipped file is copied, not moved: the next deploy still has it.
        $this->assertFileExists(public_path('images/art/brands/cosrx.webp'));
    }

    public function test_a_picture_staff_uploaded_is_left_alone(): void
    {
        $cerave = $this->brand('CeraVe', 'cerave');
        $cerave->addMedia(public_path('images/art/brands/nivea.webp'))->preservingOriginal()
            ->usingFileName('uploaded.webp')->toMediaCollection('product-brand');

        $this->artisan('brands:attach-art')->assertSuccessful();

        $media = $cerave->fresh()->getMedia('product-brand');
        $this->assertCount(1, $media);
        $this->assertSame('uploaded.webp', $media->first()->file_name);
    }

    public function test_running_it_again_attaches_nothing_new(): void
    {
        $nivea = $this->brand('NIVEA', 'nivea');

        $this->artisan('brands:attach-art')->assertSuccessful();
        $this->artisan('brands:attach-art')->assertSuccessful();

        $this->assertCount(1, $nivea->fresh()->getMedia('product-brand'));
    }

    public function test_a_brand_with_no_logo_shipped_is_reported_not_broken(): void
    {
        $unknown = $this->brand('Brand Nobody Has Heard Of', 'brand-nobody-has-heard-of');

        $this->artisan('brands:attach-art')
            ->expectsOutputToContain('no card for this slug')
            ->assertSuccessful();

        $this->assertCount(0, $unknown->fresh()->getMedia('product-brand'));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $dove = $this->brand('DOVE', 'dove');

        $this->artisan('brands:attach-art --dry-run')
            ->expectsOutputToContain('would attach dove.webp')
            ->assertSuccessful();

        $this->assertCount(0, $dove->fresh()->getMedia('product-brand'));
    }

    public function test_a_slug_that_is_not_a_plain_slug_is_never_turned_into_a_path(): void
    {
        $odd = $this->brand('Odd', '../brands/cosrx');

        $this->assertNull(AttachBrandArt::cardFor($odd));
    }

    /** Every shipped logo is the brand tile's shape, so the grid stays even. */
    public function test_every_shipped_logo_is_600_by_375(): void
    {
        $files = glob(public_path('images/art/brands/*.webp'));

        $this->assertGreaterThanOrEqual(80, count($files));
        foreach ($files as $file) {
            [$width, $height] = getimagesize($file);
            $this->assertSame([600, 375], [$width, $height], basename($file) . ' is ' . $width . 'x' . $height);
        }
    }
}
