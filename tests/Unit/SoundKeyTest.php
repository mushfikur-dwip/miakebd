<?php

namespace Tests\Unit;

use App\Support\Search\SoundKey;
use PHPUnit\Framework\TestCase;

class SoundKeyTest extends TestCase
{
    public function test_spellings_of_one_sound_share_a_key(): void
    {
        $groups = [
            'smp'    => ['shampoo', 'sampu', 'shampu', 'champu', 'shyampu', 'sempu'],
            'krm'    => ['cream', 'crim', 'krim', 'kream'],
            'fs'     => ['face', 'fes', 'fesh', 'phes'],
            'as'     => ['wash', 'wos', 'oyash', 'oash'],
            'snskrn' => ['sunscreen', 'sanskrin', 'sanscreen', 'sunscren'],
            'lsn'    => ['lotion', 'loson', 'losion', 'loshon'],
            'nb'     => ['nivea', 'nivia', 'nibhiya', 'nibia'],
            'bsln'   => ['vaseline', 'vaselin', 'baslin', 'bhyaslin'],
            'kndsnr' => ['conditioner', 'kondisonar', 'kondishonar'],
            'srm'    => ['serum', 'siram', 'cerum'],
            'grnr'   => ['garnier', 'garniar', 'garniyar'],
            'lpstk'  => ['lipstick', 'lipstik'],
            'db'     => ['dove', 'dov', 'dabh'],
            'jl'     => ['gel', 'jel'],
            'srb'    => ['cerave', 'serave', 'serabe'],
            'pdr'    => ['powder', 'paudar'],
            'lrl'    => ['loreal', 'lorel', 'loriyal'],
        ];

        foreach ($groups as $key => $tokens) {
            foreach ($tokens as $token) {
                $this->assertSame($key, SoundKey::of($token), $token);
            }
        }
    }

    public function test_the_rules_in_order(): void
    {
        $this->assertSame('mstrjr', SoundKey::of('moisturizer'));
        $this->assertSame('msrjr', SoundKey::of('moscharizer'));
        $this->assertSame('pnds', SoundKey::of('ponds'));
        $this->assertSame('pns', SoundKey::of('pons'));
        $this->assertSame('hr', SoundKey::of('hair'), 'an initial h is kept');
        $this->assertSame('jnsns', SoundKey::of('johnsons'), 'h after a vowel is dropped');
        $this->assertSame('al', SoundKey::of('oil'), 'an initial vowel becomes a');
        $this->assertSame('al', SoundKey::of('aloe'));
        $this->assertSame('ardl', SoundKey::of('yardley'), 'an initial y becomes a');
        $this->assertSame('ardl', SoundKey::of('iyardli'));
        $this->assertSame('sbn', SoundKey::of('shaban'));
        $this->assertSame('sbn', SoundKey::of('saban'));
        $this->assertSame('sl', SoundKey::of('chul'));
        $this->assertSame('tk', SoundKey::of('twok'));
    }

    public function test_tokens_without_letters_have_no_key(): void
    {
        $this->assertSame('', SoundKey::of('250'));
        $this->assertSame('', SoundKey::of(''));
    }
}
