> **DO NOT DEPLOY THIS ZIP (retired 2026-11-13).** It was replaced by CASHIER-DRAWER (built on it), and every later zip contains it. The zip itself is in `old-releases-do-not-deploy`. Deploying it would roll the site back. Deploy only the newest zip in the project folder (on 13 Nov: `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`). The description below is kept as history.

# Home page banner waits for the visitor before it turns — 12 November 2026

Archive: `suglow-HERO-STILL-2026-11-12.zip`, **built on ATTENDANCE**: a clean copy of
`suglow-ATTENDANCE-2026-11-12.zip` (sha256 f28bd631...99fa), which contains, in this order,
PIXEL-LATE (live, bundle `app-DIz5BWCj.js`, checked 12 Nov), AUDIT, CASH-LOCK and ATTENDANCE.
Every other shipped file is byte-identical to ATTENDANCE; the stylesheet is the same file
(`app-B39T4wS1.css`). New bundle: `app-BAx7wMmB.js`.

**Deploying this zip alone also deploys AUDIT, CASH-LOCK and ATTENDANCE**, so follow their notes
too (all in this zip): `DEPLOY-AUDIT-2026-11-12.md` (content commands after the deploy),
`DEPLOY-CASH-LOCK-2026-11-12.md` and `DEPLOY-ATTENDANCE-2026-11-12.md` (ATTENDANCE ships two
migrations: phpMyAdmin export first, then `php artisan migrate --force`). Never deploy any older
zip after this one.

This zip itself changes no PHP, no database and no settings.

## Why

PageSpeed, phone, home page, 12 Nov 06:03 (PIXEL-LATE live): Performance 95, Accessibility 98,
Best Practices 100, SEO 100, Agentic Browsing 3/3. All Performance numbers were full marks except
**Speed Index 5.6 s** (5 of 10 points lost). Speed Index measures how long the screen keeps
changing while the page loads. PageSpeed's own frames showed the cause: the big banner at the top
turned to the next picture every 2.5 seconds, so the screen never stopped changing while
PageSpeed was recording.

## What changes

- The banner at the top of the home page **starts turning by itself once the visitor is here**:
  their first touch, scroll, key press or mouse movement, or ten seconds after the page has
  loaded for someone who only looks. The arrows and dots work from the start. A single banner
  never turned and still does not.
- Nothing else on the page changes.

Measured on this build (phone-sized Chrome, live site's data, the screen recorded as the page
loads): the last visible change moved from 7.4 s to 1.0 s, and the recorded Speed Index from
about 1.47 s to 0.6 s. In the same Chrome, the banner stays still without a touch, turns after
a tap, after a scroll, and after 10 s with nobody touching. Layout shift is still 0.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.

## After deploy

1. The live bundle is this one:
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-BAx7wMmB.js`.
2. On a phone, open the home page and do not touch it: the banner stays on its first picture for
   about ten seconds. Scroll a little: it starts turning.
3. The checks in `DEPLOY-AUDIT-2026-11-12.md`, `DEPLOY-CASH-LOCK-2026-11-12.md` and
   `DEPLOY-ATTENDANCE-2026-11-12.md`.
4. Run https://pagespeed.web.dev/ on the home page twice and send me the result.

## Tests (in the clean copy)

- `npm test`: 563 passing (new `visitorHere`; `heroSlider` extended).
- PHPUnit, full suite: OK (1706 tests, 12848 assertions).
