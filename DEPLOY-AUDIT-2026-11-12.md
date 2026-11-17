# Security, bug, storefront and SEO audit — 12 November 2026

Archive: `suglow-AUDIT-2026-11-12.zip`, **built on PIXEL-LATE**: a clean copy of
`suglow-PIXEL-LATE-2026-11-12.zip` (sha256 21ffba05...6160), which contains
`suglow-HOME-SPEED-2026-11-12.zip`, which is built on `suglow-WEBSITE-PACKING-2026-11-11.zip`
(live when this was written — the site served `app-DbCbTInK.js`). New bundle: `app-DB-S2RXu.js`,
stylesheet `app-DeSCzAEa.css`.

**Deploy order:** WEBSITE-PACKING (live) → HOME-SPEED → PIXEL-LATE → AUDIT. This zip contains
HOME-SPEED and PIXEL-LATE, so **deploying this one alone does all three** — their notes
(`DEPLOY-HOME-SPEED-2026-11-12.md`, `DEPLOY-PIXEL-LATE-2026-11-12.md`) are in this zip. Never
deploy PIXEL-LATE, HOME-SPEED, WEBSITE-PACKING or any older zip after this one. The employee
attendance release is built on this zip and comes after it.

No migrations. No new Composer or npm packages. Nothing has to be added to `.env`.

## Before you deploy (two minutes)

1. **Payment gateways.** After this release only cash on delivery, the wallet (credit), bKash and
   SSLCommerz can settle an order. Admin → Payment Gateways: if anything else is switched ON, it
   disappears from checkout and its callbacks stop settling. Today only cash on delivery, wallet
   and bKash are on, so nothing changes.
2. **Staff roles you created by hand.** Some actions now need the edit tick instead of the view
   tick (table below). The three built-in roles (Admin, Manager, POS Operator) lose nothing.
3. Admin → Settings → Languages: every language code must be letters, digits, `-` or `_`
   (en, bn, ar are fine). A row with any other code can no longer be edited or deleted from the admin.

## What changes

### Security
- **Language editor could write PHP into the site** (HIGH) and a crafted language code could delete
  folders outside `lang/` (HIGH). Values are now written as data and parse-checked; codes are
  validated; the delete helper refuses anything outside `lang/`.
- **Payment callbacks.** Only gateways that verify the payment with the provider and bind it to the
  order may settle an order (cash on delivery, wallet, bKash, SSLCommerz). A forged "success" link
  for any other gateway leaves the order unpaid. SSLCommerz now checks amount, currency and that
  the bank transaction belongs to this order. A replayed success link no longer re-sends the mails
  and SMS. A payment-session token only works at the gateway that issued it.
- **An order already placed as cash on delivery (or paid) cannot start a second payment.**
- **Public API.** A switched-off product, an array where a number was expected, or a huge
  `per_page` answered a 500; they now answer 404 / 422. Database error text is no longer shown to
  visitors. The public response cache can no longer be flooded with invented addresses, and expired
  cache rows are pruned nightly.
- **Staff permissions** (see the table): writes that were guarded by a view permission now need the
  edit permission; a staff member without the Admin role cannot give anyone more rights than they
  hold, cannot edit the owner, the Admin role or their own role, and (when assigned to branches)
  cannot reach colleagues, stock adjustments or orders of other branches. The POS Orders screen
  shows till sales only. A password set by staff signs that account out everywhere.
- **Customers.** A deactivated account or a changed password is signed out on every device. A guest
  "claim" can never take over a staff account. A phone-code password reset no longer makes the
  browser a trusted staff device. Changing the email clears its verified mark. Email codes expire
  like phone codes. The code-guess limit follows the real phone number, not how it was typed.
- The login cookie is `Secure` everywhere except local development. `/storage/...` with a broken
  path answers 404 instead of 500. Excel product import cleans HTML like the product form does.
- During a cron outage one page view runs at most one overdue job (it used to run all nine).

### Money and orders
- The saved cart re-prices itself when a price or offer changed, instead of failing at Confirm Order
  for that shopper forever. Lines that can no longer be bought are marked.
- The payment step restored by the browser's Back button can no longer place the order twice.
- Till: a zero, negative, blank or fractional quantity is refused.
- An order paid entirely from the wallet earns no cashback. The per-customer coupon limit is locked
  while an order is being placed. A review takes at most five photos.
- A new checkout no longer deletes the customer's previous draft while a payment for it is in
  flight. Abandoned drafts older than three days are removed by a new daily job
  (`orders:sweep-drafts`, at most 500 per run; drafts carrying wallet money or a payment are never
  touched).
