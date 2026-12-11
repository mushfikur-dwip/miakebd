# Cashiers see the drawer's available cash too — 13 November 2026

Archive: `suglow-CASHIER-DRAWER-2026-11-13.zip`, **built on HERO-STILL**: a clean copy of
`suglow-HERO-STILL-2026-11-12.zip` plus only this release's 5 files. New bundle: `app-CukWfNRS.js`.

**Deploy order:** chain AUDIT → CASH-LOCK → ATTENDANCE → HERO-STILL (live: on 13 November the site
served HERO-STILL's `app-BAx7wMmB.js`) → CASHIER-DRAWER. This zip is HERO-STILL plus 5 files, so
nothing else changes. Never deploy any older zip after this one. ATTENDANCE's two migrations ran
with its deploy; if they did not, run `php artisan migrate --force` after a phpMyAdmin export.

## What the owner asked

After CASH-LOCK (figures locked behind the branch PIN) the owner was asked whether cashier
accounts should see the drawer's available cash too, and answered "Show it to cashiers".

## What changes

- **Cashier accounts** (no "Cash Calculation Balance" permission) now see the same one figure as a
  locked manager: **Cash drawer · Available cash**, at the top of their page, with the line
  "Sales, profit, bKash / Nagad / Recharge balances and totals are shown only to the owner."
- They still see nothing else and **cannot unlock** with the branch PIN (no button; the server
  refuses). Their own entries and counts list as before.
- Trade-off the owner accepted: a cashier now knows what the drawer should hold before counting,
  so their drawer counts are no longer blind.
- Owner / manager view unchanged from CASH-LOCK.

No migrations in this release. No new Composer or npm packages. Nothing to add to `.env`.

## Commands (SSH)

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-CASHIER-DRAWER-2026-11-13.zip && rm suglow-CASHIER-DRAWER-2026-11-13.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-CASHIER-DRAWER-2026-11-13.zip
rm suglow-CASHIER-DRAWER-2026-11-13.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## After deploying

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
must print `build/assets/app-CukWfNRS.js`.

```
curl -s -o /dev/null -w "%{http_code}\n" -X POST -H "Accept: application/json" https://suglow.com/api/admin/cash-calculation/unlock
```
`401` = deployed; `404` = routes not re-cached (run `php artisan route:cache` again).

In the admin: a cashier account opens Cash Calculation on "Cash drawer · Available cash" with no
unlock button; an owner / manager account sees the same figure plus "Unlock with branch PIN".
