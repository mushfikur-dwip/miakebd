<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\ProductCategory;
use App\Support\CategoryMetaResolver;
use Illuminate\Console\Command;

/**
 * Gives the categories the shop's own pictures.
 *
 * The old pictures were landscape blue-and-yellow banners with the name baked
 * in, so the square tile cut the text ("IN CARE"), and Mask and Lip Care had
 * none. public/images/art/categories/<slug>.jpg holds Higgsfield model
 * photographs in the Shajgoj manner - a South Asian model using the
 * category's product, held large by her face, on a blush studio backdrop -
 * 1200x1200 with no text, as the tile prints the name
 * (docs/audits/2026-11-03-category-image-research.md).
 *
 * Without --replace it only fills categories that have no picture. With
 * --replace it also swaps out the old ones. Every picture it attaches keeps
 * the file's hash, so running it again never attaches the same file twice.
 * Pictures are attached exactly as an admin upload would be, so staff can
 * still change any of them in Admin -> Categories.
 */
class AttachCategoryArt extends Command
{
    protected $signature = 'categories:attach-art
        {--replace : Also replace pictures categories already have}
        {--dry-run : List what would be attached without changing anything}';

    protected $description = "Attach the shop's category pictures";

    public const DIRECTORY = 'images/art/categories';

    /** Media custom property holding the sha1 of the shipped file. */
    public const HASH = 'suglow_art_sha1';

    public function handle(): int
    {
        $attached = [];
        $rows     = [];
        $dryRun   = (bool) $this->option('dry-run');

        foreach (ProductCategory::query()->orderBy('id')->get() as $category) {
            $art     = self::artFor($category);
            $current = $category->getMedia('product-category')->last();

            if ($art === null) {
                $rows[] = [$category->name, $category->slug, 'no picture for this slug'];
                continue;
            }

            $hash = sha1_file($art);

            if ($current !== null && $current->getCustomProperty(self::HASH) === $hash) {
                $rows[] = [$category->name, $category->slug, 'already has this picture'];
                continue;
            }
            if ($current !== null && !$this->option('replace')) {
                $rows[] = [$category->name, $category->slug, 'has a picture - left alone (use --replace)'];
                continue;
            }

            $result = $current === null ? 'attached' : 'replaced';

            if ($dryRun) {
                $rows[] = [$category->name, $category->slug, 'would be ' . $result . ' with ' . basename($art)];
                continue;
            }

            $media = $category->addMedia($art)
                ->preservingOriginal()
                ->usingFileName($category->slug . '.jpg')
                ->withCustomProperties([self::HASH => $hash])
                ->toMediaCollection('product-category');

            // Only after the new picture is safely stored: a failed copy must
            // not leave the category with none.
            $category->clearMediaCollectionExcept('product-category', $media);

            $attached[] = $category->slug;
            $rows[]     = [$category->name, $category->slug, $result];
        }

        $this->table(['category', 'slug', 'result'], $rows);

        if ($attached) {
            // The category list API and the category pages' share image are
            // cached; without this they keep the old banners for hours.
            foreach ($attached as $slug) {
                CategoryMetaResolver::forget($slug);
            }
            CachePublicResponse::flush();
        }

        $this->info(($dryRun ? 'Dry run - nothing changed. ' : '') . count($attached) . ' category picture(s) attached.');

        return self::SUCCESS;
    }

    /** The picture shipped for this category, by its slug; null when there is none. */
    public static function artFor(ProductCategory $category): ?string
    {
        if (blank($category->slug) || !preg_match('/^[a-z0-9-]+$/', $category->slug)) {
            return null;
        }

        $path = public_path(self::DIRECTORY . '/' . $category->slug . '.jpg');

        return is_file($path) ? $path : null;
    }
}
