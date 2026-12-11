> **DO NOT DEPLOY THIS ZIP (retired 2026-12-11).** It was never deployed. suglow-ADD-ORDER-OFFERS-2026-12-11.zip is built on it and contains all of it (the cash fix, the mascot, the AI Helper page and MASCOT-AI's three migrations). Deploying this one after ADD-ORDER-OFFERS would take the Add Order % discount, campaign prices and coupons out of the bundle again. The commands below are kept only as a record; use DEPLOY-ADD-ORDER-OFFERS-2026-12-11.md. Everything else here - what the release changes, "Then, in the admin", "Known limits" - still applies after that deploy. Deploy this zip again only to undo ADD-ORDER-OFFERS.

# Deploy: an entry typed again after "No answer from the server" is not saved twice (2026-12-07)

Zip: `suglow-CASH-RESEND-2026-12-07.zip`, built on `suglow-MASCOT-AI-2026-12-06.zip`
(which was not deployed: on 2026-12-07 the live bundle is still `app-DBgiWhez.js` and
`/api/admin/adviser` answers 404). New bundle: `app-DDhQEdtF.js`. No new migration of its own, no new
package, no PHP file changed.

**Deploy THIS zip only, instead of MASCOT-AI.** It contains all of MASCOT-AI, MASCOT-STAGE-1,
RECEIPT-WORDING and E-RECEIPT. Never deploy an older zip after it.

**Because MASCOT-AI was never deployed, this deploy also brings the mascot and the AI Helper page,
switched OFF,** and its three migrations run now. After the deploy the shop looks exactly as before.
What the mascot is and what to do with it afterwards: `DEPLOY-MASCOT-AI-2026-12-06.md`, sections
"What this release changes", "Then, in the admin" and "Known limits". Those still apply as written.

## What the owner reported

2026-12-07, a photo from the RAMC branch: Add money (Cash drawer, 120, Opening balance) showing
"No answer from the server. Nothing is lost - tap again; it will not be saved twice." Asked: "why this
error comes". Then, offered and accepted ("Yes, fix it"): make the same entry typed again after closing
the box safe from being saved twice too.

Why the message came: the till's browser sent the save and got no reply within 30 seconds. The page
behind the box had the same trouble ("... the figures from 9:04 PM"), so that computer could not reach
the server at that minute. The save itself is light on the server (one lock, one read, one row; no SMS,
no Telegram). Whether the branch's line or the hosting dropped cannot be told from the photo.

## What was wrong

The promise "it will not be saved twice" rests on a one-time key sent with the save: the server answers
a second copy with the same key from the first save. That key lived inside the open box. Closing the
box and typing the same entry again, or reloading the page, made a new key, so if the first try had
reached the server after all, the 120 was added a second time.

## What this release changes

- **The key outlives the box.** A save that got no answer (or the host's own error page, 500 and up) is
  remembered in that browser for 15 minutes, the time the server keeps the first answer. The same entry
  typed again in that time - box closed and opened, page reloaded, another tab - is sent with the same
  key and is not saved twice. "The same entry" = the same branch, account, amount, note, number and
  reference; the PIN does not count, so a retyped PIN is still the same save.
- **What is kept in the browser** is a short fingerprint of the entry, the key and the time. Never the
  PIN, the note, the amount or a customer's number.
- **A notice instead of the tick when nothing was saved this time.** If the answer comes from the first
  try, the cash page now says "Already saved by the first try - it was not saved twice. If this is
  another new entry, save it once more." (Bangla: "প্রথমবারেই সেভ হয়ে গিয়েছিল - দুইবার সেভ হয়নি। এটি আলাদা
  নতুন এন্ট্রি হলে আরেকবার সেভ করুন।") and shows no green tick. Before, it showed the tick as if a new
  entry had gone in, so a second entry that really was a new one (the next customer's Recharge 50) could
  be swallowed without anyone seeing it. That could already happen inside an open box; it is closed too.
- The same helper sends Withdraw, Transfer, the bKash / Nagad / Recharge rows, a till sale's Reverse and
  method change, and Add Order. They get the longer-lived key as well. Only the cash page shows the new
  notice; the others show their usual success with the first save's result.

Files: `resources/js/components/admin/cashCalculation/cashHttp.js`, `CashActionModalComponent.vue`,
`CashMfsQuickComponent.vue`, `cashCalculationText.js`; test `tests/js/cashResend.test.js`.

## Steps

Before: phpMyAdmin -> Export (the three MASCOT-AI migrations add six tables and one sidebar row).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-CASH-RESEND-2026-12-07.zip
    php artisan down
    unzip -o suglow-CASH-RESEND-2026-12-07.zip
    rm suglow-CASH-RESEND-2026-12-07.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print three lines ending in DONE:
`2026_12_05_000001_create_adviser_daily_counts_table`, `2026_12_05_000002_add_ai_helper_menu`,
`2026_12_06_000001_create_adviser_ai_tables`.
`seo:llms` is there because every zip brings its own stale copy of `public/llms.txt`.

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-CASH-RESEND-2026-12-07.zip ] && php artisan down --retry=60 && unzip -o suglow-CASH-RESEND-2026-12-07.zip && rm suglow-CASH-RESEND-2026-12-07.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-DDhQEdtF.js` (it was `app-DBgiWhez.js`).

    curl -s https://suglow.com/build/assets/cashHttp-5Wp9pUQ9.js | grep -c cash_unanswered_saves

`1` = the cash fix is live (before this release: `0`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/adviser/ai

`401` = the routes are re-cached (before: `404`).

    curl -s https://suglow.com/api/frontend/adviser/faq

`{"data":[]}` = the migrations ran.

## Then, at the tills

**Reload the admin page once on every till computer (F5).** A till that has had the page open since
before the deploy keeps the old code until it is reloaded.

Nothing else to switch on. The next time "No answer from the server" shows: tap Save again, or close
the box and type the entry again within 15 minutes on the same computer. Either way it is saved once.

## Known limits

- Same browser, same computer, same login, 15 minutes. An entry typed again on another computer or
  phone, by another user, or later than that, is a new save: look at the history list first.
- The entry must be typed the same. "Opening balance" and "opening" are two different notes, so two
  saves. The note buttons (Opening balance, Agent commission) give the same text every time.
- A count was never at risk: it moves no balance.
- The notice depends on a mark the server puts on a repeated answer (`X-Idempotent-Replay`). If the
  hosting ever dropped that mark, the page would show the tick as before; the entry would still be
  saved once.
- Not clicked through on the live shop: a lost answer cannot be produced there on demand. Checked by
  tests against a stand-in for the server's key rule, and with the real axios library over a real local
  connection (new save, repeated answer, unreachable server).

## To undo

Deploy `suglow-MASCOT-AI-2026-12-06.zip` again (old-releases folder) with its own commands: the cash
page is as before, the mascot stays as deployed. To go back before the mascot as well:
`suglow-RECEIPT-WORDING-2026-12-05.zip`, see the MASCOT-AI note's "To undo".

## Tests

Run on 2026-12-07 in the project tree, which equals MASCOT-AI plus this release's files: `npm test` 989
tests, 0 failed (977 before, 12 new in `tests/js/cashResend.test.js`); PHPUnit 2498 tests, 21895
assertions, 0 failed, 2 skipped (as before; no PHP file changed).

The 12 new tests play the server's own key rule and count what was really saved: the entry typed again
after the box was closed, after a reload, after the host's error page, with a refusal in between and
with a retyped PIN is saved once; once answered, the same entry again is a second entry; nothing of the
entry or the PIN is in what the browser keeps; keys older than 15 minutes are cleared; a damaged list in
the browser cannot stop a save; a repeated answer shows the notice and no tick, in the box and in the
bKash / Nagad / Recharge rows; the notice exists in English and Bangla. Eleven of them were written
first and seen failing on the old code ("2 !== 1": the entry saved twice); the twelfth came with the
last hardening.

