<?php

namespace App\Enums;

/**
 * How a storefront search was answered, recorded per search so the admin
 * Customer Searches page can show where the engine had to guess.
 *
 * EXACT: every typed word had a strict match (the same word, a word it is
 * the start of, or the English word it translates to) in at least one of
 * the products shown. LOOSE: at least one typed word was only matched by
 * sound or by spelling distance. NONE: nothing came back.
 */
interface SearchMatch
{
    const EXACT = 'exact';
    const LOOSE = 'loose';
    const NONE  = 'none';

    const ALL = [self::EXACT, self::LOOSE, self::NONE];
}
