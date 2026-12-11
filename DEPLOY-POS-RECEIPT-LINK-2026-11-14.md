> **DO NOT DEPLOY THIS ZIP (retired 2026-11-14).** It was never deployed and was replaced the same day by POS-RECEIPT-LINK-V2 (built on it), which adds the "SMS not sent" flag for a message the SMS company refused. The zip itself is in `old-releases-do-not-deploy`. Deploy only the newest zip in the project folder (on 14 Nov: `suglow-POS-RECEIPT-LINK-V2-2026-11-14.zip`) and read `DEPLOY-POS-RECEIPT-LINK-V2-2026-11-14.md`. The description below is kept as history.

# Deploy: the till's SMS ends in a private receipt link that destroys itself after 3 days (2026-11-14)

Zip: `suglow-POS-RECEIPT-LINK-2026-11-14.zip`

Built on `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`, which the site was serving
when this was written (bundle `app-lLRWC5Nl.js`). Every other file is the same
as in that zip. Deploy only this zip, and never an older zip after it.

**Before you deploy: export the database in phpMyAdmin.** This release adds one
table and rewrites the wording of one message.

## What it adds

After a sale at the till, a customer saved with a name and a phone number gets
one SMS:

    Thanks for shopping at Suglow RAMC at 07:47PM on 14-11-2026. Invoice: 1411261234, TK.773, Details: https://suglow.com/r/Xk7mQp2wRt9bHc4N

- **Details** opens the customer's receipt: every product with its quantity and
  price, the subtotal, discount and total, and how it was paid.
- The page does **not** print the "Receipt footer text" from Settings -> Site
  (the exchange / refund wording). That stays on the paper receipt only.
- The link works for **3 days** from the sale, to the minute. After that it
  shows "This receipt link is closed" and is destroyed for good.
- **The history stays.** The sale is untouched in POS Orders. Its page there has
  a new box, "Receipt link (SMS)": when the SMS went and to which number, until
  when the link opens, how many times it was opened, and when it was destroyed.
- It is the "POS Order Message" you already have (Settings -> Notification Alert
  -> SMS). Its switch is left exactly as you have it; only its wording changes.
- The walking customer is never texted, as before.

## How nobody can see another customer's receipt

- The link ends in 16 random characters, not a number that counts up. There are
  about 794,000,000,000,000,000,000,000,000 possibilities; changing one
  character opens nothing.
- The website does not keep the link. It keeps only a scrambled fingerprint of
  it, so even a copy of the database cannot be turned back into a link. Nobody
  in the admin panel can see or re-create a customer's link either.
- The receipt page is a page on its own, not a page of the shop: no Facebook or
  TikTok pixel, no cookie, no script, nothing loaded from another website. So
  the address is never passed on to anyone. It is never cached and never
  listed by Google.
- The page shows the purchase only: no phone number, no address, no e-mail.
- Every link that should not open - wrong, changed, older than 3 days - gets
  the same "closed" page, so nobody can learn which links exist. An address
  that only looks like a receipt link (`/R/...`, `//r/...`) gets it too, and
  never the shop's normal "page not found" page with its pixels.
- One computer may ask for at most 60 receipt pages a minute.
- If something fails while a receipt is opening, no part of the link is written
  to the server's log file.
- A sale you reversed shows "This sale was cancelled", so its link cannot be
  shown as a valid receipt.
- If the SMS could not be handed to the SMS company, the link is destroyed at
  once.

What it cannot do: a link is like the paper receipt. Whoever holds the SMS -
the customer, or someone they forward it to - can open it during those 3 days.

## What you do after the deploy

1. **Settings -> Notification Alert -> SMS -> POS Order Message.** The box now
   reads:

       Thanks for shopping at {shop} at {time} on {date}. Invoice: {order}, TK.{total}, Details: {link}

   Make sure its switch is **On** and press **Save**. (If it was Off before, no
   SMS is sent until you switch it on.)
2. You may change the wording. The words it understands are listed under the
   box: `{name}` `{order}` `{total}` `{shop}` `{time}` `{date}` `{link}`.
   - Keep `{link}` as the **last** thing in the message, with nothing after it.
     Phones often take a full stop that follows a link as part of the link.
   - Keep it in English letters and under 160 characters, or each message costs
     two or three SMS. As shipped it is 136 characters with a branch called
     "RAMC"; every extra letter in a branch's name adds one.
   - Without `{link}` the SMS is sent as before and no link is made.
3. Ring up one small sale to a customer saved with **your own** number.

