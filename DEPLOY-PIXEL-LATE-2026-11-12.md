> **DO NOT DEPLOY THIS ZIP (retired 2026-11-13).** It was replaced by AUDIT (built on it), and every later zip contains it. The zip itself is in `old-releases-do-not-deploy`. Deploying it would roll the site back. Deploy only the newest zip in the project folder (on 13 Nov: `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`). The description below is kept as history.

# Meta and TikTok pixels wait for the visitor — 12 November 2026

Archive: `suglow-PIXEL-LATE-2026-11-12.zip`, **built on HOME-SPEED**: a clean copy of
`suglow-HOME-SPEED-2026-11-12.zip` (sha256 face634b...c5d4), which is itself built on
`suglow-WEBSITE-PACKING-2026-11-11.zip` (live — the site serves its bundle `app-DbCbTInK.js`,
checked 12 Nov). Every other shipped file is byte-identical to HOME-SPEED; the stylesheet is the
same file (`app-CFyY9JVm.css`). New bundle: `app-DIz5BWCj.js`.

**Deploy order:** WEBSITE-PACKING (live) → HOME-SPEED → PIXEL-LATE. This zip contains HOME-SPEED,
so **deploying this one alone does both** - see `DEPLOY-HOME-SPEED-2026-11-12.md`, also in this
zip, for what HOME-SPEED changes and its checks. The code-audit release being prepared on this
computer will be built on this zip. Never deploy HOME-SPEED, WEBSITE-PACKING or any older zip
after this one.

Unfinished work on this computer (employee attendance, the code audit) is **not** in this zip.

No migrations, no new Composer packages, no new routes. Nothing has to be added to `.env`.

## Why

Two of the numbers on PageSpeed come from the two ad pixels, not from the shop:

- **How fast a tap is answered** (INP - real visitors: 336 ms, Google's limit is 200 ms). Measured
  in Chrome at phone speed: an "Add to Cart" tap takes 128 ms with the shop's own code and
  336-416 ms once both pixels are on the page. Each pixel listens to every tap anywhere on the
  page; and the shop itself told both pixels about the tap before it let the page answer it.
- **How long the page is busy while it starts** (Total Blocking Time, 30% of the Performance
  score). About two thirds of it was the two pixel scripts starting up as soon as the page had
  loaded. The one Best Practices failure - a console error from the Meta gateway
  (`capig.stape.id`, 422) - also happens during that start.

## What changes

1. **The pixel scripts are fetched when the visitor is there, not with the page.** On the first
   touch, key press or mouse movement - or ten seconds after the page has loaded, for someone who
   only reads. Until then `fbq` and `ttq` queue everything, exactly as they already did during
   the load, so no event is dropped: only the two downloads move.
   - **A visitor from an ad keeps today's timing.** With `?fbclid=` or `?ttclid=` in the address
     both scripts start straight after the load, as now, so each pixel reads its click id from
     the landing page exactly as before.
   - The server's own reporting is untouched: the landing PageView and ViewContent it sends to
     Meta and TikTok, the click-id cookies, the Conversions API / Events API copies of every
     event.
2. **Meta's "automatic events" are switched off** (`fbq('set', 'autoConfig', false, ...)`,
   Meta's own documented switch). That is the Meta pixel listening to every tap to send
   `SubscribedButtonClick` and page-metadata events nobody asked for. The events the shop sends
   by name - PageView, ViewContent, AddToCart, AddToWishlist, InitiateCheckout, AddPaymentInfo,
   Purchase - are not affected.
3. **Add to Cart and the wishlist heart answer first and report second.** The AddToCart /
   AddToWishlist event goes to Meta, TikTok and the server one frame after the tap has shown on
   screen instead of inside it. Same event, same id, same server copy. Everything else (page
   views, the product page, checkout, payment, purchase) is sent at once as before.

Measured on this build in Chrome at phone speed (4x slower CPU), with the real pixel scripts
loaded and their event requests held back so nothing was recorded on the ad accounts:

| | Before | With this release |
|---|---|---|
| "Add to Cart" tap, first | 336-416 ms | 224 ms |
| "Add to Cart" tap, again | 248 ms | 128 ms |
| "Buy Now" tap | 360 ms | 224 ms |
| Search button | 144 ms | 104 ms |
| Busy time while the page starts | about 1,620 ms | about 940 ms |
| First contact with a pixel host, nobody touching the page | at the load | 10.0 s after the load |
| First contact, visitor from an ad | at the load | at the load |

The events the pixels send were watched in the same runs: PageView, AddToCart and
InitiateCheckout arrive as before; Meta's `SubscribedButtonClick` no longer does.

## What to know about the ad numbers

- **Meta**: page views are also reported by the server for every visitor, so nothing changes
  there. The automatic `SubscribedButtonClick` / `Microdata` events stop appearing in Events
  Manager; if an audience or a custom conversion was ever built on those, set
  `META_PIXEL_AUTO_EVENTS=true` in `.env` (see below).
- **TikTok**: its page views come from the browser pixel only. A visitor who is not from an ad
  and leaves within ten seconds without touching the page is no longer counted as a page view.
  Visitors from TikTok ads are counted exactly as before.
- A "Buy Now" tap has moved to the checkout by the time its AddToCart event is sent, so the
  browser copy of that one event names the checkout page as its address. The server copy names
  the page that was tapped, as before.

## Two switches, if ever needed (no release required)

Add the line to `.env` on the server, then `php artisan optimize:clear`:

- `PIXELS_WAIT_FOR_VISITOR=false` - both pixels start with the page load for everyone again.
- `META_PIXEL_AUTO_EVENTS=true` - Meta's automatic events back on.

## Still open after this release

- **TikTok's own tap listener** is what is left of the tap time: 40-90 ms per tap. It belongs to
  the pixel's automatic click collection (the pixel's configuration on TikTok's side has
  "AutoClick" on). Switched off in a lab run, "Add to Cart" went from 224 ms to 136 ms. It is a
  setting of the pixel in TikTok Events Manager, not something in this code.
