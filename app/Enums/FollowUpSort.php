<?php

namespace App\Enums;

/**
 * How the Customer Follow-up list is ordered. GAP is the default for the
 * lapsed tabs (the person who has stayed away longest comes first); the owner
 * asked for SPENT (2026-10-29) to call the most valuable people first.
 */
interface FollowUpSort
{
    const GAP       = 'gap';
    const SPENT     = 'spent';
    const PURCHASES = 'purchases';

    const ALL = [self::GAP, self::SPENT, self::PURCHASES];
}
