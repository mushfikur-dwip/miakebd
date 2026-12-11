# Incomplete order SMS reminder: design (2026-12-12)

## Intent

Owner, 2026-12-11: "make a system where incomplete order customer get a sms after 5 minute of
incomplete order automatically". Then: "i can modify sms" (the text must be his to change), then
"Yes, build it" to the plan shown in chat.

Why: about 14 website orders a month, and most shoppers leave at the address form. Today the only
follow-up is a Telegram alert to staff after 30 minutes and a phone call. A text while the shopper
still has the phone in hand is the cheapest way to bring the order back.

## Goals

- A shopper who leaves checkout unfinished gets ONE SMS about 5 minutes after their last activity.
- The SMS carries a short link that reopens checkout with the same products, in any browser.
- The owner switches it on/off and edits the text in Settings -> Notification Alert.
- The Incomplete Orders page shows what happened: SMS sent, link opened, ordered afterwards.

## Non-goals

- No discount or coupon in the SMS (owner agreed; it teaches shoppers to abandon).
- No second or third reminder, no WhatsApp, no e-mail, no push.
- The Telegram alert at 30 minutes and the staff call list do not change.
- The link restores products only. Name, phone and address are not prefilled.

## Anti-goals

- A stranger must never be texted repeatedly because someone typed their number.
- A typed wrong number must never expose another person's name or address.
- A shopper who is paying on bKash must not be told their order is unfinished.
- An SMS must never arrive hours late.
- A reminder must never go to someone who has ordered.

## Constraints (from the code as it is)

- `checkout_leads` (one row per browser attempt) already holds phone, basket (`items`), `step` 1-4,
  `status`, `last_seen_at`, `ordered_order_id`. `CheckoutLeadCapture` reuses one open row per phone
  for 7 days. `CheckoutLead::refreshOrdered()` stamps rows whose number has since bought.
- `QUEUE_CONNECTION` is `sync`: timing comes from the scheduler (cron every minute, with
  `ScheduleFallback` driven by traffic when cron is down), never from a delayed job.
- An unpaid gateway order is not `Order::purchase()` (`active != YES`), so a shopper on the bKash
  page still looks "not ordered".
- SMS goes through `SmsManagerService` + `SmsService::gateway()`. Only BulkSMSBD reports a refusal
  (`lastRefusal()`); it answers HTTP 200 either way.
- The storefront basket lives in the browser (`vuex` in localStorage), so the server cannot fill
  it: a page with JavaScript has to.
- New storefront Vue routes must be known to `App\Support\StorefrontPaths` (a test enforces it).
  Numbered throttles need a bucket name (a test enforces it). The public response cache is opt-in
  per route (`cache.public`), so a route without it is never cached.
- Language JSON files repeat keys: new labels are inserted as text, never by a JSON round trip.

## Approaches considered

1. **A scheduled command reading `checkout_leads`** (chosen). Every minute it picks leads idle 5 to
   30 minutes and texts them. Same shape as `checkout-leads:notify` and `reviews:remind`, which are
   already live; survives a dead cron through `ScheduleFallback`; nothing is lost on a restart
   because the state is the row itself.
2. A delayed queue job dispatched from the capture endpoint. Ruled out: the queue is `sync` on this
   host, a delayed job would run inline, and every keystroke-capture would have to cancel and
   re-arm it.
3. A browser timer that asks the server to send the SMS. Ruled out: the shopper who closed the tab
   is exactly the one to reach.

For the link: a server page writing localStorage directly was rejected (it would hand-build the
persisted Vuex shape and break silently when the cart changes); a Vue route that adds the lines
through the cart's own `frontendCart/lists` action is used instead.

## Design

### Who gets the SMS (one query, `CheckoutLeadReminder::candidates()`)

- `open()` (not ordered, not "Not interested") and `status = New` (staff have not touched it);
- `sms_sent_at IS NULL` (one attempt per lead, ever);
- basket not empty (`whereJsonLength('items', '>', 0)`);
- `last_seen_at` between 30 and 5 minutes ago; a lead at step 4 (pressed Confirm Order) only once
  it is 15 minutes idle;
- no other lead on the same phone was texted successfully in the last 7 days;
- no lead on the same phone was marked "Not interested" in the last 90 days;
- oldest idle first, 20 per run.

Then `CheckoutLead::refreshOrdered($candidates)` and anything now ordered is dropped. The per-phone
rules are in SQL so held-back rows never use up the 20.

