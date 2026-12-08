<?php

namespace Tests\Unit;

use App\Support\ProductTypes;
use Tests\TestCase;

/**
 * The registry that turns a product name into a type ("serum") and concerns
 * ("acne"): one source for the generator, the landing pages and the facts.
 */
class ProductTypesTest extends TestCase
{
    public function test_real_names_resolve_to_the_expected_type(): void
    {
        $cases = [
            'Dot & Key Watermelon Cooling Sunscreen SPF 50 PA+++ 30 gm'          => 'sunscreen',
            'Cera Ve Developed with Dermatologists Foaming Cleanser 236ml'        => 'face-wash',
            'Madagascar Centella Quick Calming Pad 70 pieces'                    => 'toner',
            'Hyaluvita B5 Sun Repair Essence'                                    => 'serum',
            'Lavino Brightening Moisturizer Deep Hydration 50gm'                 => 'moisturizer',
            'Medicube Collagen Lifting Mask Firming Collagen Face Mask 1pc 27g'  => 'sheet-mask',
            'Pantene Pro-Vitamin Daily Moisture Renewal Shampoo 300ml'           => 'shampoo',
            'Dove 1 Minute Super Conditioner Intensive Hair Fall Treatment 170ml' => 'conditioner',
            'Enchanteur Perfumed Body Lotion 250ml (Charming)'                   => 'body-lotion',
            'Royal Mirage Eau de Cologne Spray 120 ml'                           => 'perfume',
            'MARS Matte Muse Mousse Lipstick 14 Runway Queen 3ml'                => 'lipstick',
            'Sheglam Good Grip Hydrating Primer Base Blueberry AHA'              => 'primer',
            'Boroline Antiseptic Ayurvedic Cream'                                => null,
            'earing jumka premium0'                                              => null,
        ];

        foreach ($cases as $name => $expected) {
            $this->assertSame($expected, ProductTypes::matchType($name), $name);
        }
    }

    public function test_specific_types_win_over_generic_words(): void
    {
        $this->assertSame('lip-balm', ProductTypes::matchType('Nivea Lip Balm Cream 4.8g'));
        $this->assertSame('sunscreen', ProductTypes::matchType('Cica Calming Sun Cream SPF50'));
        $this->assertSame('face-wash', ProductTypes::matchType('Neem Face Wash Gel 100ml'));
        $this->assertSame('hair-oil', ProductTypes::matchType('Argan Hair Mask 200ml'));
    }

    public function test_concerns_collect_every_match_in_registry_order(): void
    {
        $this->assertSame(['brightening', 'hydration'], ProductTypes::matchConcerns('Lavino Brightening Moisturizer Deep Hydration 50gm'));
        $this->assertSame([], ProductTypes::matchConcerns('Fresh White Tissue'));
    }

    public function test_concerns_round_trip_through_the_column_format(): void
    {
        $this->assertSame(',acne,soothing,', ProductTypes::encodeConcerns(['acne', 'soothing']));
        $this->assertNull(ProductTypes::encodeConcerns([]));
        $this->assertSame(['acne', 'soothing'], ProductTypes::decodeConcerns(',acne,soothing,'));
        $this->assertSame([], ProductTypes::decodeConcerns(null));
    }

    public function test_every_entry_has_a_name_definition_patterns_and_a_page_flag(): void
    {
        $entries = ProductTypes::types() + ProductTypes::concerns();
        $this->assertNotEmpty($entries);

        foreach ($entries as $slug => $entry) {
            $this->assertSame($slug, $entry['slug']);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug);
            $this->assertNotSame('', trim($entry['name']), $slug);
            $this->assertNotSame('', trim($entry['definition']), $slug);
            $this->assertNotEmpty($entry['patterns'], $slug);
            $this->assertIsBool($entry['page'], $slug);
            $this->assertArrayHasKey('usage', $entry, $slug);
        }

        // Types whose topic already has a category page never get their own.
        foreach (['sunscreen', 'moisturizer', 'sheet-mask'] as $slug) {
            $this->assertFalse(ProductTypes::type($slug)['page'], $slug);
        }
        $this->assertFalse(ProductTypes::concern('sun-protection')['page']);
        $this->assertTrue(ProductTypes::type('serum')['page']);
        $this->assertStringContainsString('drops', ProductTypes::type('serum')['usage'], 'usage notes survive the defaults union');
        $this->assertNull(ProductTypes::type('nail-polish')['usage']);
        $this->assertNull(ProductTypes::type('no-such-type'));
    }
}