- A switched-off product scanned at the till shows "not found" instead of a server error.

### What shoppers will see (design calls made in this release)
- Product page: a short "Added" state and press feedback on Add to Cart / Buy Now; when an option
  is missing the buttons say "Choose an option first" and bring the options into view; three short
  lines under the buttons (cash on delivery, delivery, authenticity and returns — no amounts);
  "(N reviews)" opens the reviews.
- The two buy buttons have the same 44px rounded shape on the product page and on product cards
  (the product page pair used to be a 48px rectangle; a card is about 8px taller).
- Listing: an empty search or filter says what was searched and offers "Clear filters"; a failed
  load says so with "try again"; the phone filter drawer has a fixed footer "Show N products /
  Clear all".
- Cart and checkout: cart lines link to their product; the coupon box is shown to visitors too and
  keeps the typed code until the quick account step; no checkout button under an empty cart; the
  empty cart drawer has a way on; the order page says what happens next.
- Home page carousels show real stock, so a sold-out product now reads sold out there.
- Motion: cart drawer and menus open in 200-260 ms instead of 500 ms; product cards lift only for a
  mouse; quantity buttons and the wishlist heart give feedback; everything is off when the phone
  asks for reduced motion. One FAQ style on home, product and collection pages (the home FAQ answer
  text is slightly smaller on desktop).
- Accessibility: footer headings in order, sizes on logos / flags / empty-cart art, darker text on
  the pale brand background, blank icons replaced.

### SEO and AI visibility
- Product structured data no longer publishes the grey placeholder as the product photo (it did for
  about two thirds of the catalogue), carries a price range for products with options, a
  modification date, and the rating where reviews exist. `priceValidUntil` only for a real offer.
- Category, brand and collection pages list their products with image, brand and price; the
  `/product`, `/brands`, `/offers` and `/most-popular` pages have their own structured data.
- New pages: `/page/return-policy`, `/page/delivery-charges-and-time`,
  `/page/authenticity-guarantee` (each with questions and answers), and
  `/best/<type>-for-<concern>` pages where at least the usual number of products match both.
  Concern pages match on more than the product name.
- Sitemap: real modification dates, `/brands` and `/flash-sale` added. robots.txt: the sort / page
  size / filter rules in every crawler group. hreflang: `en` and `x-default` only (the `bn` entries
  pointed at the same English page). `/public/...` addresses answer 301 to the real address.
- The AI product feed takes the brand from the product name when the product has none, and logs
  which products it left out and why. Link previews can use a 1200x630 card (after the optional
  command below).
- Moving between listings inside the app no longer rewrites the canonical link of
  `/korean-skincare`, `/japanese-skincare` and the new `/best/...` pages to an address that 404s.

## Permission ticks for hand-made roles

| Ability (admin screen) | Needed before | Needs now |
|---|---|---|
| Add a product video | products_show | products_create |
| Edit / delete a product video | products_show | products_edit / products_delete |
| Save a product's SEO tab | products_show | products_edit |
| Add / edit an administrator's address | administrators_show | administrators_edit |
| Delete an administrator's address | administrators_show | administrators_delete |
| Reset an administrator's password or photo | administrators_show | administrators_edit |
| Add / edit a customer's address | customers_show | customers_edit |
| Delete a customer's address | customers_show | customers_delete |
| Reset a customer's password or photo | customers | customers_edit |
| Add / edit an employee's address | employees_show | employees_edit |
| Delete an employee's address | employees_show | employees_delete |
| Reset an employee's password or photo | employees | employees_edit |
| Add / edit / remove a campaign's products | campaigns_show | campaigns_edit |
| Add / remove a promotion's products | promotions_show | promotions_edit |
| Add / remove a product section's products | product-sections_show | product-sections_edit |

Not ticks, and not bugs: only the owner (user 1) can edit or reset the owner; a staff member who
is not an Admin cannot edit a colleague whose role has a permission they lack, nor (when assigned
to branches) a colleague who shares no branch with them — a colleague with **no** branch counts as
working everywhere, so a branch manager cannot edit them; a branch-assigned staff member cannot
open another branch's stock adjustment.

## Deploy on the existing server

One click (site back up at the end even if a step fails):

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-AUDIT-2026-11-12.zip && rm suglow-AUDIT-2026-11-12.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

Then the content commands (the site is already up; a few minutes):

