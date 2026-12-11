<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The web root rewrites everything into /public/, so /public/product/x
 * answered 200 and mirrored the whole shop at a second address. It now 301s
 * to the real one. See App\Http\Middleware\RedirectPublicPrefix.
 */
class PublicPrefixRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
    }

    /** As the live host calls PHP: the rewrite target is /public/index.php. */
    private function behindTheRewrite(string $uri): \Illuminate\Testing\TestResponse
    {
        return $this->call('GET', $uri, [], [], [], [
            'SCRIPT_NAME'     => '/public/index.php',
            'SCRIPT_FILENAME' => '/home/suglow/public_html/public/index.php',
            'PHP_SELF'        => '/public/index.php',
        ]);
    }

    public function test_a_public_url_redirects_to_the_real_one(): void
    {
        $this->get('/public/product/dove-micellar-shampoo-330ml')
            ->assertStatus(301)
            ->assertRedirect('https://suglow.com/product/dove-micellar-shampoo-330ml');
    }

    public function test_it_also_redirects_when_the_host_hides_the_prefix_from_laravel(): void
    {
        $this->behindTheRewrite('/public/product-category/skin-care')
            ->assertStatus(301)
            ->assertRedirect('https://suglow.com/product-category/skin-care');
    }

    public function test_the_query_string_survives(): void
    {
        $this->get('/public/product?brand=5&sort=price_low_to_high')
            ->assertStatus(301)
            ->assertRedirect('https://suglow.com/product?brand=5&sort=price_low_to_high');
    }

    public function test_a_doubled_prefix_still_takes_one_hop(): void
    {
        $this->get('/public/public/offers')
            ->assertStatus(301)
            ->assertRedirect('https://suglow.com/offers');
    }

    public function test_bare_public_lands_on_the_homepage(): void
    {
        $this->get('/public')->assertStatus(301)->assertRedirect('https://suglow.com/');
    }

    public function test_a_real_page_is_left_alone(): void
    {
        Product::create([
            'name' => 'Cleanser', 'slug' => 'cleanser', 'sku' => 'SKU1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 800, 'selling_price' => 1220, 'variation_price' => 1220,
        ]);

        $this->get('/product/cleanser')->assertOk();
        $this->behindTheRewrite('/product/cleanser')->assertOk();
    }

    public function test_a_path_that_merely_starts_with_the_word_is_left_alone(): void
    {
        $this->get('/publications')->assertNotFound();
    }
}
