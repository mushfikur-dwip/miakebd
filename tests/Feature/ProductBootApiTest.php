<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A product page carries the product's API answer and the page's own chunk,
 * so a phone can draw the gallery without two more round trips after the
 * bundle (see RootController::productBootApi, ViteAssets::chunkPreloads and
 * resources/js/services/bootApi.js).
 *
 * The rules that matter: the inlined answer is exactly what the API would
 * have said for that URL, and it can never end the <script> it sits in.
 */
class ProductBootApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'frontend/product/show/toner?slug=toner&review_limit=3';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function product(array $overrides = []): Product
    {
        $product = Product::create($overrides + [
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');

        return $product;
    }

    private function bootApi(string $html): ?array
    {
        if (!preg_match('#<script>window\.__BOOT_API__ = (.*?);</script>#s', $html, $match)) {
            return null;
        }

        return json_decode($match[1], true);
    }

    private function manifest(): array
    {
        $path = public_path('build/manifest.json');

        if (!is_file($path) || is_file(public_path('hot'))) {
            $this->markTestSkipped('Needs a production build (npm run build) and no dev server.');
        }

        return json_decode((string) file_get_contents($path), true);
    }

    public function test_the_product_page_inlines_exactly_what_the_api_answers_for_that_url(): void
    {
        $this->product();

        $boot = $this->bootApi($this->get('/product/toner')->assertOk()->getContent());

        CachePublicResponse::flush();
        $api = $this->getJson('/api/' . self::KEY)->assertOk()->json();

        $this->assertNotNull($boot);
        $this->assertSame('en', $boot['locale']);
        $this->assertSame([self::KEY], array_keys($boot['responses']));
        $this->assertEquals($api, $boot['responses'][self::KEY]);
        $this->assertSame('toner', $boot['responses'][self::KEY]['data']['slug']);
        // Rendered with no login: never anyone's wishlist.
        $this->assertFalse($boot['responses'][self::KEY]['data']['wishlist']);
    }

    public function test_the_inlined_product_cannot_close_its_script_tag(): void
    {
        $name = 'Toner</script><script>alert(1)</script>';
        $this->product(['name' => $name]);

        $html = $this->get('/product/toner')->assertOk()->getContent();
        $boot = $this->bootApi($html);

        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
        // Still the product's real name once the browser has parsed it.
        $this->assertSame($name, $boot['responses'][self::KEY]['data']['name']);
    }

    public function test_only_the_product_page_carries_an_api_answer(): void
    {
        $this->product();

        $this->assertNull($this->bootApi($this->get('/')->assertOk()->getContent()));
        $this->assertNull($this->bootApi($this->get('/brands')->assertOk()->getContent()));
    }

    public function test_the_product_page_preloads_its_own_chunk_and_nothing_the_bundle_already_loads(): void
    {
        $manifest = $this->manifest();
        $this->product();

        $html  = $this->get('/product/toner')->assertOk()->getContent();
        $chunk = $manifest['resources/js/components/frontend/product/ProductDetailsComponent.vue']['file'];

        $this->assertStringContainsString('<link rel="modulepreload" href="' . asset('build/' . $chunk) . '">', $html);

        // The bundle's own files are @vite's to name; not a second time here.
        preg_match_all('#<link rel="modulepreload" href="([^"]+)">#', $html, $extra);
        $entryFiles = [$manifest['resources/js/app.js']['file']];
        foreach ($manifest['resources/js/app.js']['imports'] ?? [] as $import) {
            $entryFiles[] = $manifest[$import]['file'];
        }
        foreach ($entryFiles as $file) {
            $this->assertNotContains(asset('build/' . $file), $extra[1]);
        }
    }

    public function test_other_pages_preload_no_page_chunk(): void
    {
        $this->manifest();
        $this->product();

        $this->assertDoesNotMatchRegularExpression('#<link rel="modulepreload" href="[^"]+">#', $this->get('/')->assertOk()->getContent());
    }
}