- **The Meta gateway error** (`capig.stape.id` answers 422): set up in Meta Events Manager /
  Stape. It no longer happens while the page loads, but it still happens for real visitors.
- Performance 100 also needs the shop's own start-up cut into shorter steps: not in this zip.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.

## After deploy

1. The live bundle is the new one:
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-DIz5BWCj.js`.
2. The page carries the new pixel code:
   ```
   curl -s https://suglow.com/ | grep -o "__pixelStart" | wc -l
   ```
   `3` (before this release: `0`). And:
   ```
   curl -s https://suglow.com/ | grep -o "fbq('set', 'autoConfig', false" | wc -l
   ```
   `1` (before: `0`). `0` on either = run `php artisan view:cache` again.
3. In Chrome on a computer: open the site, press F12 → Network, type `facebook` in the filter,
   reload and **do not move the mouse**. Nothing for about ten seconds, then `fbevents.js`
   appears. Reload again and move the mouse over the page: it appears at once.
4. Meta Events Manager → Test events (or the Meta Pixel Helper extension): open the site, add a
   product to the cart. PageView and AddToCart arrive as before. Same in TikTok Events Manager.
5. The HOME-SPEED checks (`DEPLOY-HOME-SPEED-2026-11-12.md`, "After deploy", steps 2-4), with one
   difference: the bundle name is the one above.
6. Run https://pagespeed.web.dev/ on the home page twice and send me the result.

## Tests (in the clean copy)

- `npm test`: 376 passing (new `pixelStart`, `pixelSnippets`, `pixelTap`).
- PHPUnit, full suite: OK (1339 tests, 10990 assertions); new `PixelStartTest`, and the Meta and
  TikTok pixel tests follow the new loading.
- Chrome, phone-sized, on the live site's data with this build: the table above; layout shift
  still 0, also while scrolling.
