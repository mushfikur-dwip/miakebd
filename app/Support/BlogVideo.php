<?php

namespace App\Support;

/**
 * Blog videos are links, never admin-supplied iframe HTML. This parser does
 * not fetch links: both the public API and crawler HTML use the same safe,
 * deterministic player addresses without contacting a social network.
 */
class BlogVideo
{
    public static function normalize(array $video): ?array
    {
        $source = self::source($video['url'] ?? null);
        if ($source === null) {
            return null;
        }

        $ratio = self::aspectRatio($video['aspect_ratio'] ?? 'auto');
        if ($ratio === null) {
            return null;
        }

        $thumbnail = is_string($video['thumbnail_url'] ?? null) ? trim($video['thumbnail_url']) : '';
        if (!self::isPublicImageUrl($thumbnail)) {
            $thumbnail = $source['thumbnail_url'];
        }

        return [
            'url' => $source['url'],
            'provider' => $source['provider'],
            'embed_url' => $source['embed_url'],
            'aspect_ratio' => $ratio === 'auto' ? $source['aspect_ratio'] : $ratio,
            'title' => self::plainText($video['title'] ?? '', 190),
            'description' => self::plainText($video['description'] ?? '', 1000),
            'thumbnail_url' => $thumbnail,
            'upload_date' => self::date($video['upload_date'] ?? null),
            'transcript' => self::plainText($video['transcript'] ?? '', 20000),
        ];
    }

    public static function normalizeList(mixed $videos): array
    {
        if (!is_array($videos)) {
            return [];
        }

        $result = [];
        foreach (array_slice($videos, 0, 10) as $video) {
            if (is_array($video) && ($normalized = self::normalize($video)) !== null) {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    /** Store editable fields only; automatic orientation remains automatic. */
    public static function forStorage(array $video): array
    {
        $normalized = self::normalize($video);
        if ($normalized === null) {
            return [];
        }

        unset($normalized['provider'], $normalized['embed_url']);
        $normalized['aspect_ratio'] = self::aspectRatio($video['aspect_ratio'] ?? 'auto') ?? 'auto';
        // A derived YouTube thumbnail is a public fallback, not a manual edit.
        $normalized['thumbnail_url'] = trim((string) ($video['thumbnail_url'] ?? ''));

        return $normalized;
    }

    public static function aspectRatio(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 'auto') {
            return 'auto';
        }
        if (!is_string($value) || !preg_match('/^(\d{1,5})\s*:\s*(\d{1,5})$/D', trim($value), $matches)) {
            return null;
        }

        $width = (float) $matches[1];
        $height = (float) $matches[2];
        if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000 || $width / $height < 0.1 || $width / $height > 10) {
            return null;
        }

        return self::number($width) . ':' . self::number($height);
    }

    public static function isPublicImageUrl(mixed $value): bool
    {
        $parts = self::httpsUrl($value);
        if ($parts === null) {
            return false;
        }

        $host = strtolower($parts['host']);
        // A thumbnail is loaded by readers and crawlers. Do not point their
        // browsers at a local address, even though this app never fetches it.
        return !filter_var($host, FILTER_VALIDATE_IP)
            && (bool) preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)
            && !preg_match('/\.(?:localhost|local|internal|test|invalid|example)$/D', $host);
    }

    private static function source(mixed $url, int $depth = 0): ?array
    {
        $parts = self::httpsUrl($url);
        if ($parts === null) {
            return null;
        }

        $host = strtolower($parts['host']);
        $path = rtrim($parts['path'] ?? '/', '/');
        parse_str($parts['query'] ?? '', $query);
        $youtubeHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'];
        $youtubePlayers = ['youtube-nocookie.com', 'www.youtube-nocookie.com'];

        if (in_array($host, [...$youtubeHosts, ...$youtubePlayers, 'youtu.be', 'www.youtu.be'], true)) {
            $id = null;
            $short = false;
            if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
                $id = substr($path, 1);
            } elseif ($path === '/watch' && in_array($host, $youtubeHosts, true)) {
                $id = $query['v'] ?? null;
            } elseif (preg_match('~^/(shorts|live|embed)/([A-Za-z0-9_-]{11})$~D', $path, $matches)) {
                if (in_array($host, $youtubePlayers, true) && $matches[1] !== 'embed') {
                    return null;
                }
                $id = $matches[2];
                $short = $matches[1] === 'shorts';
            }
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) {
                return null;
            }

            return [
                'url' => $short ? 'https://www.youtube.com/shorts/' . $id : 'https://www.youtube.com/watch?v=' . $id,
                'provider' => 'youtube',
                'embed_url' => 'https://www.youtube-nocookie.com/embed/' . $id,
                'aspect_ratio' => $short ? '9:16' : '16:9',
                'thumbnail_url' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
            ];
        }

        if (in_array($host, ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'web.facebook.com', 'mbasic.facebook.com'], true)) {
            if (preg_match('~^/(?:v\d+(?:\.\d+)?/)?plugins/video\.php$~D', $path)) {
                if ($depth > 0 || !is_string($query['href'] ?? null)) {
                    return null;
                }
                $nested = self::source($query['href'], $depth + 1);

                return ($nested['provider'] ?? null) === 'facebook' ? $nested : null;
            }

            $id = null;
            $portrait = false;
            if (preg_match('~^/reels?/(\d{5,30})$~D', $path, $matches)) {
                $id = $matches[1];
                $portrait = true;
            } elseif (preg_match('~^/[A-Za-z0-9._-]+/videos/(?:[A-Za-z0-9._-]+/)?(\d{5,30})$~D', $path, $matches)) {
                $id = $matches[1];
            } elseif (in_array($path, ['/watch', '/video.php'], true)) {
                $id = $query['v'] ?? null;
            }
            if (!is_string($id) || !preg_match('/^\d{5,30}$/D', $id)) {
                return null;
            }

            $canonical = $portrait ? 'https://www.facebook.com/reel/' . $id . '/' : 'https://www.facebook.com/watch/?v=' . $id;

            return [
                'url' => $canonical,
                'provider' => 'facebook',
                'embed_url' => 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode($canonical) . '&show_text=false',
                'aspect_ratio' => $portrait ? '9:16' : '16:9',
                'thumbnail_url' => '',
            ];
        }

        if (in_array($host, ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'], true)) {
            $id = null;
            $canonical = null;
            if (preg_match('~^/@([A-Za-z0-9._]{1,32})/video/(\d{10,25})$~D', $path, $matches)) {
                $id = $matches[2];
                $canonical = 'https://www.tiktok.com/@' . $matches[1] . '/video/' . $id;
            } elseif (preg_match('~^/(?:player/v1|embed/v2)/(\d{10,25})$~D', $path, $matches)) {
                $id = $matches[1];
            }
            if ($id === null) {
                return null;
            }

            return [
                'url' => $canonical ?? 'https://www.tiktok.com/player/v1/' . $id,
                'provider' => 'tiktok',
                'embed_url' => 'https://www.tiktok.com/player/v1/' . $id . '?autoplay=0&loop=0&rel=0',
                'aspect_ratio' => '9:16',
                'thumbnail_url' => '',
            ];
        }

        return null;
    }

    private static function httpsUrl(mixed $value): ?array
    {
        if (!is_string($value)) {
            return null;
        }
        $url = trim($value);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f<>\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        return $parts;
    }

    private static function plainText(mixed $value, int $limit): string
    {
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, $limit) : '';
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches) || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return '';
        }

        return $value;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}
