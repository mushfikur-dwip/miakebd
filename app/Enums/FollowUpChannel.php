<?php

namespace App\Enums;

/** How a follow-up note's contact happened - shown next to the note on the page. */
interface FollowUpChannel
{
    const CALL     = 1;
    const WHATSAPP = 2;
    const SMS      = 3;
    const OTHER    = 4;

    const ALL = [self::CALL, self::WHATSAPP, self::SMS, self::OTHER];
}
