<?php

namespace App\Support;

/**
 * Preload/modulepreload hints for the built Vite entry, read from
 * public/build/manifest.json at render time.
 *
 * WHY: hashed asset names change every build, so the links cannot be
 * hardcoded in master.blade.php. The @vite directive only tags the entry
 * itself; the browser then discovers the entry's static imports (the vendor
 * chunk) one request later. modulepreload removes that waterfall round-trip
 * on a cold first visit.
 *
 * SAFE: a missing or unreadable manifest (e.g. before the first build)
 * yields an empty list and the page renders exactly as before. Resolved once
 * per request and cached in a static.
 */
class ViteAssets
{
    private const ENTRY = 'resources/js/app.js';

    /**
     * @return array<int,array{type:string,href:string}>
     */
    public static function preloads(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = [];

        try {
            $manifestPath = public_path('build/manifest.json');

            if (!is_file($manifestPath)) {
                return $cache;
            }

            $manifest = json_decode((string) file_get_contents($manifestPath), true);

            if (!is_array($manifest)) {
                return $cache;
            }

            $entry = $manifest[self::ENTRY] ?? null;

            if (!is_array($entry)) {
                return $cache;
            }

            foreach ((array) ($entry['css'] ?? []) as $css) {
                if (is_string($css) && $css !== '') {
                    $cache[] = ['type' => 'style', 'href' => asset('build/' . ltrim($css, '/'))];
                }
            }

            // The entry's static imports first (vendor chunk etc.), then the
            // entry itself.
            $scripts = [];

            foreach ((array) ($entry['imports'] ?? []) as $import) {
                $file = $manifest[$import]['file'] ?? null;

                if (is_string($file) && $file !== '') {
                    $scripts[] = $file;
                }
            }

            if (!empty($entry['file']) && is_string($entry['file'])) {
                $scripts[] = $entry['file'];
            }

            foreach (array_unique($scripts) as $script) {
                $cache[] = ['type' => 'script', 'href' => asset('build/' . ltrim($script, '/'))];
            }
        } catch (\Throwable $e) {
            $cache = [];
        }

        return $cache;
    }

    /**
     * modulepreload URLs for a lazily loaded page component: its own chunk and
     * every chunk it imports that the entry does not already load.
     *
     * WHY: the router fetches a page's chunk only once the bundle has run, so
     * on a 4G phone the product page waited for one more download after
     * everything else. Named in the HTML it travels with the bundle. Measured
     * (2026-10-21, slow-4G phone): worth it on the product page only together
     * with the product's answer inlined in the page (RootController); on the
     * brand/category listing it bought no earlier paint, so it is not used there.
     *
     * Empty when the manifest or the component is missing, so a page renders
     * exactly as it did without it.
     *
     * @return array<int,string>
     */
    public static function chunkPreloads(string $source): array
    {
        try {
            // `npm run dev`: pages load from the dev server, not the build.
            if (is_file(public_path('hot'))) {
                return [];
            }

            $manifest = self::manifest();

            if (!isset($manifest[$source]['file'], $manifest[self::ENTRY])) {
                return [];
            }

            $loaded = self::graph($manifest, self::ENTRY);
            $files  = [];

            foreach (self::graph($manifest, $source) as $key) {
                if (!in_array($key, $loaded, true) && is_string($manifest[$key]['file'] ?? null)) {
                    $files[] = asset('build/' . ltrim($manifest[$key]['file'], '/'));
                }
            }

            return $files;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** A chunk and everything it statically imports, itself first. */
    private static function graph(array $manifest, string $key): array
    {
        $seen  = [];
        $queue = [$key];

        while ($queue) {
            $current = array_shift($queue);

            if (in_array($current, $seen, true) || !isset($manifest[$current])) {
                continue;
            }

            $seen[] = $current;

            foreach ((array) ($manifest[$current]['imports'] ?? []) as $import) {
                $queue[] = $import;
            }
        }

        return $seen;
    }

    private static function manifest(): array
    {
        static $manifest = null;

        if ($manifest === null) {
            $path     = public_path('build/manifest.json');
            $manifest = is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
        }

        return $manifest;
    }
}
