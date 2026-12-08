<?php

namespace App\Enums;

interface Source
{
    const WEB = 5;
    const APP = 10;
    const POS = 15;

    // Orders staff type in from a chat or a call (Online Orders -> Add Order).
    const FACEBOOK  = 20;
    const MESSENGER = 25;
    const WHATSAPP  = 30;
    const INSTAGRAM = 35;
    const PHONE     = 40;
    const OTHER     = 45;

    /** Every channel a staff-entered order can come from, in the order the form lists them. */
    const MANUAL = [self::FACEBOOK, self::MESSENGER, self::WHATSAPP, self::INSTAGRAM, self::PHONE, self::OTHER];
}
