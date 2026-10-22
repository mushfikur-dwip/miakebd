<?php

namespace App\Support;

use App\Models\ThemeSetting;
use Throwable;

/**
 * The shop logo as a data: URI for the PDF reports.
 *
 * The reports used to fetch their own logo over HTTP - from the site's own
 * public URL, with TLS verification switched off - to get its bytes. The
 * file is on this disk; read it from there. No request leaves the server,
 * nothing depends on the CDN answering, and a URL that was ever pointed
 * elsewhere could not make the server fetch it.
 */
class ThemeLogoDataUri
{
    public static function get(): string
    {
        try {
            $media = ThemeSetting::where(['key' => 'theme_logo'])->first()?->getFirstMedia('theme-logo');
            $path  = $media?->getPath();

            if ($path && is_file($path)) {
                return self::uri($path, (string) ($media->mime_type ?: ''));
            }
        } catch (Throwable) {
            // Fall through to the install's own logo.
        }

        $fallback = public_path('images/required/theme-logo.png');

        return is_file($fallback) ? self::uri($fallback, 'image/png') : '';
    }

    private static function uri(string $path, string $mime): string
    {
        if ($mime === '' || !str_starts_with($mime, 'image/')) {
            $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp'        => 'image/webp',
                'gif'         => 'image/gif',
                default       => 'image/png',
            };
        }

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path));
    }
}
