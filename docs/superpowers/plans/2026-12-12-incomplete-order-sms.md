# Incomplete Order SMS Reminder Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Text a shopper once, about 5 minutes after they leave checkout unfinished, with a short link that reopens checkout with the same products.

**Architecture:** A per-minute artisan command (`checkout-leads:sms`) reads `checkout_leads`, claims each due lead atomically and sends through the existing SMS gateway classes. The link is a Vue route (`/c/:code`) that asks a public endpoint for catalogue-fresh basket lines and adds them through the cart's own store action. State lives on the lead row; no queue, no cache counters.

**Tech Stack:** Laravel 11 (PHP via Herd `php.bat`), PHPUnit on in-memory sqlite, Vue 3 + Vuex + vue-router, `node --test tests/js`.

**Spec:** `docs/superpowers/specs/2026-12-12-incomplete-order-sms-design.md`

## Global Constraints

- Idle window: 5 to 30 minutes after `last_seen_at`; a lead at `step = 4` only from 15 minutes.
- One attempt per lead, ever (`sms_sent_at`); one successful SMS per phone per 7 days; never to a phone with a "Not interested" lead in the last 90 days.
- Shop-wide: 20 successful SMS per rolling hour, 100 per rolling 24 hours, counted from rows.
- At most 20 leads per run, oldest idle first.
- Alert row `language = incomplete_order_reminder_message`, name `Incomplete Order Reminder`, SMS On, mail Off, push Off. Default text exactly: `Suglow: Your order is waiting! Complete it in one tap: {link}`.
- Link: `<APP_URL>/c/<8 chars>`; alphabet = `App\Support\PosReceipt`'s 48 letters; valid 7 days after the SMS and only while the lead is open.
- The basket endpoint never returns name, phone, address or saved prices.
- Throttles carry a bucket name; the new endpoint has no `cache.public`.
- Language JSON: insert new keys as text lines next to `lead_saved` / existing message keys; never `JSON.parse` + rewrite.
- No git commits (the owner commits; the release zip is the record). No local `artisan migrate`, no `config:cache`. Scratch files only outside the project.
- Never log an exception message from an SMS or Telegram call (class name only).

## Review Focus

1. BulkSMSBD answers 200 but refuses (balance empty): the row must read "not sent" with the reason, the run must stop there, and the refusal must not use up the hourly limit. Test in Task 2.
2. The link is opened in the same browser that still holds the basket: quantities must not double. Test in Task 4 (JS).
3. The link is opened after the shopper ordered, or after staff closed the lead: nothing is restored. Test in Task 3.
4. The basket names a product that was deleted, switched off, POS-only or sold out since: that line is skipped and counted, the rest restore. Test in Task 3.
5. The owner blanks the text, removes `{link}`, or writes it in Bangla: paused / link appended / name kept. Tests in Task 2.

---

### Task 1: Columns and the alert row

**Files:**
- Create: `database/migrations/2026_12_12_000001_add_sms_reminder_to_checkout_leads.php`
- Modify: `app/Models/CheckoutLead.php` (fillable + casts)
- Test: `tests/Feature/CheckoutLeadSmsTest.php` (first tests)

**Interfaces:**
- Produces: columns `sms_code` string(16) nullable unique, `sms_sent_at` datetime nullable indexed, `sms_failure` string(190) nullable, `sms_clicked_at` datetime nullable. `CheckoutLead` casts `sms_sent_at`, `sms_clicked_at` to datetime; all four fillable. `notification_alerts` row as in Global Constraints (inserted only when missing; mail and push message columns get the same default text).

