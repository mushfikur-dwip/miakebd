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
