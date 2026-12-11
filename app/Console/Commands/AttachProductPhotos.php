<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Support\CollectionMetaResolver;
use App\Support\ProductMetaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Gives products that have no photo the photo found for them.
 *
 * On 2026-11-13 1,061 of the 1,562 storefront products showed the grey
 * placeholder. For each one a real photo of that exact product was looked up
 * on the web (the brand's site first), squared up, and marked with the
 * Suglow logo; products with no trustworthy photo were skipped. The photos
 * reach the server as storage/app/product-photos/<product id>.jpg and this
 * command attaches each one exactly as an admin upload would be, so staff can
 * still replace any of them in Admin -> Products.
 *
 * Never touches a product that already has a photo (staff may have added one
 * since). Safe to run again: products it has done already have one.
 *
 * --replace-missing (added 2026-11-20): some products kept media rows whose
 * files are gone from the disk (2622-2634: every size answered 404), so the
 * storefront showed a broken image and the Meta feed left them out, yet they
 * counted as "has a photo". With the option, a product whose EVERY photo has
 * lost its original and all its resized copies gets those dead rows removed
 * and the new photo attached. One surviving file anywhere in the gallery
 * leaves the product alone.
 */
class AttachProductPhotos extends Command
{
    protected $signature = 'products:attach-photos
        {--dir= : Folder holding <product id>.jpg files (default storage/app/product-photos)}
        {--dry-run : List what would be attached without changing anything}
        {--replace-missing : Also replace photos whose files are all gone from the disk (broken images)}';

    protected $description = 'Attach the found product photos to products that have no photo';

    public function handle(): int
    {
        $dir = $this->option('dir') ?: storage_path('app/product-photos');

        if (!is_dir($dir)) {
            $this->error("No photo folder at {$dir}. Unzip the photos zip into storage/app first.");

            return self::FAILURE;
        }

        $files = collect(scandir($dir) ?: [])
            ->reject(fn (string $name) => $name === '.' || $name === '..' || is_dir($dir . '/' . $name))
            ->sort(SORT_NATURAL)
            ->values();

        $attached = [];
        $failed   = 0;
        $total    = $files->count();

        // One line per photo as it goes: on the server ~800 run in one go
        // (each makes five resized copies), so a table at the end would
        // leave the screen silent for many minutes.
        $report = function (int $n, string|int $id, string $label, string $result) use ($total): void {
            $this->line("[{$n}/{$total}] {$id}  {$label}  {$result}");
        };

        foreach ($files as $i => $name) {
            $n    = $i + 1;
            $path = $dir . '/' . $name;

            if (!preg_match('/^(\d+)\.jpg$/', $name, $m)) {
                $report($n, '-', $name, 'not a product photo - skipped');
                continue;
            }
            if (!self::isJpeg($path)) {
                $report($n, $m[1], $name, 'not a JPEG - skipped');
                continue;
            }

            $product = Product::query()->find((int) $m[1]);

            if ($product === null) {
                $report($n, $m[1], $name, 'no such product - skipped');
                continue;
            }
            $existing = $product->getMedia('product');
            $dead     = $existing->filter(fn (Media $media) => self::filesGone($media));
            $replace  = $existing->isNotEmpty() && $dead->count() === $existing->count();

            if ($existing->isNotEmpty() && !($replace && $this->option('replace-missing'))) {
                $report($n, $product->id, $product->name, 'has a photo - left alone'
                    . ($replace ? ' (its files are missing: --replace-missing replaces it)' : ''));
                continue;
            }
            if ($this->option('dry-run')) {
                $report($n, $product->id, $product->name, $replace
                    ? "would replace {$dead->count()} photo(s) whose files are missing and attach"
                    : 'would attach');
                continue;
            }

            try {
                if ($replace) {
                    // Only rows whose every file is already gone: deleting
                    // them removes nothing a visitor could still see.
                    $dead->each(fn (Media $media) => $media->delete());
                    $product->unsetRelation('media');
                }

                $product->addMedia($path)
                    ->preservingOriginal()
                    ->usingFileName(self::fileNameFor($product))
                    ->withCustomProperties(['suglow_photo_sha1' => sha1_file($path)])
                    ->toMediaCollection('product');
            } catch (\Throwable $e) {
                // Keep going: one bad photo must not leave the rest undone.
                // A failure after the media row was saved (a resized copy
                // failing) would leave a photo with missing sizes that a
                // second run skips as "has a photo", so remove it. The
                // product had no photo before this run (or only dead ones,
                // removed above), so whatever is in the collection now is ours.
                try {
                    $product->unsetRelation('media');
                    $product->getMedia('product')->each(fn ($media) => $media->delete());
                } catch (\Throwable) {
                    // Reported below either way.
                }
                $failed++;
                $report($n, $product->id, $product->name, 'failed - ' . Str::limit($e->getMessage(), 200));
                continue;
            }

            $attached[] = $product;
            $report($n, $product->id, $product->name, $replace
                ? "attached (replaced {$dead->count()} photo(s) whose files were missing)"
                : 'attached');
        }

        if ($attached) {
            // Product pages' share image, the catalogue API and the collection
            // pages are cached; without this they keep the placeholder for a
            // while after the photos are in.
            foreach ($attached as $product) {
                if (filled($product->slug)) {
                    ProductMetaResolver::forget($product->slug);
                }
            }
            CollectionMetaResolver::forgetAll();
            CachePublicResponse::flush();
        }

        $this->info(($this->option('dry-run') ? 'Dry run - nothing changed. ' : '') . count($attached) . ' product(s) given a photo.');

        if ($failed > 0) {
            $this->error("{$failed} failed - see the lines marked \"failed\" above. Running the command again retries them.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** The product's slug as the file name: image search reads file names. */
    public static function fileNameFor(Product $product): string
    {
        $base = Str::slug((string) $product->slug) ?: 'product-' . $product->id;

        return Str::limit($base, 150, '') . '.jpg';
    }

    /**
     * Whether a photo has lost its original and every resized copy, so it can
     * only ever show as a broken image (the storefront falls back from a
     * missing size to the original, and from there to nothing). When the disk
     * cannot be asked, the answer is "no": never delete what we cannot see.
     */
    private static function filesGone(Media $media): bool
    {
        try {
            if (Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                return false;
            }

            $conversionsDisk = Storage::disk($media->conversions_disk ?: $media->disk);

            foreach ($media->getGeneratedConversions()->filter()->keys() as $conversion) {
                if ($conversionsDisk->exists($media->getPathRelativeToRoot($conversion))) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function isJpeg(string $path): bool
    {
        if (filesize($path) < 100) {
            return false;
        }
        $info = @getimagesize($path);

        return is_array($info) && ($info[2] ?? null) === IMAGETYPE_JPEG;
    }
}
