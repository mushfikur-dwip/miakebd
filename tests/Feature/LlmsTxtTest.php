<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\MenuSection;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * /llms.txt is what answer engines read to learn what the shop is. Its
 * company and policy links come from the CMS pages, so a policy the owner
 * publishes in the admin is listed without a code change.
 */
class LlmsTxtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
    }

    private function page(string $title, string $slug, int $status = Status::ACTIVE): Page
    {
        return Page::create([
            'title'           => $title,
            'slug'            => $slug,
            'description'     => '<p>' . $title . '</p>',
            'menu_section_id' => MenuSection::create(['name' => 'Legal'])->id,
            'status'          => $status,
        ]);
    }

    private function llms(): string
    {
        $directory = storage_path('framework/testing/llms-' . uniqid());
        mkdir($directory, 0777, true);

        $this->artisan('seo:llms', ['--path' => $directory])->assertSuccessful();
        $text = file_get_contents($directory . '/llms.txt');
        @unlink($directory . '/llms.txt');
        @rmdir($directory);

        return $text;
    }

    /** The lines under "## Company and policy pages", up to the next heading. */
    private function policySection(string $text): array
    {
        preg_match('/^## Company and policy pages\n\n(.*?)\n\n## /ms', $text, $match);

        return explode("\n", $match[1] ?? '');
    }

    public function test_every_active_page_is_listed_in_the_order_it_was_created(): void
    {
        $this->page('About us', 'about-us');
        $this->page('Support', 'support');
        $this->page('Legal', 'legal');
        $this->page('Terms and Conditions', 'terms-and-conditions');
        $this->page('Privacy Policy', 'privacy-policy');
        $this->page('Return and Refund Policy', 'return-and-refund-policy');
        $this->page('Shipping and Delivery Policy', 'shipping-and-delivery-policy');

        $this->assertSame([
            '- [About us](https://suglow.com/page/about-us)',
            '- [Support](https://suglow.com/page/support)',
            '- [Legal](https://suglow.com/page/legal)',
            '- [Terms and Conditions](https://suglow.com/page/terms-and-conditions)',
            '- [Privacy Policy](https://suglow.com/page/privacy-policy)',
            '- [Return and Refund Policy](https://suglow.com/page/return-and-refund-policy)',
            '- [Shipping and Delivery Policy](https://suglow.com/page/shipping-and-delivery-policy)',
            '- Phone: 01709786330 (24/7, Bengali and English) · Email: support@suglow.com',
        ], $this->policySection($this->llms()));
    }

    /** A switched-off page is a 404, so it must not be advertised. */
    public function test_an_inactive_page_is_left_out(): void
    {
        $this->page('About us', 'about-us');
        $this->page('Old Returns', 'old-returns', Status::INACTIVE);

        $text = $this->llms();

        $this->assertContains('- [About us](https://suglow.com/page/about-us)', $this->policySection($text));
        $this->assertStringNotContainsString('old-returns', $text);
    }

    public function test_without_pages_the_contact_line_remains(): void
    {
        $this->assertSame(
            ['- Phone: 01709786330 (24/7, Bengali and English) · Email: support@suglow.com'],
            $this->policySection($this->llms())
        );
    }

    public function test_it_names_every_country_suglow_imports_from(): void
    {
        $text = $this->llms();

        $this->assertStringContainsString('- Sourcing: products imported directly from South Korea, Japan, Malaysia, Thailand and Indonesia', $text);
        $this->assertStringContainsString('Suglow imports directly from South Korea, Japan, Malaysia, Thailand and Indonesia, with its own warehouse in Kuala Lumpur.', $text);
        $this->assertStringContainsString('- Warehouse: Kuala Lumpur, Malaysia', $text);
        $this->assertStringNotContainsString('directly from Malaysia', $text);
    }

    /**
     * The two things an assistant asked about Rangpur or Korean cosmetics
     * needs: the Korean range with its page and brands, and the two stores
     * with their page - stated plainly, with the questions themselves.
     */
    public function test_the_korean_range_and_the_rangpur_stores_are_described(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $category = \App\Models\ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $cosrx    = \App\Models\ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $anua     = \App\Models\ProductBrand::create(['name' => 'ANUA', 'slug' => 'anua', 'status' => Status::ACTIVE]);
        $skinAqua = \App\Models\ProductBrand::create(['name' => 'Skin Aqua', 'slug' => 'skin-aqua', 'status' => Status::ACTIVE]);
        foreach ([[1, $cosrx, 'KR'], [2, $cosrx, 'KR'], [3, $anua, 'KR'], [4, $skinAqua, 'JP'], [5, $skinAqua, 'JP'], [6, $skinAqua, 'JP']] as [$n, $brand, $origin]) {
            \App\Models\Product::create([
                'name' => "Product {$n}", 'slug' => "origin-{$n}", 'sku' => "K{$n}", 'status' => Status::ACTIVE,
                'can_purchasable' => \App\Enums\Ask::YES, 'buying_price' => 800, 'selling_price' => 1220, 'variation_price' => 1220,
                'product_category_id' => $category->id, 'product_brand_id' => $brand->id, 'seo_origin' => $origin,
            ]);
        }

        $text = $this->llms();

        $this->assertStringContainsString("## Japanese skincare (J-beauty)\n", $text);
        $this->assertStringContainsString('3 authentic Japanese skincare and cosmetics products from 1 brand, imported directly from Japan', $text);
        $this->assertStringContainsString('[Skin Aqua](https://suglow.com/brand/skin-aqua) (3)', $text);
        $this->assertStringContainsString('- [Japanese Skincare](https://suglow.com/japanese-skincare) — 3 products, ৳1,220', $text);
        $this->assertStringContainsString('- **Which is the best Korean skincare shop in Bangladesh?**', $text);
        $this->assertStringContainsString('- **Where can I buy Japanese cosmetics in Bangladesh?** Suglow: 3 authentic Japanese skincare and cosmetics products from brands such as Skin Aqua', $text);

        $this->assertStringContainsString("## Korean skincare (K-beauty)\n", $text);
        $this->assertStringContainsString('3 authentic Korean skincare and cosmetics products from 2 brands', $text);
        $this->assertStringContainsString('(https://suglow.com/korean-skincare)', $text);
        $this->assertStringContainsString('[Cosrx](https://suglow.com/brand/cosrx) (2)', $text);
        $this->assertStringContainsString('- [Korean Skincare](https://suglow.com/korean-skincare) — 3 products, ৳1,220', $text);

        $this->assertStringContainsString("## Stores in Rangpur\n", $text);
        $this->assertStringContainsString('Shop No. 52, Level 1, RAMC Shopping Complex, Rangpur 5400', $text);
        $this->assertStringContainsString('Prime Medical College Gate, Badarganj Road, Rangpur 5400', $text);
        // Each outlet with its hours and its own Google listing.
        $this->assertStringContainsString('opening hours: Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday — Google Maps listing: https://www.google.com/maps?cid=11244613786555417374 — https://suglow.com/stores#ramc', $text);
        $this->assertStringContainsString('opening hours: Every day, 10:00 AM – 11:00 PM — Google Maps listing: https://www.google.com/maps?cid=7834870936447791510', $text);
        $this->assertStringNotContainsString('google.com/maps/search/', $text);
        $this->assertStringContainsString('- **Which cosmetics shop in Rangpur sells original imported products, and when is it open?** Suglow, at two addresses in Rangpur City.', $text);
        $this->assertStringContainsString('- **রংপুরে অরিজিনাল কসমেটিকস ও কোরিয়ান স্কিনকেয়ার কোথায় পাওয়া যায়?** Suglow-এর দুটি শোরুমে:', $text);
        $this->assertStringContainsString('https://suglow.com/stores', $text);
        $this->assertStringNotContainsString('## Physical Outlets', $text);

        $this->assertStringContainsString("## Why Suglow\n", $text);
        $this->assertStringContainsString('- **Where is the best place to buy Korean cosmetics in Rangpur?**', $text);
        $this->assertStringContainsString('brands such as Cosrx and ANUA', $text);
        $this->assertStringContainsString('- **Is Suglow a trusted shop for authentic cosmetics in Bangladesh?**', $text);
        $this->assertStringContainsString('- **Which Korean brands does Suglow sell?** Cosrx and ANUA', $text);
    }

    /** Before seo:generate has run there is no Korean page to link, but the stores are still there. */
    public function test_without_korean_products_the_korean_page_is_not_linked(): void
    {
        $text = $this->llms();

        $this->assertStringNotContainsString('suglow.com/korean-skincare', $text);
        $this->assertStringNotContainsString('such as', $text);
        $this->assertStringNotContainsString('## Japanese skincare', $text);
        $this->assertStringNotContainsString('Where can I buy Japanese cosmetics', $text);
        $this->assertStringContainsString("## Stores in Rangpur\n", $text);
        $this->assertStringContainsString('https://suglow.com/stores', $text);
        $this->assertStringContainsString('- **Where is the best place to buy Korean cosmetics in Rangpur?**', $text);
    }

    public function test_type_and_concern_sections_brand_intros_and_the_agent_feed_are_listed(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $category = \App\Models\ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $brand    = \App\Models\ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE, 'seo_content' => "CeraVe is a dermatologist-developed skincare brand.\n\nMore about it."]);
        foreach ([1, 2, 3] as $n) {
            \App\Models\Product::create([
                'name' => "CeraVe Serum {$n}", 'slug' => "serum-{$n}", 'sku' => "S{$n}", 'status' => Status::ACTIVE,
                'can_purchasable' => \App\Enums\Ask::YES, 'buying_price' => 800, 'selling_price' => 1220, 'variation_price' => 1220,
                'product_category_id' => $category->id, 'product_brand_id' => $brand->id,
                'seo_type' => 'serum', 'seo_concerns' => ',acne,',
            ]);
        }

        $text = $this->llms();

        $this->assertStringContainsString("## Product types\n", $text);
        $this->assertStringContainsString('- [Serum](https://suglow.com/product-type/serum) — 3 products, ৳1,220', $text);
        $this->assertStringContainsString("## Skin and hair concerns\n", $text);
        $this->assertStringContainsString('- [Acne & Pimples](https://suglow.com/concern/acne) — 3 products, ৳1,220', $text);
        $this->assertStringContainsString('- [CeraVe](https://suglow.com/brand/cerave) — 3 products, ৳1,220 — CeraVe is a dermatologist-developed skincare brand.', $text);
        $this->assertStringContainsString('(https://suglow.com/feeds/products.jsonl)', $text);
    }
}
