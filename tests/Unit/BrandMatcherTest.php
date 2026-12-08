<?php

namespace Tests\Unit;

use App\Support\BrandMatcher;
use Tests\TestCase;

/**
 * Finding the brand inside a product name: shared by the brand backfill
 * command and the generated SEO text, so both attach the same brand.
 */
class BrandMatcherTest extends TestCase
{
    public function test_aliases_and_punctuation_resolve_to_one_canonical_brand(): void
    {
        $candidates = BrandMatcher::candidates(['CeraVe', 'Dot & Key', "Pond's"]);

        $this->assertSame('CeraVe', BrandMatcher::match('Cera Ve Developed with Dermatologists Foaming Cleanser', $candidates));
        $this->assertSame('Dot & Key', BrandMatcher::match('Dot and Key Watermelon Cooling Gel Face Wash', $candidates));
        $this->assertSame("Pond's", BrandMatcher::match("POND'S Super Light Gel 25ml", $candidates));
        $this->assertSame('Beauty of Joseon', BrandMatcher::match('beauty of joseon relief sun aqua fresh rice', BrandMatcher::candidates([])));
        $this->assertNull(BrandMatcher::match('earing jumka premium0', $candidates));
    }

    public function test_longest_brand_wins(): void
    {
        $candidates = BrandMatcher::candidates(['Nivea', 'Nivea Men', 'Garnier', 'Garnier Men']);

        $this->assertSame('Nivea Men', BrandMatcher::match('Nivea Men Dark Spot Reduction Face Wash 100ml', $candidates));
        $this->assertSame('Garnier Men', BrandMatcher::match('Garnier Men Oil Clear Face Wash', $candidates));
        $this->assertSame('Nivea', BrandMatcher::match('Nivea Soft Light Moisturising Cream 200ml', $candidates));
    }

    public function test_known_brands_match_anywhere_but_common_word_brands_only_at_the_start(): void
    {
        $candidates = BrandMatcher::candidates([]);

        $this->assertSame('Sheglam', BrandMatcher::match('Insta Ready Soft Oil Control Loose Powder by Sheglam', $candidates));
        // "Clear" and "Simple" are brands, but also ordinary words: they count
        // only when the name starts with them.
        $this->assertNull(BrandMatcher::match('Oil Clear Face Wash 100ml', $candidates));
        $this->assertSame('Clear', BrandMatcher::match('Clear Anti Dandruff Shampoo 180ml', $candidates));
        $this->assertSame('Simple', BrandMatcher::match('Simple Kind to Skin Refreshing Facial Wash', $candidates));
    }

    public function test_the_existing_name_spelling_is_returned_not_the_alias(): void
    {
        $candidates = BrandMatcher::candidates(['Cera Ve']);   // the shop's own (odd) spelling wins over the alias map

        $this->assertSame('Cera Ve', BrandMatcher::match('CeraVe Hydrating Cleanser', $candidates));
    }

    public function test_normalise_strips_apostrophes_case_and_punctuation(): void
    {
        $this->assertSame('ponds', BrandMatcher::normalise("POND'S"));
        $this->assertSame('care nel', BrandMatcher::normalise('Care:Nel'));
        $this->assertSame('dot & key', BrandMatcher::normalise('Dot & Key'));
    }
}
