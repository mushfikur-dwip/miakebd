<?php

namespace Tests\Unit;

use App\Support\Search\BanglaTransliterator;
use PHPUnit\Framework\TestCase;

class BanglaTransliteratorTest extends TestCase
{
    public function test_words_customers_type_become_their_banglish_spelling(): void
    {
        $cases = [
            'ক্রিম'       => 'krim',
            'নিভিয়া'      => 'nibhiya',
            'শ্যাম্পু'     => 'shyampu',
            'ফেস ওয়াশ'    => 'phes oyash',
            'সানস্ক্রিন'   => 'sanskrin',
            'ভ্যাসলিন'     => 'bhyaslin',
            'কন্ডিশনার'    => 'kndishnar',
            'চুলের তেল'    => 'chuler tel',
            'সাবান'       => 'saban',
            'লিপস্টিক'     => 'lipstik',
            'ত্বক'        => 'tk',
            'গার্নিয়ার'    => 'garniyar',
        ];

        foreach ($cases as $bangla => $latin) {
            $this->assertSame($latin, BanglaTransliterator::toLatin($bangla), $bangla);
        }
    }

    public function test_both_spellings_of_nukta_letters_agree(): void
    {
        $this->assertSame(BanglaTransliterator::toLatin("\u{09DF}"), BanglaTransliterator::toLatin("\u{09AF}\u{09BC}"));
        $this->assertSame(BanglaTransliterator::toLatin("\u{09DC}"), BanglaTransliterator::toLatin("\u{09A1}\u{09BC}"));
        $this->assertSame('y', BanglaTransliterator::toLatin("\u{09DF}"));
        $this->assertSame('r', BanglaTransliterator::toLatin("\u{09DC}"));
    }

    public function test_digits_punctuation_and_non_bangla_text_pass_through(): void
    {
        $this->assertSame('250 ml', BanglaTransliterator::toLatin('২৫০ ml'));
        $this->assertSame('krim  nivea', BanglaTransliterator::toLatin('ক্রিম। nivea'));
        $this->assertSame('Nivea Soft Cream 100ml', BanglaTransliterator::toLatin('Nivea Soft Cream 100ml'));
        $this->assertSame('', BanglaTransliterator::toLatin(''));
    }
}
