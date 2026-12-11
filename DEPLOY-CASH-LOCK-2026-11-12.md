# Cash Calculation figures locked behind the branch PIN — 12 November 2026

Archive: `suglow-CASH-LOCK-2026-11-12.zip`, **built on AUDIT**: a clean copy of
`suglow-AUDIT-2026-11-12.zip` plus only this release's files. New bundle: `app-Ddh5o9hV.js`.

**Deploy order:** AUDIT is inside this zip, so **deploying this one alone does AUDIT, PIXEL-LATE
and HOME-SPEED too** — read `DEPLOY-AUDIT-2026-11-12.md` (in this zip) for its two-minute checks
first. Never deploy AUDIT, PIXEL-LATE, HOME-SPEED or any older zip after this one. The employee
attendance release must be built on this zip and deployed after it.

No migrations. No new Composer or npm packages. Nothing to add to `.env`.

## What the owner asked

"In cash calculation, total sales and portfolio — everything keeps locked, only show how much is
available in the cash drawer, but with the branch PIN can see."

## What changes

- **Locked by default.** Anyone with the "Cash Calculation Balance" permission (owner, Admin,
  Branch Manager) now opens the page on one figure: **Cash drawer · Available cash** (what the drawer
  holds right now). Today's sale, profit, the month, card / MFS, the bKash / Nagad / Recharge
  balances, the grand total, every count's expected amount and difference, the watch list, the
  earlier days and the transaction history are all hidden. The record buttons (Count all cash, Add
  money, Withdraw, Transfer, agent cash-in / cash-out / recharge) work as before.
- **Unlock with the branch PIN** (the same PIN as Withdraw; 51920 if it was never changed): the
  "Unlock with branch PIN" button opens everything **for 10 minutes, on that screen only**. A green
  bar shows when it locks again, with a "Lock now" button. It locks again after 10 minutes, on a
  reload, on leaving the page, and when switching to another branch (each branch opens with its
  own PIN).
- **Enforced by the server**, not just hidden on the screen: until the PIN is typed the API does
  not send the figures at all. The unlock is a signed 10-minute note tied to that person and that
  branch and kept only in that browser tab — unlocking on the owner's phone does not open the shop
  computer, even when both are signed in to the same account.
- **Wrong PINs** are logged and count towards the existing PIN lock (5 wrong per person or 10 per
  branch in 15 minutes lock every PIN action), and appear in the watch list's "Wrong PIN" box.
- **Cashiers** (no balance permission) see exactly what they saw before: no figures, not even the
  drawer amount, so their counts stay blind; they cannot unlock.
- Copies of the page kept in the browser from before this release (they held the figures) are
  deleted on first open.

## Commands (SSH)

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-CASH-LOCK-2026-11-12.zip && rm suglow-CASH-LOCK-2026-11-12.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-CASH-LOCK-2026-11-12.zip
rm suglow-CASH-LOCK-2026-11-12.zip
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
must print `build/assets/app-Ddh5o9hV.js`.

```
curl -s -o /dev/null -w "%{http_code}\n" -X POST -H "Accept: application/json" https://suglow.com/api/admin/cash-calculation/unlock
```
`401` = deployed (signed-out request refused); `404` = routes not re-cached (run
`php artisan route:cache` again).

In the admin: Cash Calculation should open on "Cash drawer · Available cash" with the unlock
button; the branch PIN shows everything with the green "locks again at …" bar.