### Limits

- Shop-wide: at most 20 successful SMS in any rolling hour and 100 in any rolling 24 hours, counted
  from the rows (not a cache counter, which `optimize:clear` at deploy would reset). When a limit
  is reached the run stops, the remaining leads stay unclaimed, and Telegram gets one note per hour.
- Leads that pass 30 minutes idle while held are never texted.

### Sending

- Paused (nothing stamped) when the alert row is missing, its SMS switch is Off, its text is blank,
  or no SMS gateway is enabled.
- Claim first: `UPDATE ... SET sms_sent_at = now, sms_code = <code> WHERE id = ? AND sms_sent_at IS
  NULL`; only the run that changed the row sends. One try per lead.
- After `send()`: a refusal (`lastRefusal()`) or a thrown exception is written to `sms_failure`
  (the refusal text, or `ERROR: <class>`), and Telegram gets one note per hour. A failed SMS does
  not count toward any limit.
- Lock `checkout-leads:sms` (120 s) so cron and the fallback do not run it side by side.

### The message

- Alert row `incomplete_order_reminder_message`, name "Incomplete Order Reminder", SMS On, mail and
  push Off. Default text: `Suglow: Your order is waiting! Complete it in one tap: {link}`.
- Placeholders: `{link}`, `{name}`, `{total}`. A text without `{link}` gets the link appended.
- `{name}`: the shopper's name; "Customer" when blank. When the text itself is plain English and
  the name is not (Bangla letters), "Customer" is used, because one non-English letter turns the
  whole SMS into 70-character parts and doubles or triples its cost. (My call.)
- `{total}`: the saved total without ".00".

### The link

- `https://<site>/c/<code>`, code = 8 characters from the receipt link's 48-letter alphabet
  (no vowels, no look-alikes), unique, stored plain in `checkout_leads.sms_code`. It opens a list
  of products and nothing personal, so it is not treated as a secret; the endpoint is throttled.
- Valid while the lead is open and for 7 days after the SMS.
- Vue route `/c/:code` (`frontend.checkout.restore`, `CheckoutRestoreComponent`). It calls
  `GET /api/frontend/checkout-lead/basket/{code}`, adds every returned line the browser's basket
  does not already hold (`lineInCart`, so the same browser never doubles a quantity), then goes to
  checkout. With nothing to restore and an empty basket it goes home and says the link has expired.
- The endpoint builds lines from the catalogue as it is now, never from the saved prices:
  products through `SimpleProductResource` (what a product card adds), a chosen variation through
  `SimpleProductVariationResource` plus its name path. Dropped and counted as `skipped`: a product
  no longer on sale or out of stock, a variation that no longer exists or has children, a product
  that has variations when the line names none.
- The first successful fetch stamps `sms_clicked_at`. Only a browser running the page gets that
  far, so link-preview robots are not counted.

### Admin

- `CheckoutLeadResource` gains `sms`: `null`, or `{state: sent|failed, at, failure, opened_at}`.
- Each card shows "SMS sent · 3:05 PM", "Opened link", or "SMS not sent: <reason>".
- The summary gains `sms: {sent, opened, ordered}` and the page prints one line with them.
  `ordered` = texted successfully and ordered at or after the SMS.
- Settings -> Notification Alert: the row appears on the SMS tab only, with its own hint line.

### Schedule

- `routes/console.php`: `checkout-leads:sms` every minute, `withoutOverlapping(5)`.
- `ScheduleFallback::tasks()`: `checkout-lead-sms` every 60 s, after the placed-order notifications.
- `checkout-leads:sms --dry-run` lists who would be texted and sends nothing.

## Data

Migration `2026_12_12_000001_add_sms_reminder_to_checkout_leads`:
`sms_code` string(16) nullable unique, `sms_sent_at` datetime nullable indexed, `sms_failure`
string(190) nullable, `sms_clicked_at` datetime nullable; plus the alert row (inserted only when
missing).

## Left to the builder

File layout, exact label wording in en/bn/ar, the look of the restore page (a plain centred
"Getting your basket ready..." card), test names.

## Known limits (to tell the owner)

- "SMS sent" means the SMS company accepted it, not that the phone received it.
- Timing is 5 to 6 minutes with cron running; with cron down it depends on site traffic, and an SMS
  more than 30 minutes late is dropped.
- The link refills products, not the address form.
- A campaign-priced line comes back at today's normal price.