```
cd ~/domains/suglow.com/public_html && php artisan seo:trust-pages && php artisan seo:generate && php artisan sitemap:generate && php artisan seo:llms && php artisan feeds:products && php artisan indexnow:submit --all
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-AUDIT-2026-11-12.zip
rm suglow-AUDIT-2026-11-12.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
php artisan seo:trust-pages
php artisan seo:generate
php artisan sitemap:generate
php artisan seo:llms
php artisan feeds:products
php artisan indexnow:submit --all
```

`composer dump-autoload` is required (new classes); never `scripts/deploy.sh`. No `migrate`.

Optional, once, at a quiet hour (15-30 minutes, about 50 MB of disk): the wide link-preview image
for every product photo.

```
php artisan media-library:regenerate "App\Models\Product" --only=social --only-missing --force
```

Optional, once: clear the backlog of abandoned drafts now instead of waiting for the nightly job.

```
php artisan orders:sweep-drafts
```

## After deploy

Use plain `curl -s` (no `-A`): a curl with a browser User-Agent is counted as a visitor.

1. The live bundle is the new one:
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-DB-S2RXu.js`.
2. The home-speed and pixel releases inside this zip are live:
   ```
   curl -s https://suglow.com/ | grep -o "__pixelStart" | wc -l
   ```
   `3`. And `curl -s https://suglow.com/ | grep -o "fbq('set', 'autoConfig', false" | wc -l` → `1`.
   After one visit to the home page in a browser:
   ```
   curl -s https://suglow.com/ | grep -o '"frontend/[^"]*":{' | wc -l
   ```
   up to `12` (`1` = the API cache is still cold; visit the home page and try again). This also
   proves the new cache keys and the home page read the same copies.
3. `/public/` addresses are redirected:
   ```
   curl -sI https://suglow.com/public/product | grep -i -E '^HTTP|^location'
   ```
   `301` and `location: https://suglow.com/product`.
4. robots.txt was replaced:
   ```
   curl -s https://suglow.com/robots.txt | grep -c '^Disallow: /\*?\*sort='
   ```
   `16`.
5. The new pages exist (after `seo:trust-pages` and `seo:generate`):
   ```
   curl -s -o /dev/null -w '%{http_code}\n' https://suglow.com/page/return-policy
   ```
   `200`. And `curl -s https://suglow.com/sitemap.xml | grep -c -E '(brands|flash-sale)</loc>'` → `2`.
6. Place one cash-on-delivery test order on a phone and open POS → sell one item: both must work
   exactly as before.
7. Log in as a branch manager: the POS Orders screen lists till sales only, and resetting a
   cashier's password still works.

## Decisions for the owner

- **Delivery charge.** The site states Tk 130 in one place and Tk 50 / 95 / 120 in another, and the
  new delivery page makes both easy to find. Say which is right.
- **Wallet money on abandoned checkouts.** A draft partly paid from the wallet holds that money
  until the customer's next checkout. The clean-up job leaves such drafts alone; refunding them
  automatically is a separate decision.
- **bKash decline messages.** A real decline ("insufficient balance") now reads "Something wrong."
  to the shopper, because gateway text is no longer printed. A short list of safe messages can be
  allowed if you want them back.
- **Concern pages.** Run `php artisan seo:generate --dry-run` first if you want to see which
  products land on which concern page before it is written.
- **Product photos and brands.** About 1,050 of 1,553 products have no real photo and many have no
  brand. That is data entry, and it is now the biggest thing holding the shop back in Google
  Shopping and the AI feeds.

## Found, not fixed in this release

- The till's single-product lookup has no permission of its own (any signed-in staff member can
  read any product). Changing it would change who can scan.
- Phone numbers are stored in more than one format (signup, guest checkout): needs a data
  clean-up plan first.
- Changing the email or phone on the profile does not ask for the current password (the app must
  be changed first, then the server).
- The product listing still loads every matching product to build its filters (slow on large
  categories).
- Smaller product images for Google's image results need a full regeneration of the photo library.
- Bangla versions of the generated SEO pages; an admin screen showing which products the feeds
  leave out.
- Not audited: the admin order, catalogue and report screens beyond what the fixes touched, the
  Excel exports, and the 20 payment gateways that are switched off (keep them off).

## Tests (in the clean copy)

- `npm test`: 516 passing.
- PHPUnit, full suite: OK (1619 tests, 11995 assertions).
- Every group of fixes was written test-first by one agent and re-checked by a second one.
- Chrome, phone-sized, with this build on the live catalogue's data (read-only): home, listing and
  filters, product page, cart, checkout cart step.