`{shop}` is the shop name and the branch of the sale ("Suglow" + the branch
name). A branch whose name already contains "Suglow" is not said twice. If a
branch's name would make the message longer than 160 characters, that message
says "Suglow" alone, so it still costs one SMS.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.

`migrate` runs two migrations: `2026_11_14_000001_create_pos_receipt_links_table`
(the history table) and `2026_11_14_000002_use_receipt_link_in_pos_order_message`
(the new wording; the wording it replaces is written to `storage/logs/laravel.log`).

Never `config:cache`, `optimize` or `storage:link` on this server. No new
package, no `.env` change.

## Checks after the deploy

1. The site serves this release's script (it should print
   `build/assets/app-D9xbcHqT.js`):

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. The receipt page is live. This made-up link must answer `404` and `1`
   (before the deploy the second line prints `0`):

       curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/r/BCDFGHJKMNPQRSTV
       curl -s https://suglow.com/r/BCDFGHJKMNPQRSTV | grep -c "This receipt link is closed"

3. It sets no cookie and is never stored. This must print `no-store`,
   `no-referrer` and `noindex` lines and **no** `set-cookie` line:

       curl -s -I https://suglow.com/r/BCDFGHJKMNPQRSTV | grep -i -E "cache-control|referrer-policy|x-robots-tag|set-cookie"

4. The hourly clean-up answers (on the server, over SSH):

       php artisan receipts:destroy-expired

   It prints `Destroyed 0 expired receipt link(s).` It runs by itself every
   hour; you never need to run it.
5. After your test sale: the SMS arrives, its link opens your receipt, and
   POS Orders -> that sale shows the box "Receipt link (SMS)" with **Open** and
   "Opened 1 time(s)". If no SMS arrives, look for the line
   `BulkSMSBD SMS request completed` in `storage/logs/laravel.log`: it holds the
   SMS company's answer.

## Good to know

- "SMS sent" in the history means the message was handed to the SMS company.
  The website cannot see whether the phone received it.
- "Opened 2 time(s)" counts people. A chat app that fetches the link by itself
  to draw a preview (when the customer forwards the SMS) is not counted.
- If the website cannot read a receipt for a moment, the page says "This
  receipt cannot be shown right now" and opens on the next try. It never says
  "closed" for a link that is still good.
- A link destroys itself 3 days after the sale even if it was never opened.
  It stops working on the minute; what is left of it on the website is erased
  by the hourly clean-up, so the "Destroyed" time in the history can read up
  to an hour later than the 3 days.
- Till purchases are still not listed in the customer's own account on the
  website (that has always been so). The history is in the admin.
- To go back: the previous zip is `old-releases-do-not-deploy/suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`.
  The new table can stay; put the old wording back in Settings.

## What was tested

- Script tests: 575 of 575 passed (8 new).
- Server tests (PHPUnit, in the clean copy this zip was made from): 1762 tests,
  13,526 assertions, all passed. 38 are new. They pin, among other things:
  the link's shape and that no two are alike; that only a fingerprint is
  stored; the receipt shows every product and quantity and nothing of the
  customer's contacts; one link never shows another sale; a guessed or changed
  link opens nothing; the link opens in the last second of its 3 days and is
  destroyed the second after, while the sale stays; the hourly clean-up; the
  page sets no cookie, loads nothing and runs none of the shop's tracking, also
  with cached routes as on the live site; the 60-a-minute limit; the SMS wording
  and that it fits one SMS; that a failed SMS destroys its link; the history in
  the admin without the secret.
- The safety of the page was also checked the other way round: with its
  isolation taken out on purpose, three tests failed (cookies appeared).
- The receipt page was opened in a real browser, phone and desktop width,
  served with the exact security headers the server sends: a normal receipt,
  a long one (Bangla product name, discount, split payment), a cancelled sale,
  the "closed" page and the "try again" page. No errors, no cookies.
- A second, independent review looked for ways to see someone else's receipt
  and found none. It did find four weaknesses around it, all fixed in this zip:
  part of a link could reach the server log if the database failed at that
  moment; `/R/...` and `//r/...` addresses fell through to the shop's own
  page; chat-app link previews were counted as the customer opening; a long
  branch name could cost two SMS. One is left as it is and described above:
  "SMS sent" cannot tell whether the SMS company really delivered it.
- Not done: no real SMS was sent (the tests use a stand-in), so the first real
  one is your test sale. The tests run on SQLite; the MySQL side was reviewed,
  not run. The "Receipt link (SMS)" box on the sale's page and the hint under
  the message box were not opened in a browser (their wording and logic are
  tested, and they are built like the box above them).
