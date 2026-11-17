# DO NOT DEPLOY: superseded (cookie pop-up switch, 10 November 2026)

**This zip must never be deployed again.** On 13 November it was deployed again by mistake,
on top of newer releases (seen at about 17:14 Bangladesh time / 11:14 GMT). That took the live
site back to 10 November: WEBSITE-PACKING, HOME-SPEED, PIXEL-LATE, AUDIT, CASH-LOCK,
ATTENDANCE, HERO-STILL, CASHIER-DRAWER, ATTENDANCE-TIME, WARM-START and ATTENDANCE-TELEGRAM were
all undone. They came back when `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip` was deployed again
(live by 17:17 / 11:17 GMT: bundle `app-lLRWC5Nl.js`, attendance answering, pop-up still off).

- The zip is renamed `suglow-COOKIE-SWITCH-2026-11-10.SUPERSEDED-do-not-deploy.zip` and kept
  in `old-releases-do-not-deploy\` with every other old zip; its deploy commands are removed
  from this note. Only the newest zip stays in the project folder.
- The cookie pop-up switch is in every later zip (checked: WEBSITE-PACKING and
  ATTENDANCE-TELEGRAM carry its files byte for byte and its language keys).
- Every zip is the whole codebase and the last one unzipped wins: deploying any older zip undoes
  everything released after it. Deploy only the newest release a session hands over, using that
  zip's own DEPLOY note.

The rest of this note only describes the feature.

## What it does

- **Admin → Settings → Cookies**: a **Show pop-up** switch beside the card title, reading ON or
  OFF.
  - It saves the moment you flip it; a green "Cookies Updated Successfully" confirms it.
  - The details page and the summary are only required while it is ON. Turning it ON with an
    empty summary is refused: the switch flips back to OFF and the reason shows under the field.
  - The Save button saves the switch too.
- **Storefront**: while the switch is OFF the "About Our Privacy" pop-up never appears, and the
  site no longer asks the server whether the visitor answered it. While it is ON, everything is
  exactly as before.
- A store that never saved the switch reads OFF (`App\Support\CookiePopup`), so no migration was
  needed to switch the pop-up off. To bring the pop-up back, flip the switch ON.
- Saving Settings → Cookies clears the cached settings API, like every admin save, and every page
  carries the settings inline, so visitors see a change at once.

## What it means for tracking

Nothing changes. The pop-up's Accept and Decline never controlled tracking: they only stored two
cookies (`cookies_notification`, `user_cookie_consent`) that nothing else in the site reads. The
Meta Pixel, the TikTok Pixel, the Conversions API / Events API and the server-side landing
PageView / ViewContent ran for every visitor whatever they clicked. There is no Google Analytics
in the code. Because Decline never stopped tracking, it still will not if the pop-up is turned
back on; making Decline really switch the pixels off would be separate work.

## Tests

- `tests/Feature/CookiePopupSettingTest.php` (6): a store that never saved the switch reads OFF
  in the admin, the settings API and the page; switching ON reaches the storefront past the
  cached settings; switching OFF saves with no page or summary; switching ON still needs both
  (with readable messages); only ON or OFF is accepted; a value stored as text still reads ON.
- `tests/js/cookiePopup.test.js` (10): the show/hide rule, the real storefront pop-up (OFF or
  never saved: no pop-up and no request; ON: as before), and the real admin card (the switch
  shows what is saved, the fields are required only while ON, a flip saves at once, a refused
  flip goes back and shows why).

## History

- 10 Nov: built on `suglow-MANUAL-ORDERS-2026-11-10.zip`; bundle `app-DxDdSVxK.js`;
  sha256 2d13884199a601ae9adc4cfe8e72ecba3d724f6e3f971e8ddb4c45b5d234a002.
- 11 Nov: `suglow-WEBSITE-PACKING-2026-11-11.zip` was built on it, and every release since
  carries it.
- 13 Nov: deployed again by mistake over the newer releases, then replaced by
  ATTENDANCE-TELEGRAM; retired as above.
