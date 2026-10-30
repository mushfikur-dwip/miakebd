<?php

namespace App\Enums;

/**
 * The four Customer Follow-up tabs. The three lapsed tabs are buckets on
 * the person's last purchase, so one person sits in exactly one of them
 * (owner, 2026-10-29: "do not repeat one number at all"): 7-14 days ago,
 * 14-30 days ago, 30 or more days ago. REGULAR is separate: two or more
 * purchases in the last 30 days.
 */
interface FollowUpGroup
{
    const LAPSED_7  = 'lapsed_7';
    const LAPSED_14 = 'lapsed_14';
    const LAPSED_30 = 'lapsed_30';
    const REGULAR   = 'regular';

    const ALL = [self::LAPSED_7, self::LAPSED_14, self::LAPSED_30, self::REGULAR];

    /**
     * Each lapsed bucket as [newest, oldest] days back: the last purchase was
     * before midnight `newest` days ago and on or after midnight `oldest`
     * days ago (null = no older limit). REGULAR has no entry here.
     */
    const BOUNDS = [
        self::LAPSED_7  => [7, 14],
        self::LAPSED_14 => [14, 30],
        self::LAPSED_30 => [30, null],
    ];
}
