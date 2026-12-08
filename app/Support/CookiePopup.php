<?php

namespace App\Support;

use App\Enums\Activity;

/**
 * The On/Off switch for the storefront cookie pop-up (Settings → Cookies,
 * added 2026-11-10 when the owner asked for the pop-up to stop showing).
 *
 * Off unless the switch was saved On. The live store had no row for it when
 * the switch was added, so a missing value has to mean Off: that is what
 * hides the pop-up the moment the release lands, with no migration to run.
 *
 * Settings come back as strings or ints depending on how they were saved,
 * so the value is cast before it is compared, never matched with ===.
 */
class CookiePopup
{
    public static function status(array $info): int
    {
        return (int) ($info['cookies_popup_status'] ?? Activity::DISABLE) === Activity::ENABLE
            ? Activity::ENABLE
            : Activity::DISABLE;
    }
}
