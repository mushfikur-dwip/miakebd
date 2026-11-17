> **DO NOT DEPLOY THIS ZIP (retired 2026-11-13).** It was replaced by ATTENDANCE-TELEGRAM (built on it), and every later zip contains it. The zip itself is in `old-releases-do-not-deploy`. Deploying it would roll the site back. Deploy only the newest zip in the project folder (on 13 Nov: `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`). The description below is kept as history.

# Every page arrives with its first answers, day and night — 13 November 2026

Archive: `suglow-WARM-START-2026-11-13.zip`, **built on ATTENDANCE-TIME**: a clean copy of
`suglow-ATTENDANCE-TIME-2026-11-13.zip` (sha256 be4913b6...455e), which contains every earlier
release (... HERO-STILL -> CASHIER-DRAWER -> ATTENDANCE-TIME). Every other shipped file is
byte-identical to ATTENDANCE-TIME; the stylesheet is the same file (`app-B39T4wS1.css`).
New bundle: `app-CBrNMjZn.js`.

**Deploy order:** whatever is live now -> this zip. It contains ATTENDANCE-TIME and everything
before it, so if ATTENDANCE-TIME (or CASHIER-DRAWER) is not live yet, deploying this zip alone also
deploys them: follow their notes too (in this zip). ATTENDANCE-TIME ships a migration, so the
steps below keep `php artisan migrate --force` (it prints "Nothing to migrate" when there is none).
Never deploy an older zip after this one.

No new packages, no new routes, no settings. One new scheduled job (runs from the existing
`schedule:run` cron).

## Why

PageSpeed on 13 Nov, 00:18 (phone, home page): Performance 97, Accessibility 100, Best Practices
100, SEO 100, Agentic Browsing 3/3. The one number not at full marks was **Speed Index 4.9 s**.
The report showed why: the page was drawn from about 21 separate requests that started only after
the app had loaded (2.8-3.4 s on PageSpeed's slow phone).

- The home page is meant to arrive with the answers for its sections already inside it, but only
  when the shop happened to answer the same questions in the last one to five minutes. At night
  nobody does: at 00:20 the page carried 1 of 12.
- The header, menus and footer of every page asked for the languages, the category tree, the
  pages and the collections separately, and the language request waited for a second copy of the
  settings even though the page already carries them.

## What changes

1. **A job keeps the shop's first answers ready** (`storefront:warm`, every minute): it asks the
   shop's own API for the home page's sections and for what the header and menus need, the same
   way a visitor's browser does, so fresh copies are always there. About twenty quick, cached
   requests a minute.
2. **Every storefront page now arrives with the header and menu answers** (languages, the default
   language's words, category tree, featured categories, product sections for the menu, pages,
   collections), read from those copies. The home page also carries its sections, now at any hour.
3. **The settings the page carries answer every request for them while the page starts**, so the
   language request no longer waits for a second copy. Switching language, or the admin saving
   the site settings later, still fetches fresh settings.

Nothing a customer sees changes. Nothing personal is ever in these copies: they are the answers
every guest gets, and a signed-in customer's browser ignores them, as before.

Measured on this build in Chrome on a slowed phone profile with the live shop's answers: the home
page's first load made **2 requests instead of 21** (only the campaigns, which change by the hour
and are not kept, and one repeated category list), layout shift 0, the same amount of work in
total.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.

## After deploy

1. The live bundle is this one:
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-CBrNMjZn.js`.
2. The job is scheduled (`schedule:list` shows `storefront:warm` every minute).
3. The page carries its answers. Wait two minutes after the deploy, then (at any hour):
   ```
   curl -s https://suglow.com/ | grep -o '"frontend/[^"]*":' | wc -l
   ```
   `20` (the banner, 11 home sections, 8 for the header and menus; a little lower if a list is
   empty). Before this release: 1 at night. Any other page carries the 8 for the header and menus:
   ```
   curl -s https://suglow.com/brands | grep -o '"frontend/[^"]*":' | wc -l
   ```
   `1` or `0` on either = the cron is not running `schedule:run`: tell me.
4. Run https://pagespeed.web.dev/ on the home page twice and send me the result.

## Tests (in the clean copy)

- `npm test`: 568 passing (new `frontendSettingBoot`).
- PHPUnit, full suite: OK (1720 tests, 13057 assertions); new `StorefrontWarmTest` (8).
