<?php

namespace Tests\Feature;

use App\Console\Commands\AttachCategoryArt;
use App\Enums\Status;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * categories:attach-art - attaches public/images/art/categories/<slug>.jpg.
 * It fills empty categories, replaces the old banners only when asked, never
 * attaches the same file twice, and its square pictures get square
 * thumbnails (the old 252x183 settings made every tile 183px tall).
 */
class AttachCategoryArtTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every category on the live shop, by slug: the 13 of 2026-11-03, the
     * fashion department of 2026-11-15 and its Jewellery department of
     * 2026-11-23 (fashion:setup).
     */
    private const LIVE_SLUGS = [
        'all-product', 'skin-care', 'sunscreen', 'mask', 'men-care', 'hair-care', 'personal-care',
        'accessories', 'make-up', 'lip-care', 'baby-care', 'fragrance', 'moisturizer',
        'fashion', 'womens-fashion', 'mens-fashion', 'bags', 'jewellery',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function category(string $name, string $slug): ProductCategory
    {
        return ProductCategory::create(['name' => $name, 'slug' => $slug, 'status' => Status::ACTIVE]);
    }

    private function withOldBanner(ProductCategory $category): void
    {
        $category->addMedia(UploadedFile::fake()->image('old-banner.png', 327, 183))
            ->toMediaCollection('product-category');
    }

    public function test_a_category_without_a_picture_gets_its_picture(): void
    {
        $mask = $this->category('mask', 'mask');

        $this->artisan('categories:attach-art')->assertSuccessful();

        $media = $mask->fresh()->getMedia('product-category');
        $this->assertCount(1, $media);
        $this->assertSame('mask.jpg', $media->first()->file_name);
        // The shipped file is copied, not moved: the next deploy still has it.
        $this->assertFileExists(public_path('images/art/categories/mask.jpg'));
    }

    public function test_an_existing_picture_is_left_alone_without_replace(): void
    {
        $hair = $this->category('Hair Care', 'hair-care');
        $this->withOldBanner($hair);

        $this->artisan('categories:attach-art')
            ->expectsOutputToContain('use --replace')
            ->assertSuccessful();

        $media = $hair->fresh()->getMedia('product-category');
        $this->assertCount(1, $media);
        $this->assertSame('old-banner.png', $media->first()->file_name);
    }

    public function test_replace_swaps_the_old_banner_for_the_new_picture(): void
    {
        $skin = $this->category('Skin Care', 'skin-care');
        $this->withOldBanner($skin);

        $this->artisan('categories:attach-art --replace')
            ->expectsOutputToContain('replaced')
            ->assertSuccessful();

        $media = $skin->fresh()->getMedia('product-category');
        $this->assertCount(1, $media);
        $this->assertSame('skin-care.jpg', $media->first()->file_name);
        $this->assertSame(
            sha1_file(public_path('images/art/categories/skin-care.jpg')),
            $media->first()->getCustomProperty(AttachCategoryArt::HASH)
        );
    }

    public function test_running_it_again_attaches_nothing_new(): void
    {
        $lip = $this->category('LIP CARE', 'lip-care');

        $this->artisan('categories:attach-art --replace')->assertSuccessful();
        $first = $lip->fresh()->getFirstMedia('product-category');

        $this->artisan('categories:attach-art --replace')
            ->expectsOutputToContain('already has this picture')
            ->assertSuccessful();

        $media = $lip->fresh()->getMedia('product-category');
        $this->assertCount(1, $media);
        // Same media row, so the picture's address (and the CDN copy) stays.
        $this->assertSame($first->id, $media->first()->id);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $baby = $this->category('Baby care', 'baby-care');
        $this->withOldBanner($baby);

        $this->artisan('categories:attach-art --replace --dry-run')
            ->expectsOutputToContain('would be replaced with baby-care.jpg')
            ->assertSuccessful();

        $this->assertSame('old-banner.png', $baby->fresh()->getFirstMedia('product-category')->file_name);
    }

    public function test_a_category_with_no_picture_shipped_is_reported_not_broken(): void
    {
        $new = $this->category('Nail Care', 'nail-care');

        $this->artisan('categories:attach-art --replace')
            ->expectsOutputToContain('no picture for this slug')
            ->assertSuccessful();

        $this->assertCount(0, $new->fresh()->getMedia('product-category'));
    }

    public function test_a_slug_that_is_not_a_plain_slug_is_never_turned_into_a_path(): void
    {
        $odd = $this->category('Odd', '../categories/mask');

        $this->assertNull(AttachCategoryArt::artFor($odd));
    }

    /** The tile is square everywhere, so the thumbnail must be too, and sharp on a phone. */
    public function test_the_attached_picture_gets_square_thumb_and_cover(): void
    {
        $sun = $this->category('Sunscreen', 'sunscreen');

        $this->artisan('categories:attach-art')->assertSuccessful();

        $media = $sun->fresh()->getFirstMedia('product-category');
        $this->assertSame([400, 400], array_slice(getimagesize($media->getPath('thumb')), 0, 2));
        $this->assertSame([720, 720], array_slice(getimagesize($media->getPath('cover')), 0, 2));
        $this->assertStringEndsWith('sunscreen-thumb.jpg', $sun->fresh()->thumb);
    }

    /** An uploaded landscape banner is centre-cropped to a square, not squashed. */
    public function test_a_landscape_upload_gets_a_square_thumbnail(): void
    {
        $men = $this->category('Men care', 'men-care');
        $this->withOldBanner($men);

        $media = $men->fresh()->getFirstMedia('product-category');
        $this->assertSame([400, 400], array_slice(getimagesize($media->getPath('thumb')), 0, 2));
    }

    public function test_every_live_category_has_a_square_picture_shipped(): void
    {
        foreach (self::LIVE_SLUGS as $slug) {
            $file = public_path('images/art/categories/' . $slug . '.jpg');
            $this->assertFileExists($file);

            [$width, $height, $type] = getimagesize($file);
            $this->assertSame([1200, 1200, IMAGETYPE_JPEG], [$width, $height, $type], $slug . '.jpg');
            // Small enough that the original is a fine fallback if a
            // conversion is ever missing.
            $this->assertLessThan(200 * 1024, filesize($file), $slug . '.jpg');
        }

        $this->assertCount(count(self::LIVE_SLUGS), glob(public_path('images/art/categories/*.jpg')));
    }
}
