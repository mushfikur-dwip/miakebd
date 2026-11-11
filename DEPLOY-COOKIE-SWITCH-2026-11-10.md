# Cookie pop-up off, with an On/Off switch — 10 November 2026

Archive: `suglow-COOKIE-SWITCH-2026-11-10.zip`, built on `suglow-MANUAL-ORDERS-2026-11-10.zip`.
That zip is what suglow.com serves now (checked 10 Nov, about 19:55: bundle `app-BxZ3Q3G0.js`,
and the category pictures from CATEGORY-MODELS are live). Every other file in this zip is
byte-identical to it. New bundle: `app-DxDdSVxK.js`.

**No migration. No new Composer packages. Nothing to click after the deploy:** the pop-up is
off as soon as the files are unzipped.

## Deploy order — read first

- Deploy this zip now. It already contains everything in MANUAL-ORDERS (Add Order) and
  CATEGORY-MODELS.
- Do not deploy MANUAL-ORDERS, CATEGORY-MODELS, TRUST-PAGES-V2 or any older zip after this one:
  every zip is the whole codebase and the last one unzipped wins, so an older zip would bring the
  cookie pop-up back and remove the switch.
- The employee-attendance work in the project folder is unfinished and is **not** in this zip.
  Whatever ships next must be built on top of this zip.
- **Added 11 Nov:** `suglow-WEBSITE-PACKING-2026-11-11.zip` (the Add Order session) was first
  built on MANUAL-ORDERS, beside this one, not on it. Deploy it after this zip **only if its
  DEPLOY note says it is built on COOKIE-SWITCH**; a version built on MANUAL-ORDERS would bring
  the pop-up back and remove the switch. That session agreed (11 Nov) to rebuild it on this
  zip. Agreed order: MANUAL-ORDERS (live) -> COOKIE-SWITCH -> WEBSITE-PACKING. The rebuilt
  WEBSITE-PACKING carries this change too, so deploying it alone is also fine.
- **Checked 11 Nov, 01:05:** `suglow-WEBSITE-PACKING-2026-11-11.zip` (sha256 dac974f9…2505,
  bundle `app-DbCbTInK.js`) is built on this zip: nothing of it lost, the cookie files
  byte-identical, the language keys present, the switch in its bundle. **Once WEBSITE-PACKING is
  deployed, never deploy this zip again**: it would take the packing-branch change back out.
- MANUAL-ORDERS came with one migration. If `php artisan migrate --force` was not run when it
  went live, run it once (after a phpMyAdmin export); this release adds none of its own.

## What changes

- **Admin → Settings → Cookies**: a **Show pop-up** switch beside the card title, reading ON or
  OFF.
  - It saves the moment you flip it; a green "Cookies Updated Successfully" confirms it.
  - The details page and the summary are only required while it is ON. Turning it ON with an
    empty summary is refused: the switch flips back to OFF and the reason shows under the field.
  - The Save button saves the switch too.
- **Storefront**: while the switch is OFF the "About Our Privacy" pop-up never appears, and the
  site no longer asks the server whether the visitor answered it. While it is ON, everything is
  exactly as before.
- **Why it is off straight after the deploy:** the live store has never saved this switch, and a
  missing value counts as OFF (`App\Support\CookiePopup`). No migration writes anything. To bring
  the pop-up back, flip the switch ON.
- **Visitors see a change at once:** every page carries the settings inline and the page itself
  is never cached; saving Settings → Cookies also clears the cached settings API, like every
  admin save.

## What it means for tracking

Nothing changes. The pop-up's Accept and Decline never controlled tracking: they only stored two
cookies (`cookies_notification`, `user_cookie_consent`) that nothing else in the site reads. The
Meta Pixel, the TikTok Pixel, the Conversions API / Events API and the server-side landing
PageView / ViewContent ran for every visitor whatever they clicked, and still do. There is no
Google Analytics in the code.

One thing to know: because Decline never stopped tracking, it still will not if you turn the
pop-up back on. Making Decline really switch the pixels off would be separate work.

## Deploy on the existing server

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-COOKIE-SWITCH-2026-11-10.zip && rm suglow-COOKIE-SWITCH-2026-11-10.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-COOKIE-SWITCH-2026-11-10.zip
rm suglow-COOKIE-SWITCH-2026-11-10.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

Never `config:cache`, `optimize` or `storage:link` on the server.

## Post-deploy checks

1. The new bundle is live:

   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```

   `build/assets/app-DxDdSVxK.js`. Still `app-BxZ3Q3G0.js` means the zip was not unzipped in
   `public_html`.

2. The page tells the shop the pop-up is off:

   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o '"cookies_popup_status":[0-9]*'
   ```

   `"cookies_popup_status":10` (10 = off, 5 = on). Nothing printed means the old code is still
   running: run `php artisan optimize:clear` again.

3. Open https://suglow.com in a private window and wait 5 seconds: no "About Our Privacy" card at
   the bottom left. A tab that was open before the deploy keeps the old page until it is
   reloaded.

4. Admin → Settings → Cookies: "Show pop-up" with the switch on OFF, right of the Cookies title.
   To test it, flip it ON, reload suglow.com in a private window (the card appears after about
   3 seconds), then flip it OFF again.

5. Add Order (Online Orders → Add Order) still opens: this zip carries it unchanged.

## Tests

- `tests/Feature/CookiePopupSettingTest.php` (6): a store that never saved the switch reads OFF
  in the admin, the settings API and the page; switching ON reaches the storefront past the
  cached settings; switching OFF saves with no page or summary; switching ON still needs both
  (with readable messages); only ON or OFF is accepted; a value stored as text still reads ON.
- `tests/js/cookiePopup.test.js` (10): the show/hide rule, the real storefront pop-up (OFF or
  never saved: no pop-up and no request; ON: as before), and the real admin card (the switch
  shows what is saved, the fields are required only while ON, a flip saves at once, a refused
  flip goes back and shows why).
- Checked in a mocked browser harness: the switch sits right of the title, flipping it saves,
  a refused ON flips back with the message under the summary, Bengali reads "পপ-আপ দেখান / অফ",
  and the storefront shows nothing when OFF or never saved.
- In the release copy: full PHPUnit suite and `npm test` (304) green, `npm run build` clean.
