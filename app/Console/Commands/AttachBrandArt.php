<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\ProductBrand;
use App\Support\BrandMetaResolver;
use Illuminate\Console\Command;

/**
 * Gives every brand that has no picture its Suglow brand card.
 *
 * Not one brand had a picture of its own, so the brand grid showed initials
 * and brand pages shared the generic site card. The cards in
 * public/images/art/brands/<slug>.webp (Higgsfield illustrations of each
 * brand's signature product, unbranded, with the name set in the shop font -
 * never an imitation of the brand's logo) are attached to the brand exactly
 * as an admin upload would be, so staff can still replace any of them in
 * Admin -> Brands.
 *
 * Never touches a brand that already has a picture. Safe to run again: brands
 * it has done already have one.
 */
class AttachBrandArt extends Command
{
    protected $signature = 'brands:attach-art
        {--dry-run : List what would be attached without changing anything}';

    protected $description = "Attach the shop's brand cards to brands that have no picture";

    public const DIRECTORY = 'images/art/brands';

    public function handle(): int
    {
        $attached = [];
        $rows     = [];

        foreach (ProductBrand::query()->where('is_default', false)->orderBy('name')->get() as $brand) {
            $card = self::cardFor($brand);

            if ($brand->getMedia('product-brand')->isNotEmpty()) {
                $rows[] = [$brand->name, $brand->slug, 'has a picture - left alone'];
                continue;
            }
            if ($card === null) {
                $rows[] = [$brand->name, $brand->slug, 'no card for this slug'];
                continue;
            }
            if ($this->option('dry-run')) {
                $rows[] = [$brand->name, $brand->slug, 'would attach ' . basename($card)];
                continue;
            }

            $brand->addMedia($card)
                ->preservingOriginal()
                ->usingFileName($brand->slug . '.webp')
                ->toMediaCollection('product-brand');

            $attached[] = $brand->slug;
            $rows[]     = [$brand->name, $brand->slug, 'attached'];
        }

        $this->table(['brand', 'slug', 'result'], $rows);

        if ($attached) {
            // The brand list API and the brand pages' share image and schema
            // logo are cached; without this they keep the initials for hours.
            foreach ($attached as $slug) {
                BrandMetaResolver::forget($slug);
            }
            CachePublicResponse::flush();
        }

        $this->info(($this->option('dry-run') ? 'Dry run - nothing changed. ' : '') . count($attached) . ' brand(s) given a picture.');

        return self::SUCCESS;
    }

    /** The card shipped for this brand, by its slug; null when there is none. */
    public static function cardFor(ProductBrand $brand): ?string
    {
        if (blank($brand->slug) || !preg_match('/^[a-z0-9-]+$/', $brand->slug)) {
            return null;
        }

        $path = public_path(self::DIRECTORY . '/' . $brand->slug . '.webp');

        return is_file($path) ? $path : null;
    }
}
