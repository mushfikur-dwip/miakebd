<?php

namespace Tests\Unit;

use App\Support\Search\SearchText;
use PHPUnit\Framework\TestCase;

class SearchTextTest extends TestCase
{
    public function test_normalize_lowercases_transliterates_and_splits_digits_from_letters(): void
    {
        $this->assertSame('nivea soft light moisturizing cream 100 ml', SearchText::normalize('Nivea Soft Light Moisturizing Cream 100ml'));
        $this->assertSame('ponds bright beauty face wash 100 g', SearchText::normalize("Pond's Bright Beauty Face Wash 100g"));
        $this->assertSame('loreal', SearchText::normalize('L’Oréal'));
        $this->assertSame('dot key', SearchText::normalize('Dot & Key'));
        $this->assertSame('dr jart cicapair', SearchText::normalize('Dr.Jart Cicapair'));
        $this->assertSame('spf 50', SearchText::normalize('SPF50'));
        $this->assertSame('250 ml', SearchText::normalize('২৫০ml'));
        $this->assertSame('phes oyash', SearchText::normalize('ফেস ওয়াশ'));
        $this->assertSame('krim', SearchText::normalize("ক্\u{200D}রিম"), 'zero-width joiner removed');
        $this->assertSame('', SearchText::normalize('😀 !!'));
    }

    public function test_query_tokens_drop_fillers_and_cap_the_length(): void
    {
        $this->assertSame(['nivea', 'men', 'face', 'wash'], SearchText::queryTokens('nivea men face wash dam'));
        $this->assertSame(['sunscreen'], SearchText::queryTokens('sunscreen er price koto'));
        $this->assertSame([], SearchText::queryTokens('dam'));
        $this->assertSame(['and'], SearchText::tokens('and'), 'tokens() keeps fillers for the index');
        $this->assertCount(12, SearchText::queryTokens(str_repeat('word ', 40)));
        $this->assertLessThanOrEqual(12, count(SearchText::queryTokens(str_repeat('abcdefghij ', 100))));
    }

    public function test_bangla_product_words_translate_by_sound(): void
    {
        $this->assertSame(['soap'], SearchText::translations('saban'));
        $this->assertSame(['soap'], SearchText::translations('shaban'));
        $this->assertSame(['soap'], SearchText::translations('sabun'));
        $this->assertSame(['oil'], SearchText::translations('tel'));
        $this->assertSame(['hair'], SearchText::translations('chul'));
        $this->assertSame(['hair'], SearchText::translations('chuler'), 'possessive -er stripped');
        $this->assertSame(['face'], SearchText::translations('mukher'));
        $this->assertSame(['skin'], SearchText::translations('tk'));
        $this->assertSame(['fair', 'whitening', 'brightening'], SearchText::translations('phorsa'));
        $this->assertSame(['baby'], SearchText::translations('bachcha'));
        $this->assertSame([], SearchText::translations('toner'), 'an English word is never translated');
        $this->assertSame([], SearchText::translations('250'));
    }
}
