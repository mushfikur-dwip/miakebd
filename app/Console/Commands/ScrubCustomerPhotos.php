<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\ProductReview;
use App\Models\ReturnAndRefund;
use App\Models\User;
use App\Support\CustomerPhoto;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Cleans the customer photos stored before uploads were rebuilt on arrival
 * (App\Support\CustomerPhoto, PHOTO-PRIVACY 2026-11-01).
 *
 * Review, return-request and profile photos kept whatever the phone wrote
 * into them - usually the GPS position the photo was taken at - and return
 * and profile photos kept the customer's file name, so a PNG called
 * photo.html was served from /storage as a page. Each photo is rebuilt the
 * way new uploads are, on a copy that is then swapped in, so a failure never
 * leaves half a file; its thumbnails are made again from the clean copy. A
 * name that is not what the bytes are becomes a random one that is. A file
 * that is no image at all (the review and return forms once took anything)
 * is renamed to .txt, so it is shown as text and never run as a page; its
 * content is kept as it is.
 *
 * Rebuilt photos are marked (new uploads carry the same mark), so running it
 * again changes nothing. Staff uploads are not touched.
 */
class ScrubCustomerPhotos extends Command
{
    protected $signature = 'photos:scrub
        {--dry-run : List what would change without changing anything}';

    protected $description = 'Rebuild customer photos stored before EXIF/GPS stripping, and fix names that are not what the file is';

    /** The collections customers upload into, by the model that owns them. */
    private const COLLECTIONS = [
        ProductReview::class   => 'product-review',
        ReturnAndRefund::class => 'return',
        User::class            => 'profile',
    ];

    /** What a stored file may be named after; anything else is named .txt. */
    private const IMAGE_TYPES = ['jpg', 'png', 'webp', 'gif'];

    /** The types CustomerPhoto rebuilds. */
    private const REBUILT_TYPES = ['jpg', 'png', 'webp'];

    public function handle(FileManipulator $fileManipulator): int
    {
        $dryRun  = (bool) $this->option('dry-run');
        $rows    = [];
        $rebuilt = 0;
        $renamed = 0;
        $refused = 0;

        foreach ($this->photos()->lazyById(100) as $media) {
            $file = $media->file_name;

            if (config("filesystems.disks.{$media->disk}.driver") !== 'local') {
                $rows[] = [$media->id, $media->collection_name, $file, 'not on a local disk - skipped'];
                continue;
            }
            if (!is_file($this->pathOf($media))) {
                $rows[] = [$media->id, $media->collection_name, $file, 'file missing - skipped'];
                continue;
            }

            // What the bytes are, never what the name says.
            $type    = (string) (new File($this->pathOf($media)))->guessExtension();
            $nameAs  = in_array($type, self::IMAGE_TYPES, true) ? $type : 'txt';
            $rename  = self::extensionOf($file) !== $nameAs;
            $rebuild = in_array($type, self::REBUILT_TYPES, true) && !$media->hasCustomProperty(CustomerPhoto::REBUILT);

            if (!$rename && !$rebuild) {
                continue;
            }

            $note = $nameAs === 'txt' ? 'not an image - ' : '';

            if ($dryRun) {
                $would    = array_filter([$rebuild ? 'would rebuild' : null, $rename ? "would rename to .{$nameAs}" : null]);
                $rows[]   = [$media->id, $media->collection_name, $file, $note . implode(', ', $would)];
                $rebuilt += (int) $rebuild;
                $renamed += (int) $rename;
                continue;
            }

            $done = [];
            if ($rename) {
                // Saving the new name makes the media library move the file
                // and its thumbnails.
                $media->file_name = Str::random(40) . '.' . $nameAs;
                $media->save();
                $renamed++;
                $done[] = 'renamed to ' . $media->file_name;
            }
            if ($rebuild && $this->rebuild($media, $type, $fileManipulator)) {
                $rebuilt++;
                $done[] = 'rebuilt';
            } elseif ($rebuild) {
                $refused++;
                $done[] = 'could not be rebuilt - left as it is';
            }

            $result = $note . implode(', ', $done);
            $rows[] = [$media->id, $media->collection_name, $file, $result];
            Log::info("photos:scrub media {$media->id} ({$media->collection_name}) {$file}: {$result}");
        }

        if ($rows) {
            $this->table(['media', 'collection', 'file', 'result'], $rows);
        }

        if ($renamed > 0 && !$dryRun) {
            // Cached product/review answers carry the old file URLs.
            CachePublicResponse::flush();
        }

        $this->info($dryRun
            ? "Dry run - nothing changed. {$rebuilt} photo(s) would be rebuilt, {$renamed} renamed."
            : "{$rebuilt} photo(s) rebuilt, {$renamed} renamed, {$refused} could not be rebuilt.");

        return self::SUCCESS;
    }

    /** Customer photos, oldest first. */
    private function photos(): Builder
    {
        $class = config('media-library.media_model');

        return $class::query()->where(function (Builder $query) {
            foreach (self::COLLECTIONS as $model => $collection) {
                $query->orWhere(fn (Builder $pair) => $pair
                    ->where('model_type', (new $model)->getMorphClass())
                    ->where('collection_name', $collection));
            }
        });
    }

    /**
     * Rebuilds a copy beside the original and swaps it in - an error, or PHP
     * dying of memory, never leaves a customer's photo half written - then
     * makes the thumbnails again from it. False when the photo could not be
     * rebuilt; it is then exactly as it was.
     */
    private function rebuild(Media $media, string $type, FileManipulator $fileManipulator): bool
    {
        $path = $this->pathOf($media);
        $copy = dirname($path) . '/.scrub-' . Str::random(8);

        try {
            if (!copy($path, $copy)) {
                throw new Exception('could not copy it');
            }
            CustomerPhoto::rebuild($copy, $type);
            if (!rename($copy, $path)) {
                throw new Exception('could not replace it');
            }
        } catch (Throwable $exception) {
            Log::info("photos:scrub media {$media->id}: not rebuilt - {$exception->getMessage()}");

            return false;
        } finally {
            @unlink($copy);
        }
        clearstatcache(true, $path);

        $media->size = filesize($path);
        $media->setCustomProperty(CustomerPhoto::REBUILT, true);
        $media->save();

        $conversions = ConversionCollection::createForMedia($media)
            ->filter(fn (Conversion $conversion) => $conversion->shouldBePerformedOn($media->collection_name));

        try {
            // Made here and now, not on the queue: the old thumbnails were
            // made from the photo as it was.
            $fileManipulator->performConversions($conversions, $media);
        } catch (Throwable $exception) {
            // The photo itself is clean; its old thumbnails (made by GD,
            // without EXIF) stay until it is uploaded again.
            Log::warning("photos:scrub media {$media->id}: thumbnails not made again - {$exception->getMessage()}");
        }

        return true;
    }

    private function pathOf(Media $media): string
    {
        return Storage::disk($media->disk)->path($media->getPathRelativeToRoot());
    }

    private static function extensionOf(string $fileName): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return $extension === 'jpeg' ? 'jpg' : $extension;
    }
}
