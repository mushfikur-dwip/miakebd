<?php

namespace Tests\Unit;

use App\Support\BrandOrigins;
use Tests\TestCase;

/**
 * Which country a brand comes from, for the "Origin" fact, the generated
 * text and the /korean-skincare page. Only the five countries Suglow imports
 * from are known, and only brands whose home is beyond doubt.
 */
class BrandOriginsTest extends TestCase
{
    public function test_korean_brands_are_known_by_any_spelling(): void
    {
        foreach (['COSRX', 'Cosrx', 'beauty of joseon', 'Beauty of Joseon', 'Dr. althea', 'SKIN1004', 'Some By Mi', 'SOMEBYMI',
            'Care:Nel', 'carenel', 'AXIS-Y', 'IUNIK', 'iUNIK', 'realbarrier', 'Real Barrier', 'The Face Shop', 'Laneige', 'Missha',
            '3W Clinic', 'medicube', 'ANUA', 'PURITO', 'Isntree', 'Dr.Jart', 'Dr. Jart+', 'Etude House', 'TONYMOLY', "I'm From",
            'Dear, Klairs', 'rom&nd', 'romand', 'Mary & May', 'Haruharu Wonder', 'Ma:nyo'] as $brand) {
            $this->assertSame('KR', BrandOrigins::ofBrand($brand), $brand);
        }
    }

    public function test_the_other_import_countries_are_known_and_nothing_else_is_guessed(): void
    {
        $this->assertSame('JP', BrandOrigins::ofBrand('Skin Aqua'));
        $this->assertSame('JP', BrandOrigins::ofBrand('Hada Labo'));
        $this->assertSame('MY', BrandOrigins::ofBrand('Enchanteur'));
        $this->assertSame('TH', BrandOrigins::ofBrand('Mistine'));
        $this->assertSame('ID', BrandOrigins::ofBrand('Wardah'));

        // Multinationals, Indian and Chinese brands: no origin is claimed.
        foreach (['Nivea', 'Dove', 'MARS', 'Sheglam', 'Bioaqua', 'No Brand', '', null] as $brand) {
            $this->assertNull(BrandOrigins::ofBrand($brand), (string) $brand);
        }
    }

    public function test_country_labels_and_codes_translate_both_ways(): void
    {
        $this->assertSame('KR', BrandOrigins::codeFor('Korea'));
        $this->assertSame('KR', BrandOrigins::codeFor('South Korea'));
        $this->assertSame('JP', BrandOrigins::codeFor('Japan'));
        $this->assertNull(BrandOrigins::codeFor('India'));
        $this->assertNull(BrandOrigins::codeFor(null));
        $this->assertSame('South Korea', BrandOrigins::label('KR'));
        $this->assertSame('Japan', BrandOrigins::label('JP'));
        $this->assertNull(BrandOrigins::label('XX'));
    }

    public function test_enrich_fills_the_origin_from_the_brand_only_when_the_name_states_none(): void
    {
        $this->assertSame('South Korea', BrandOrigins::enrich(['brand' => 'Cosrx', 'origin' => null], null)['origin']);
        // The name's own "Made in" wins over the brand's home country.
        $this->assertSame('Malaysia', BrandOrigins::enrich(['brand' => 'Cosrx', 'origin' => 'Malaysia'], null)['origin']);
        // The brand row counts when the name names no brand.
        $this->assertSame('South Korea', BrandOrigins::enrich(['brand' => null, 'origin' => null], 'Anua')['origin']);
        // The brand the name states beats the row it was filed under.
        $this->assertSame('South Korea', BrandOrigins::enrich(['brand' => 'SKIN1004', 'origin' => null], 'centella')['origin']);
        $this->assertNull(BrandOrigins::enrich(['brand' => 'MARS', 'origin' => null], 'No Brand')['origin']);

        $this->assertSame('KR', BrandOrigins::codeOf(['origin' => 'South Korea']));
        $this->assertSame('KR', BrandOrigins::codeOf(['origin' => 'Korea']));
        $this->assertNull(BrandOrigins::codeOf(['origin' => null]));
    }

    public function test_only_korea_and_japan_publish_a_page(): void
    {
        $pages = BrandOrigins::pages();

        $this->assertSame(['korean-skincare', 'japanese-skincare'], array_keys($pages));
        $this->assertSame('KR', $pages['korean-skincare']['code']);
        $this->assertSame('Korean Skincare', $pages['korean-skincare']['name']);
        $this->assertSame('South Korea', $pages['korean-skincare']['country']);
        $this->assertSame('Korean', $pages['korean-skincare']['adjective']);
        // The other names shoppers use, for the pages' wording and keywords.
        $this->assertSame('K-beauty', $pages['korean-skincare']['short']);
        $this->assertSame(['K-beauty', 'Korean cosmetics', 'Korean beauty products', 'Korean makeup'], $pages['korean-skincare']['synonyms']);
        $this->assertSame(['J-beauty', 'Japanese cosmetics', 'Japanese beauty products'], $pages['japanese-skincare']['synonyms']);
        $this->assertSame('korean-skincare', BrandOrigins::pageSlug('KR'));
        $this->assertNull(BrandOrigins::pageSlug('MY'));
    }
}
