import activityEnum from "../enums/modules/activityEnum.js";

/**
 * The storefront cookie pop-up's On/Off switch (Admin → Settings → Cookies,
 * 2026-11-10: the owner wanted the pop-up gone and a switch to bring it back).
 *
 * The server sends cookies_popup_status as 5 (on) or 10 (off), and 10 when
 * the switch was never saved (App\Support\CookiePopup). Anything else -
 * settings not loaded yet, a value from before the switch existed - is off.
 */
export function cookiePopupOn(setting) {
    return Number(setting?.cookies_popup_status) === activityEnum.ENABLE;
}

/**
 * Switched on, with a summary to show, for a visitor who has not answered
 * yet (answered is the cookies_notification cookie, null until they click).
 */
export function showCookiePopup(setting, answered) {
    return cookiePopupOn(setting) && Boolean(setting.cookies_summary) && answered === null;
}
