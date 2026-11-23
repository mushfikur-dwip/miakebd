<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\File;

/**
 * Runs `sitemap:generate` into a throwaway directory and reads the result.
 *
 * sitemap.xml is a sitemap index: the page URLs live in the section files it
 * lists (sitemap-products.xml and so on), so a test that only read
 * sitemap.xml would see none of them. Never run the command without --path
 * in a test: the default is the real public/ folder, and its output would be
 * committed with the next release.
 */
trait ReadsSitemap
{
    protected const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    protected const IMAGE_NS = 'http://www.google.com/schemas/sitemap-image/1.1';

    /** A fresh directory with the sitemap written into it; removed after the test. */
    protected function generateSitemapInto(array $options = [], ?string $directory = null): string
    {
        if ($directory === null) {
            $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-sitemap-' . uniqid('', true);
            File::ensureDirectoryExists($directory);
            $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
        }

        $this->artisan('sitemap:generate', ['--path' => $directory] + $options)->assertExitCode(0);

        return $directory;
    }

    /** @return list<string> the section file names sitemap.xml lists, in order */
    protected function sitemapFiles(string $directory): array
    {
        $index = simplexml_load_string((string) file_get_contents($directory . '/sitemap.xml'));
        $this->assertNotFalse($index, 'sitemap.xml is not valid XML');
        $this->assertSame('sitemapindex', $index->getName(), 'sitemap.xml must be a sitemap index');

        $files = [];
        foreach ($index->children(self::SITEMAP_NS)->sitemap as $sitemap) {
            $files[] = basename((string) $sitemap->loc);
        }

        return $files;
    }

    /**
     * Every page URL across the section files.
     *
     * @return array<string, array{lastmod: ?string, images: list<string>, file: string}>
     */
    protected function sitemapEntries(string $directory): array
    {
        $entries = [];

        foreach ($this->sitemapFiles($directory) as $file) {
            $xml = simplexml_load_string((string) file_get_contents($directory . '/' . $file));
            $this->assertNotFalse($xml, $file . ' is not valid XML');
            $this->assertSame('urlset', $xml->getName(), $file . ' must be a urlset');

            foreach ($xml->children(self::SITEMAP_NS)->url as $url) {
                $images = [];
                foreach ($url->children(self::IMAGE_NS)->image as $image) {
                    $images[] = (string) $image->loc;
                }

                $loc = (string) $url->loc;
                $this->assertArrayNotHasKey($loc, $entries, $loc . ' is listed twice');
                $entries[$loc] = [
                    'lastmod' => (string) $url->lastmod ?: null,
                    'images'  => $images,
                    'file'    => $file,
                ];
            }
        }

        return $entries;
    }

    /** The index and every section file as one string, for "is it mentioned at all" checks. */
    protected function sitemapText(string $directory): string
    {
        $text = (string) file_get_contents($directory . '/sitemap.xml');

        foreach ($this->sitemapFiles($directory) as $file) {
            $text .= "\n" . file_get_contents($directory . '/' . $file);
        }

        return $text;
    }
}