- [ ] Write `test_the_migration_adds_the_columns_and_the_alert_row_switched_on` (Schema::hasColumns; row's `sms == SwitchBox::ON`, `mail == OFF`, `push_notification == OFF`, `sms_message` equals the default text).
- [ ] Run it: fails (no column).
- [ ] Write the migration (guard each column with `Schema::hasColumn`; `down()` drops the columns and deletes the row) and the model lines.
- [ ] Run it: passes.

### Task 2: `CheckoutLeadReminder` service and the command

**Files:**
- Create: `app/Services/CheckoutLeadReminder.php`, `app/Console/Commands/SendCheckoutLeadSms.php`
- Modify: `routes/console.php`, `app/Support/ScheduleFallback.php`
- Test: `tests/Feature/CheckoutLeadSmsTest.php`

**Interfaces:**
- Produces, on `App\Services\CheckoutLeadReminder`:
  - constants `ALERT`, `DEFAULT_MESSAGE`, `IDLE_MINUTES = 5`, `CONFIRM_IDLE_MINUTES = 15`, `MAX_IDLE_MINUTES = 30`, `PER_PHONE_DAYS = 7`, `NOT_INTERESTED_DAYS = 90`, `HOURLY_LIMIT = 20`, `DAILY_LIMIT = 100`, `PER_RUN = 20`, `LINK_DAYS = 7`, `CODE_LENGTH = 8`.
  - `run(bool $dryRun = false, ?callable $onCandidate = null): array` returning `['sent' => int, 'failed' => int, 'held' => int, 'paused' => ?string]`; `paused` is `'switch'`, `'gateway'` or null; `held` = candidates left unclaimed by a limit.
  - `candidates(): Collection` (the spec's query, then `refreshOrdered` and drop the ordered).
  - `message(CheckoutLead $lead, string $template, string $link): string`.
  - `static link(string $code): string` and `static newCode(): string`.
  - scopes used by Task 3 and Task 5: `CheckoutLead::scopeTexted($query)` = `sms_sent_at` not null and `sms_failure` null.
- Command signature: `checkout-leads:sms {--dry-run}`; description says what it does. Cache lock `checkout-leads:sms`, 120 s.
- Schedule name `checkout-leads-sms`, `everyMinute()->withoutOverlapping(5)`; fallback key `checkout-lead-sms`, 60 s, placed right after `placed-order-notifications`.

Tests (each `test_...` in `CheckoutLeadSmsTest`; the gateway is a Mockery mock of `SmsManagerService` bound in the container, returning itself from `gateway()`, `status()` true, `lastRefusal()` null by default; `Settings::group('site')` is left alone so `SmsService::gateway()` answers `twilio`):

- [ ] `a_lead_idle_five_minutes_is_texted_once`: lead idle 6 min, step 2, basket → one `send('+880', '1712345678', text)`; text contains `https://suglow.com/c/` + the row's 8-char `sms_code`; `sms_sent_at` set, `sms_failure` null; a second run sends nothing.
- [ ] `younger_than_five_or_older_than_thirty_minutes_is_left_alone` (4 min, 31 min: no send, nothing stamped).
- [ ] `a_lead_that_pressed_confirm_waits_fifteen_minutes` (step 4 at 10 min: no; at 16 min: yes).
- [ ] `no_basket_no_sms`, `a_lead_staff_already_marked_is_skipped` (status 2 and 4), `an_ordered_number_is_skipped` (order created after the lead, as `CheckoutLeadTelegramTest::order()` builds it).
- [ ] `one_sms_per_phone_in_seven_days` (another lead on the phone texted 6 days ago: skip; 8 days ago: send; a FAILED one 1 day ago: send).
- [ ] `a_number_that_said_not_interested_is_skipped`.
- [ ] `the_hourly_and_daily_limits_hold_the_rest_back` (20 texted rows in the last hour → `held` > 0, nothing sent, lead unstamped, one Telegram note; a second run adds no second note).
- [ ] `switched_off_blank_or_missing_text_pauses_without_stamping` and `no_gateway_pauses_without_stamping` (`status()` false).
- [ ] `a_refusal_is_recorded_stops_the_run_and_is_not_counted` (two due leads; `lastRefusal()` = `1007: Balance Insufficient` → first row `sms_failure` = that text, second row untouched, `sent` 0, `failed` 1, Telegram note once).
- [ ] `a_thrown_send_is_recorded_as_error_with_the_class_only`.
- [ ] `a_lead_claimed_by_another_run_is_not_sent_twice` (stamp `sms_sent_at` inside the mock's `status()` callback, before the claim).
- [ ] `the_link_is_added_when_the_text_leaves_it_out`; `name_and_total_are_filled_in` (`{name}` blank → `Customer`; `{total}` 1100.00 → `1100`); `a_bangla_name_in_an_english_text_becomes_customer`; `a_bangla_text_keeps_the_bangla_name`.
- [ ] `dry_run_lists_and_sends_nothing`.
- [ ] `the_command_is_scheduled_every_minute_and_in_the_fallback` (read `routes/console.php` text for the command + `everyMinute`; `ScheduleFallback::tasks()` has `checkout-lead-sms` with interval 60).
- [ ] Run: all fail. Implement the service, command, schedule lines. Run: all pass. Run `CheckoutLeadTelegramTest`, `CheckoutLeadCaptureTest` and any ScheduleFallback/throttle tests: still green.

Algorithm the tests do not fully pin (write it this way):

```
run():
  alert missing | sms off | sms_message blank      -> paused 'switch'
  gateway->status() false (or building it throws)   -> paused 'gateway'
  foreach candidates():
     dry run -> onCandidate(lead), count as sent, continue
     limits reached (texted rows >= 20 in 1 h or >= 100 in 24 h)
          -> held = remaining, Telegram note once per hour, break
     code = newCode() (regenerate while a row already has it)
     claim: UPDATE ... SET sms_sent_at = now(), sms_code = code WHERE id AND sms_sent_at IS NULL
     not 1 row -> continue
     try send('+880', phone, message(...))
        refusal -> sms_failure = refusal (190 chars), failed++, note once per hour, break
     catch Throwable -> sms_failure = 'ERROR: ' . class_basename, failed++, note once per hour, break
     else sent++
```

### Task 3: The basket endpoint

**Files:**
- Create: `app/Services/CheckoutLeadBasket.php`
- Modify: `app/Http/Controllers/Frontend/CheckoutLeadController.php` (method `basket`), `routes/api.php` (next to the capture route)
- Test: `tests/Feature/CheckoutLeadBasketTest.php`

**Interfaces:**
- Consumes: `CheckoutLead::scopeTexted`, `CheckoutLeadReminder::LINK_DAYS`, `CODE_LENGTH`.
- Produces: `GET /api/frontend/checkout-lead/basket/{code}`, middleware `throttle:30,1,checkout-lead-basket`.
  - 200: `{"data": {"lines": [{"card": <SimpleProductResource>, "quantity": int, "variation": null | {"id": int, "names": string, "sku": string, "stock": int, "price": number, "old_price": number, "discount": number}}], "skipped": int}}`
  - 404 `{"status": false, "message": "expired"}` for a malformed code, an unknown code, a lead that is ordered or closed, an SMS older than 7 days, or a failed SMS.
  - `CheckoutLeadBasket::open(string $code): ?array` returns the `data` array or null.

- [ ] Tests: `a_texted_lead_gets_its_basket_back_at_todays_price` (saved price 1, product `selling_price` 550 → card `flat_price` 550, quantity as saved, no `name`/`phone`/`address` key anywhere in the JSON); `the_first_opening_is_stamped_once` (`sms_clicked_at` set, unchanged by a second call); `a_chosen_variation_comes_back_with_its_own_price_sku_and_name`; `a_product_with_variations_and_no_variation_chosen_is_skipped`; `gone_inactive_pos_only_and_sold_out_products_are_skipped_and_counted`; `an_ordered_closed_stale_failed_unknown_or_malformed_code_is_expired` (six cases, all 404); `the_answer_is_not_publicly_cached` (no `Cache-Control: public`/s-maxage; the route's middleware list has no `cache.public`).
- [ ] Run: fail. Implement: products through `Product::storefront()->where('products.status', Status::ACTIVE)->whereIn(...)->select('products.*')->withStockQuantity()->withReviewRating()->with('media', 'variations', 'taxes')`, wishlist relation set to null, `SimpleProductResource` resolved; a line is skipped when the card's `stock` is not null and <= 0. Variation: must belong to the product and have no children; loaded `with(['product', 'productAttribute', 'productAttributeOption'])->withStockQuantity()`, resolved through `SimpleProductVariationResource`; `names` from `ProductVariationService::ancestorsToString()`.
- [ ] Run: pass. Run the throttle-bucket and admin-route coverage tests.

### Task 4: The storefront link page

**Files:**
- Create: `resources/js/services/checkoutRestore.js`, `resources/js/components/frontend/checkout/restore/CheckoutRestoreComponent.vue`
- Modify: `resources/js/router/modules/frontendRoutes.js` (route `/c/:code`, name `frontend.checkout.restore`, `isFrontend: true, auth: false`), `app/Support/StorefrontPaths.php` (`'c'` in `PRIVATE_TREES`), `resources/js/languages/{en,bn,ar}.json` (three `message.*` keys)
- Test: `tests/js/checkoutRestore.test.js`; `tests/Feature/StorefrontNotFoundTest.php` must stay green

**Interfaces:**
- Consumes: Task 3's response shape; `cardCartLine`, `lineInCart` from `services/cardCartLine.js`.
- Produces, in `checkoutRestore.js`:
  - `restoreLines(data): object[]` cart lines: `cardCartLine(card)` with `quantity`, `total_price = price * quantity`, `product_sku = card.sku`; for a variation line also `variation_id`, `variation_names`, `sku`, `stock`, `price`, `old_price`, `discount`, `price_source: 'catalogue'`, `campaign_id: null`.
  - `linesToAdd(cartLists, lines): object[]` = the lines not `lineInCart`.
  - `outcome({ cartCount, skipped, expired }): { route: string, message: string|null }`: basket not empty → `frontend.checkout.checkout`, message `message.basket_some_unavailable` when `skipped > 0`; basket empty → `frontend.home`, message `message.basket_link_expired`.
- Labels: `message.basket_restoring`, `message.basket_link_expired`, `message.basket_some_unavailable`.

- [ ] Tests (node): lines keep the saved quantity and today's price; a variation line carries the variation's sku/stock/price/names; a line already in the basket is not added again (same product, same variation, catalogue price); a different variation of the same product is added; `outcome` for the four combinations; the route exists with that path and name; the component compiles and calls only `$t` keys present in all three language files; `StorefrontPaths` source lists `'c'`.
- [ ] Run: fail. Implement. The component: on mount GET `frontend/checkout-lead/basket/<code>` (a failed GET = expired); dispatch `frontendCart/lists` for each line in turn, counting a rejection as skipped; then `router.replace({ name })` and show the message with `alertService`.
- [ ] Run: pass; run `StorefrontNotFoundTest`.

### Task 5: Admin page and the settings row

**Files:**
- Create: `resources/js/services/leadSms.js`
- Modify: `app/Http/Resources/CheckoutLeadResource.php`, `app/Services/IncompleteOrderService.php` (`summary()`), `resources/js/components/admin/incompleteOrders/IncompleteOrdersComponent.vue`, `resources/js/components/admin/settings/NotificationAlert/NotificationAlertComponent.vue`, `resources/js/languages/{en,bn,ar}.json`
- Test: `tests/Feature/IncompleteOrdersApiTest.php` (additions), `tests/js/incompleteOrders.test.js` (REQUIRED_KEYS + new cases), `tests/js/leadSms.test.js`

**Interfaces:**
- Resource: `'sms' => null | ['state' => 'sent'|'failed', 'at' => iso, 'failure' => ?string, 'opened_at' => ?iso]`.
- Summary: existing four counts plus `'sms' => ['sent' => int, 'opened' => int, 'ordered' => int]`; `ordered` = texted and `ordered_at >= sms_sent_at`.
- `leadSms.js`: `smsBadges(sms): Array<{ key: string, tone: 'info'|'good'|'bad', at: ?string, detail: ?string }>` and `clockText(iso, now = new Date(), locale): string` ("3:05 PM" today, "10 Dec, 3:05 PM" otherwise).
- Labels: `label.lead_sms_sent`, `label.lead_sms_opened`, `label.lead_sms_failed`, `label.lead_sms_summary` (params `sent`, `opened`, `ordered`), `label.lead_sms_link_hint`.
- Notification Alert page: `incomplete_order_reminder_message` is left off the mail and push tabs; on the SMS tab its hint reads "You can use {link}, {name}, {total}" + `label.lead_sms_link_hint`.

- [ ] Tests first (PHP: resource for never-texted / sent / failed / opened; summary counts. JS: badges for each state; clock text; the component shows the summary line only when `summary.sms.sent > 0`; alert page filters).
- [ ] Implement; run both suites' files: pass.

### Task 6: Proof and release

- [ ] Full PHPUnit (`bootstrap/cache/config.php` absent first) and `npm test`.
- [ ] Browser check with the real router/store against captured fixtures: the link in an empty browser, in a browser that already holds the basket, an expired link, a skipped product, Bangla, phone width; the admin page badges; the settings row.
- [ ] `npm run build`, restore `public/llms.txt` from the base zip, `make-zip.ps1 -Name INCOMPLETE-SMS-2026-12-12` on `suglow-PRODUCT-VARIANTS-2026-12-11.zip`, `scripts/test-release.ps1`, zipcheck against the base, retire the base zip and its note, write `DEPLOY-INCOMPLETE-SMS-2026-12-12.md`.
