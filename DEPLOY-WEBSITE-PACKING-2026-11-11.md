# Website orders take stock from a packing branch — 11 November 2026

Archive: `suglow-WEBSITE-PACKING-2026-11-11.zip`, **built on COOKIE-SWITCH**: a clean copy of
`suglow-COOKIE-SWITCH-2026-11-10.zip` (sha256 2d138841...a002), which is itself built on
`suglow-MANUAL-ORDERS-2026-11-10.zip` (live, bundle `app-BxZ3Q3G0.js`, checked 11 Nov). Every other
shipped file is byte-identical to COOKIE-SWITCH. New bundle: `app-DbCbTInK.js`.

**Deploy order:** MANUAL-ORDERS (live) → COOKIE-SWITCH → WEBSITE-PACKING. This zip contains
COOKIE-SWITCH, so deploying it alone also does the cookie pop-up switch. Never deploy COOKIE-SWITCH,
MANUAL-ORDERS or any older zip after this one.

Unfinished work in progress on this computer (employee attendance, a code audit) is **not** in this
zip. Their releases must be built on this zip.

No new migrations, no new Composer packages. `php artisan migrate --force` is kept in the steps
only in case the Add Order columns were not migrated yet; it prints "Nothing to migrate" otherwise.

## What changes

- Everything in COOKIE-SWITCH (the admin on/off switch for the storefront cookie pop-up) — see
  `DEPLOY-COOKIE-SWITCH-2026-11-10.md`, also in this zip. Nothing to click after deploy for it.
- **Stock page: "Website delivery orders take stock from: [branch]"** (a bar under the Stock
  header, for anyone with the Stock permission; no PIN — it cannot let the shop sell more).
  Until a branch is chosen nothing changes: website orders keep using the whole-shop pool.
- Once a branch is chosen, a website **delivery** order's items come off that branch when its
  stock becomes final: cash on delivery confirmed, an online payment completed, or the wallet
  charged.
  - **Pick-up orders**: unchanged — they come off the branch the customer picks up from.
  - **Orders typed in with Add Order**: unchanged — they come off the branch chosen on the form.
- **The website still sells what the whole shop holds** (owner's choice, 10 Nov: "take it from
  RAMC anyway"). If the packing branch is short of an item the other branch has, the order still
  goes through; that branch goes below zero and the line is marked billed beyond stock until you
  record a transfer on the Stock page. An order is refused only when the whole shop is short, as
  before.
- Cancelling or rejecting the order gives the units back to the packing branch.
- **Back office only**: customers never see the packing branch. The order itself still names no
  branch, so who can see it in the admin does not change. The customer's order data no longer
  carries any branch at all (it was never shown, now it is not sent either). The admin order
  page shows "Packed at", and the shop Telegram message has a "Packed at" line.
- Website orders placed before you choose a branch stay on the whole-shop pool ("Unassigned" on
  the Stock page); nothing is moved.

## Deploy on the existing server

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-WEBSITE-PACKING-2026-11-11.zip && rm suglow-WEBSITE-PACKING-2026-11-11.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-WEBSITE-PACKING-2026-11-11.zip
rm suglow-WEBSITE-PACKING-2026-11-11.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

## After deploy

1. The live bundle is the new one:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-DbCbTInK.js`.
2. The new route exists:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -X POST -H "Accept: application/json" https://suglow.com/api/admin/stock/online-packing
   ```
   `401` = deployed (it needs a login). `404` = run `php artisan route:cache` again.
3. Admin → Stock (Ctrl+F5 once): under the header choose the packing branch in **Website delivery
   orders take stock from**. A green "Saved" message confirms it.
4. After the next website cash-on-delivery order: that product's count at the packing branch is
   lower on the Stock page; the order page shows "Packed at: <branch>"; the Telegram message has
   "Packed at". The customer's own order page shows no branch.

## Tests (in the clean copy)

- `npm test`: 310 passing (new `onlinePacking.test.js`; COOKIE-SWITCH tests included).
- PHPUnit: see the hand-off message for the full-suite count; new `OnlinePackingTest` (14) and a
  Telegram test.
