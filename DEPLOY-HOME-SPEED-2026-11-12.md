# Home page: nothing jumps while it loads — 12 November 2026

Archive: `suglow-HOME-SPEED-2026-11-12.zip`, **built on WEBSITE-PACKING**: a clean copy of
`suglow-WEBSITE-PACKING-2026-11-11.zip` (live — the site serves its bundle `app-DbCbTInK.js`,
checked 12 Nov). Every other shipped file is byte-identical to WEBSITE-PACKING.
New bundle: `app-D9tAycfw.js`.

**Deploy order:** WEBSITE-PACKING (live) → HOME-SPEED. The code-audit release being prepared on
this computer will be built on this zip. Never deploy WEBSITE-PACKING or any older zip after this
one.

Unfinished work on this computer (employee attendance, the code audit) is **not** in this zip.

No migrations, no new Composer packages, no new routes, nothing to switch on in the admin.

## Why

PageSpeed Insights, phone, home page, 11 Nov: Performance 65, Accessibility 98 (96 on some runs),
Best Practices 96, SEO 100, Agentic Browsing 2/3, and the Core Web Vitals assessment failed.
The biggest single loss was the page jumping while it loaded (Cumulative Layout Shift 0.335 in the
test, 0.35 for real visitors; "good" is under 0.1). That one number cost 16 Performance points and
was also the one failing Agentic Browsing check.

## What changes

- **The home page no longer jumps while it loads.** The blocks under the big banner used to appear
  one by one, in whatever order the shop's answers arrived, and each one pushed the blocks below
  it - the questions-and-answers block most of all - further down. Now:
  - a block is shown only when every block above it is ready, so the page fills in from the top
    and nothing that is already on screen moves (a block that never answers is skipped after 10
    seconds);
  - the page arrives with the answers for its eleven blocks already inside it whenever the shop has
    answered the same questions in the last minute or two, so the whole page is drawn in one go
    instead of after eleven separate requests. It reads the copies the shop already keeps for
    visitors, so it costs no extra database work, shows exactly what the shop is saying at that
    moment, and never contains anything of a signed-in customer. When the shop holds no copy (the
    first visitor after a quiet spell, or right after an admin change) the page loads the old way.
- **Easier to read and to listen to** (PageSpeed "Accessibility"):
  - the "Show More" buttons and the round brand initials have darker lettering on their pale
    background (contrast 4.3:1 → 6.4:1; 4.5:1 is the minimum);
  - a screen reader no longer says a category's or a brand's name twice (once for the picture,
    once for the name under it);
  - a banner slide without a title is announced by where it leads ("Baby care") instead of
    "Suglow", which is what the two logo links are called.

Measured on this build before release (a phone-sized Chrome with the live site's data): layout
shift 0 on a normal load, while scrolling, with a visitor who scrolls at once, and with the shop
answering 1.5 seconds late. The live build measured 0.26 - 0.36 on the same test.

## What this release does not do

- **Performance will not reach 100 from this alone.** After it the remaining loss is "Total
  Blocking Time": about two thirds of it is the Meta and TikTok pixels, the rest the shop's own
  start-up. Loading the pixels a moment later is the owner's decision (it touches ad tracking) and
  is not in this zip.
- **Best Practices 96** is one console error: the Meta pixel's Conversions API Gateway
  (`capig.stape.id`) answers 422. That is set up in Meta Events Manager / Stape, not in this code.
- **Accessibility**: one item is left, the footer's column titles (heading levels). It is in the
  code-audit release that follows this one.
- The Core Web Vitals box at the top of PageSpeed is a 28-day average of real visitors: its
  layout-shift number falls gradually over the four weeks after deploy.

## Deploy on the existing server

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-HOME-SPEED-2026-11-12.zip && rm suglow-HOME-SPEED-2026-11-12.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-HOME-SPEED-2026-11-12.zip
rm suglow-HOME-SPEED-2026-11-12.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## After deploy

1. The live bundle is the new one:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-D9tAycfw.js`.
2. The server half works. Open https://suglow.com/ in a browser once (that makes the shop answer
   the home page's questions and keep the copies), then within a minute:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o '"frontend/[^"]*":{' | wc -l
   ```
   Before this release the answer is always `1` (the big banner only). After it: `12` when the
   copies are there (fewer if a block has nothing to show), `1` when they are not - open the page
   in the browser again and repeat. Still `1` every time = tell me; the page then simply loads the
   old way, nothing is broken.
3. Open the home page on a phone: the page fills in from the top and the questions block at the
   bottom does not slide down while you watch.
4. Run https://pagespeed.web.dev/ on the home page **twice** (the first run after a deploy can
   meet a shop that holds no copies yet). Expected on the second run: Cumulative Layout Shift 0,
   Agentic Browsing 3/3, Performance in the high 80s.

## Tests (in the clean copy)

- `npm test`: 344 passing (new `homeOrder`, `homeContrast`, `homeImageNames` tests; `bootApi`
  extended).
- PHPUnit, full suite: OK (1331 tests, 10955 assertions), nine of them new in `BootApiTest`.
- Layout shift, phone-sized Chrome on the live site's data, this build: 0 in every run (normal
  load x5, scrolling x3, early scroll x3, answers 1.5 s late x3). axe-core with the whole page in
  view: no contrast, alt-text or link-name failure left; the footer heading levels remain.
