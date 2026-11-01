<?php

namespace App\Support;

use Exception;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * How a photo a customer sends is kept: review photos, return-request photos
 * and the profile photo.
 *
 * The file is rebuilt from its pixels before it is stored, so nothing else in
 * it reaches original_url. A phone's JPEG usually carries EXIF with the GPS
 * position it was taken at - for a review photo, often the customer's home -
 * and the review form's shrink in the browser (reviewPhotoService.js) is
 * skipped by the older pages and by anything posting to the API directly.
 * XMP, PNG text chunks, comments and a script riding behind the image data go
 * the same way. The EXIF orientation is applied to the pixels first, since
 * the tag that told the browser to turn the photo is gone afterwards.
 *
 * It is stored under a random name with the extension of what its bytes are:
 * the client's name used to be kept, and public/storage serves a PNG called
 * photo.html as a web page on this origin.
 *
 * Staff uploads (products, banners) do not come through here and keep their
 * quality and colour profile.
 */
final class CustomerPhoto
{
    /**
     * The media custom property every rebuilt photo carries, so photos:scrub
     * (which cleans the ones stored before this) never rebuilds one twice.
     */
    public const REBUILT = 'rebuilt';

    /**
     * Decoding costs about 4 bytes a pixel, twice over when the photo has to
     * be turned. No phone photo within the 2 MB upload limit comes near this;
     * a small file claiming a huge size used to exhaust PHP's memory while
     * its thumbnail was made, killing the request.
     */
    private const MAX_PIXELS = 25_000_000;

    // As the review form's first try in the browser and the image optimizer
    // settings; higher only grows a heavily compressed upload past its size.
    private const QUALITY = 85;

    public static function add(HasMedia $model, UploadedFile $photo, string $collection): Media
    {
        return self::addMany($model, [$photo], $collection)[0];
    }

    /**
     * The model's one photo in $collection becomes this one. The old photo
     * goes only once the new one is in, so a refused photo leaves it.
     *
     * @throws Exception
     */
    public static function replace(HasMedia $model, UploadedFile $photo, string $collection): Media
    {
        $media = self::add($model, $photo, $collection);
        $model->clearMediaCollectionExcept($collection, [$media]);

        return $media;
    }

    /**
     * Every photo is rebuilt before any is stored, so one that cannot be
     * rebuilt refuses the request without leaving the others on disk.
     *
     * @param  UploadedFile[]  $photos
     * @return Media[]
     *
     * @throws Exception
     */
    public static function addMany(HasMedia $model, array $photos, string $collection): array
    {
        $names = [];
        foreach ($photos as $key => $photo) {
            $names[$key] = self::prepare($photo);
        }

        $added = [];
        foreach ($photos as $key => $photo) {
            $added[] = $model->addMedia($photo)
                ->usingFileName($names[$key])
                ->withCustomProperties([self::REBUILT => true])
                ->toMediaCollection($collection);
        }

        return $added;
    }

    /**
     * Re-encodes the image at $path from its pixels, in place, as the type
     * $extension names. Anything it cannot rebuild is refused (422) and the
     * file is left as it was.
     *
     * @throws Exception
     */
    public static function rebuild(string $path, string $extension): void
    {
        $extension = strtolower($extension);
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw self::unusable();
        }

        $size = @getimagesize($path);
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw self::unusable();
        }

        $bytes = (string) file_get_contents($path);
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw self::unusable();
        }

        if ($extension === 'jpg' || $extension === 'jpeg') {
            $image = self::upright($image, self::orientation($bytes));
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $written = match ($extension) {
            'jpg', 'jpeg' => imagejpeg($image, $path, self::QUALITY),
            'png'         => imagepng($image, $path),
            'webp'        => imagepalettetotruecolor($image) && imagewebp($image, $path, self::QUALITY),
        };
        // The media library reads the new size straight after this.
        clearstatcache(true, $path);

        if (!$written) {
            throw self::unusable();
        }
    }

    /** Rebuilds the upload in place and returns the name to store it under. */
    private static function prepare(UploadedFile $photo): string
    {
        // From the bytes, never from the client's name.
        $extension = (string) $photo->guessExtension();

        self::rebuild((string) $photo->getRealPath(), $extension);

        return Str::random(40) . '.' . $extension;
    }

    /** The EXIF orientation (1-8) of a JPEG; 1 when it carries none. */
    private static function orientation(string $jpeg): int
    {
        $length = strlen($jpeg);
        $at     = 2;

        // The header segments run from the start marker to start-of-scan,
        // each a marker and a big-endian length that counts itself.
        while ($at + 4 <= $length && $jpeg[$at] === "\xFF") {
            $marker = ord($jpeg[$at + 1]);
            if ($marker === 0xFF) {
                $at++;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            $size = unpack('n', $jpeg, $at + 2)[1];
            if ($marker === 0xE1 && substr($jpeg, $at + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($jpeg, $at + 10, max(0, $size - 8)));
            }
            $at += 2 + $size;
        }

        return 1;
    }

    /** Tag 0x0112 of IFD0 in an EXIF TIFF block, in either byte order. */
    private static function tiffOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);
        if (strlen($tiff) < 8 || ($order !== 'II' && $order !== 'MM')) {
            return 1;
        }

        [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
        $ifd = unpack($long, $tiff, 4)[1];
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }

        $entries = unpack($short, $tiff, $ifd)[1];
        for ($i = 0; $i < $entries; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                break;
            }
            if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                $value = unpack($short, $tiff, $entry + 8)[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** Turns the pixels the way the orientation tag said to (imagerotate turns anticlockwise). */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $degrees = [3 => 180, 5 => 90, 6 => -90, 7 => -90, 8 => 90][$orientation] ?? 0;
        if ($degrees === 0) {
            return $image;
        }

        $turned = imagerotate($image, $degrees, 0);
        if ($turned === false) {
            throw self::unusable();
        }

        return $turned;
    }

    private static function unusable(): Exception
    {
        return new Exception(trans('validation.uploaded', ['attribute' => 'photo']), 422);
    }
}
