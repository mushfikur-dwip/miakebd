<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * GET /storage/{path} serves the uploads itself (the symlink cannot be used on
 * this host - see App\Support\PublicStorageFile).
 *
 * The route is declared ->where('path', '.*') and Laravel matches it against
 * the decoded path, so the bound value could hold any byte. A NUL byte reached
 * realpath(), where PHP 8 raises a ValueError nothing turns into a 404, so a
 * scanner got a 500 and a logged stack trace instead of "not found".
 */
class PublicStorageFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('app/public/zz-public-storage-test');
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_path_with_a_nul_byte_is_not_found(): void
    {
        $this->get('/storage/' . rawurlencode("a\0.png"))->assertNotFound();
    }

    public function test_an_absurdly_long_path_is_not_found(): void
    {
        $this->get('/storage/' . str_repeat('a', 2000) . '.png')->assertNotFound();
    }

    public function test_a_real_upload_is_still_served_and_cached_for_a_year(): void
    {
        File::put($this->directory . '/pixel.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='
        ));

        $response = $this->get('/storage/zz-public-storage-test/pixel.png');

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));

        // Directive by directive, not as one string: Symfony rebuilds
        // Cache-Control in alphabetical order as soon as anything touches it,
        // so pinning the written order made this pass or fail on which tests
        // ran before it.
        $headers = $response->headers;
        $this->assertTrue($headers->hasCacheControlDirective('public'));
        $this->assertTrue($headers->hasCacheControlDirective('immutable'));
        $this->assertSame('31536000', $headers->getCacheControlDirective('max-age'));
        $this->assertFalse($headers->hasCacheControlDirective('no-store'), 'uploads must stay cacheable');
    }
}
