<?php

namespace Tests\Unit;

use App\Support\ProductNameFacts;
use Tests\TestCase;

/**
 * The facts a product name states, and only those: brand, size, origin,
 * variant, audience, type and concerns.
 */
class ProductNameFactsTest extends TestCase
{
    public function test_size_origin_variant_audience_and_type_are_read_from_the_name(): void
    {
        $facts = ProductNameFacts::parse('Enchanteur Perfumed Body Lotion 250ml (Charming) Made in Malaysia', ['Enchanteur']);

        $this->assertSame('Enchanteur', $facts['brand']);
        $this->assertSame('250ml', $facts['size']);
        $this->assertSame('Malaysia', $facts['origin']);
        $this->assertSame('Charming', $facts['variant']);
        $this->assertNull($facts['audience']);
        $this->assertSame('body-lotion', $facts['type']);
        $this->assertSame([], $facts['concerns']);
        $this->assertSame('Enchanteur Perfumed Body Lotion 250ml (Charming)', $facts['clean_name']);
    }

    public function test_audience_is_only_what_the_name_states(): void
    {
        $facts = ProductNameFacts::parse('Cera Ve Foaming Cleanser for Normal to Oily Skin 236ml', ['CeraVe']);

        $this->assertSame('for Normal to Oily Skin', $facts['audience']);
        $this->assertSame('CeraVe', $facts['brand']);
        $this->assertSame(['oil-control'], $facts['concerns']);
        $this->assertNull(ProductNameFacts::parse('Boroline Antiseptic Ayurvedic Cream')['audience']);
    }

    public function test_sizes_in_many_spellings_normalise(): void
    {
        $this->assertSame('50gm', ProductNameFacts::parse('Lavino Moisturizer 50 gm')['size']);
        $this->assertSame('70 pieces', ProductNameFacts::parse('Centella Calming Pad 70 pieces')['size']);
        $this->assertSame('2x50ml', ProductNameFacts::parse('Travel Duo 2x50ml')['size']);
        $this->assertSame('0.3kg', ProductNameFacts::parse('Body Lotion 0.3kg')['size']);
        $this->assertSame('120ml', ProductNameFacts::parse('Royal Mirage Eau de Cologne Spray 120 ml')['size']);
        $this->assertNull(ProductNameFacts::parse('Fresh White Tissue')['size']);
    }

    public function test_a_parenthesised_size_is_a_size_not_a_variant(): void
    {
        $facts = ProductNameFacts::parse('Care:Nel Dr. skin Cicavita B5 Cleanser (150ml)');

        $this->assertSame('150ml', $facts['size']);
        $this->assertNull($facts['variant']);
    }

    public function test_the_clean_name_drops_the_origin_tail_and_glued_trailing_junk(): void
    {
        $this->assertSame('earing jumka premium', ProductNameFacts::parse('earing jumka premium0')['clean_name']);
        $this->assertSame('Baby Powder Puff Box', ProductNameFacts::parse('Baby Powder Puff Box Made in Malaysia')['clean_name']);
        $this->assertSame('Malaysia', ProductNameFacts::parse('Baby Powder Puff Box Made in Malaysia')['origin']);
    }

    public function test_control_characters_and_bengali_do_not_break_parsing(): void
    {
        $facts = ProductNameFacts::parse("\x1DSkin Care ক্রিম 50g");

        $this->assertSame('50g', $facts['size']);
        $this->assertStringNotContainsString("\x1D", $facts['clean_name']);
        $this->assertStringContainsString('ক্রিম', $facts['clean_name']);
    }
}
