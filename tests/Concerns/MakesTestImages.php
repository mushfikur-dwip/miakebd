<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;

/**
 * Real image bytes for photo tests: a test card whose quadrants show which
 * way it was turned, EXIF as a phone writes it (with a GPS position), PNGs
 * and WebPs carrying metadata, and files that cannot be rebuilt - plus
 * readers for what ended up in a stored file.
 */
trait MakesTestImages
{
    /** @var string[] */
    private array $testImageFiles = [];

    protected function tearDownMakesTestImages(): void
    {
        foreach ($this->testImageFiles as $path) {
            @unlink($path);
        }
    }

    protected function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'photo');
        file_put_contents($path, $bytes);

        return $this->testImageFiles[] = $path;
    }

    /**
     * An upload as PHP hands it over: its type is sniffed from the bytes. A
     * fake upload takes it from the name, and would be refused at validation.
     */
    protected function upload(string $name, string $bytes): UploadedFile
    {
        return new UploadedFile($this->file($bytes), $name, null, null, true);
    }

    protected static function encoded(\GdImage $image, string $type): string
    {
        ob_start();
        match ($type) {
            'jpeg' => imagejpeg($image, null, 100),
            'png'  => imagepng($image),
            'webp' => imagewebp($image, null, 90),
            'gif'  => imagegif($image),
        };

        return (string) ob_get_clean();
    }

    /** 64x32, red | green over blue | white; every quadrant fills whole JPEG blocks. */
    protected static function testCard(): string
    {
        $image = imagecreatetruecolor(64, 32);
        imagefilledrectangle($image, 0, 0, 31, 15, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 32, 0, 63, 15, imagecolorallocate($image, 0, 255, 0));
        imagefilledrectangle($image, 0, 16, 31, 31, imagecolorallocate($image, 0, 0, 255));
        imagefilledrectangle($image, 32, 16, 63, 31, imagecolorallocate($image, 255, 255, 255));

        return self::encoded($image, 'jpeg');
    }

    protected static function png(): string
    {
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));

        return self::encoded($image, 'png');
    }

    protected static function gif(): string
    {
        return self::encoded(imagecreatetruecolor(8, 8), 'gif');
    }

    /** The JPEG with a phone's EXIF APP1 segment right after its start marker. */
    protected static function withExif(string $jpeg, int $orientation, string $byteOrder = 'MM'): string
    {
        $payload = "Exif\0\0" . self::tiff($orientation, $byteOrder);

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /**
     * EXIF as a phone writes it: the camera make, the orientation and a GPS
     * position (23 46 50.85 N, 90 24 54.72 E). Offsets count from the
     * start of this TIFF header.
     */
    protected static function tiff(int $orientation, string $byteOrder): string
    {
        [$short, $long] = $byteOrder === 'II' ? ['v', 'V'] : ['n', 'N'];
        $entry     = fn (int $tag, int $type, int $count, string $value) => pack($short, $tag) . pack($short, $type) . pack($long, $count) . $value;
        $rationals = fn (array $parts) => implode('', array_map(fn ($part) => pack($long, $part[0]) . pack($long, $part[1]), $parts));
        $make      = "LeakyPhone\0";

        return $byteOrder . pack($short, 42) . pack($long, 8)
            // IFD0 at 8: Make, Orientation, the GPS IFD's offset (42 bytes, to 50)
            . pack($short, 3)
            . $entry(0x010F, 2, strlen($make), pack($long, 50))
            . $entry(0x0112, 3, 1, pack($short, $orientation) . "\0\0")
            . $entry(0x8825, 4, 1, pack($long, 62))
            . pack($long, 0)
            // the make at 50, padded to 62
            . $make . "\0"
            // the GPS IFD at 62 (54 bytes, to 116)
            . pack($short, 4)
            . $entry(0x0001, 2, 2, "N\0\0\0")
            . $entry(0x0002, 5, 3, pack($long, 116))
            . $entry(0x0003, 2, 2, "E\0\0\0")
            . $entry(0x0004, 5, 3, pack($long, 140))
            . pack($long, 0)
            // latitude at 116, longitude at 140
            . $rationals([[23, 1], [46, 1], [5085, 100]])
            . $rationals([[90, 1], [24, 1], [5472, 100]]);
    }

    protected static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** 8x8 opaque red with a transparent top-left pixel, plus text, EXIF and XMP chunks. */
    protected static function pngWithMetadata(): string
    {
        $image = imagecreatetruecolor(8, 8);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 0));
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        $png = self::encoded($image, 'png');

        // after the signature (8 bytes) and IHDR (25)
        return substr($png, 0, 33)
            . self::pngChunk('tEXt', "Comment\0LeakyPhone")
            . self::pngChunk('eXIf', self::tiff(1, 'MM'))
            . self::pngChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0<x:xmpmeta>LeakyPhone</x:xmpmeta>")
            . substr($png, 33);
    }

    /** A real PNG whose header says width x height - nothing a 2 MB phone photo has. */
    protected static function pngClaiming(int $width, int $height): string
    {
        $png  = self::png();
        $ihdr = pack('NN', $width, $height) . substr($png, 24, 5);

        return substr($png, 0, 8) . self::pngChunk('IHDR', $ihdr) . substr($png, 33);
    }

    /** Header fine, image data garbled (its CRC no longer matches). */
    protected static function pngWithBrokenData(): string
    {
        $png = self::png();
        $at  = strpos($png, 'IDAT') + 4;

        return substr($png, 0, $at) . str_repeat("\x55", 8) . substr($png, $at + 8);
    }

    /** 8x8 blue lossy WebP in the extended format, with an EXIF chunk. */
    protected static function webpWithExif(): string
    {
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, imagecolorallocate($image, 0, 0, 255));
        $bitstream = substr(self::encoded($image, 'webp'), 12);
        $chunk     = fn (string $type, string $data) => $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
        $canvas    = substr(pack('V', 7), 0, 3) . substr(pack('V', 7), 0, 3);
        $body      = 'WEBP' . $chunk('VP8X', "\x08\0\0\0" . $canvas) . $bitstream . $chunk('EXIF', self::tiff(1, 'MM'));

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** The markers of a JPEG's header segments, up to and including start-of-scan. */
    protected static function jpegMarkers(string $jpeg): array
    {
        $markers = [];
        for ($at = 2; $at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF"; $at += 2 + unpack('n', $jpeg, $at + 2)[1]) {
            $markers[] = ord($jpeg[$at + 1]);
            if ($jpeg[$at + 1] === "\xDA") {
                break;
            }
        }

        return $markers;
    }

    protected static function pngChunks(string $png): array
    {
        $types = [];
        for ($at = 8; $at + 8 <= strlen($png); $at += 12 + unpack('N', $png, $at)[1]) {
            $types[] = substr($png, $at + 4, 4);
        }

        return $types;
    }

    protected static function riffChunks(string $webp): array
    {
        $types = [];
        for ($at = 12; $at + 8 <= strlen($webp); $at += 8 + $size + $size % 2) {
            $types[] = substr($webp, $at, 4);
            $size    = unpack('V', $webp, $at + 4)[1];
        }

        return $types;
    }

    /** @return array{int, int, string} width, height, MIME type */
    protected static function sizeOf(string $image): array
    {
        $size = getimagesizefromstring($image);

        return [$size[0], $size[1], $size['mime']];
    }

    protected static function colourAt(string $image, int $x, int $y): string
    {
        $rgb   = imagecolorat(imagecreatefromstring($image), $x, $y);
        $pixel = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        $named = ['red' => [255, 0, 0], 'green' => [0, 255, 0], 'blue' => [0, 0, 255], 'white' => [255, 255, 255]];

        $distance = fn (array $colour) => array_sum(array_map(fn ($a, $b) => ($a - $b) ** 2, $colour, $pixel));
        uasort($named, fn ($a, $b) => $distance($a) <=> $distance($b));

        return array_key_first($named);
    }
}
