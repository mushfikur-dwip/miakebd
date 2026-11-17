<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * all.message.language_file_invalid existed only in lang/en, so the refusals
 * LanguageService raises on the Languages screen reached a Bangla or Arabic
 * admin in English (through the fallback locale) at best.
 *
 * Read per locale through the translation loader rather than trans(), which
 * falls back to English and would pass whether the key is there or not.
 */
class LanguageFileInvalidMessageTest extends TestCase
{
    public function test_the_refusal_is_written_in_every_language(): void
    {
        foreach (['en', 'bn', 'ar'] as $locale) {
            $lines = Lang::getLoader()->load($locale, 'all');

            $this->assertArrayHasKey('language_file_invalid', $lines['message'] ?? [], $locale . ' has no translation');
            $this->assertNotSame('', trim((string) $lines['message']['language_file_invalid']), $locale . ' is empty');
        }
    }
}
