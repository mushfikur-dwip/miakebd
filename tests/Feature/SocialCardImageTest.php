<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Shared product links are the shop's main acquisition channel, and at
 * 405x405 WhatsApp and Messenger draw the small square thumbnail instead of
 * the wide card. The `social` conversion is 1200x630 - but only pages whose
 * photo really has that file use it, so nothing breaks before the
 * regeneration run on the server.
 */
class SocialCardImageTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Storage::fake('public');
    }

    private function product(): Product
    {
        $n = ++$this->sequence;

        $product = Product::create([
            'name' => 'Cleanser ' . $n, 'slug' => 'cleanser-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 800, 'selling_price' => 1220, 'variation_price' => 1220,
        ]);
        $product->addMedia(UploadedFile::fake()->image('photo.jpg', 900, 900))->toMediaCollection('product');

        return $product->refresh();
    }

    /** @return array<string,string> the og:* tags of the page */
    private function og(Product $product): array
    {
        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();
        preg_match_all('/<meta property="(og:[^"]+)" content="([^"]*)"/', $html, $matches);

        return array_combine($matches[1], $matches[2]);
    }

    public function test_the_wide_card_is_shared_when_its_file_exists(): void
    {
        $og = $this->og($this->product());

        $this->assertStringContainsString('-social.jpg', $og['og:image']);
        $this->assertSame('1200', $og['og:image:width']);
        $this->assertSame('630', $og['og:image:height']);
    }

    public function test_a_photo_whose_card_was_never_generated_keeps_todays_image(): void
    {
        $product = $this->product();
        // Exactly the state of the 501 photos already on the server: the
        // conversion is registered but was never generated for them.
        $media = $product->getFirstMedia('product');
        $media->forceFill(['generated_conversions' => ['thumb' => true, 'cover' => true, 'preview' => true]])->save();

        $og = $this->og($product->fresh());

        $this->assertStringNotContainsString('-social', $og['og:image']);
        $this->assertStringContainsString('-cover', $og['og:image']);
    }
}
