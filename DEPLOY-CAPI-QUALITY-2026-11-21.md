# DO NOT DEPLOY THIS ZIP AGAIN: it is live (suglow.com served app-BPYyILfK.js on 2026-11-23) and suglow-JEWELLERY-2026-11-23.zip is built on it and contains it. Deploy that one instead (see DEPLOY-JEWELLERY-2026-11-23.md). The record below is kept for reference.

# Deploy: Meta/TikTok সার্ভার ইভেন্টে গেস্টের পরিচয় + সঠিক শহর + বট PageView ঠেকানো + চ্যাট/ফোন অর্ডার Meta-তে (2026-11-21)

Zip: `suglow-CAPI-QUALITY-2026-11-21.zip`, built on `suglow-ATTACH-REPLACE-2026-11-20.zip`
(live, bundle `app-MS604Ze_.js`). Apart from the files listed below, every
file is byte-identical to it. Deploy only this zip, and never an older zip
after it.

New bundle: `app-BPYyILfK.js`. **No migration, no new package.**

## What changes

1. **A guest's checkout events now carry the guest** (Meta + TikTok).
   - Before: a guest's `InitiateCheckout` fired as the checkout page opened, before the guest form asked for a name and phone, so its server copy reached Meta with only an IP address and cookies. Meta rated the match 4.4/10 (AddToCart 6.1).
   - Now: when the visitor is not signed in, the server holds its copies of `InitiateCheckout` and `AddToCart` for up to 15 minutes.
   - When the guest form has saved the address (or the visitor signs in), the browser names those events (`POST /api/frontend/track/identify`). The server adds the customer's hashed phone, name, customer id and district, then sends them.
   - They keep the event id they already had, so the browser's copy and the server's copy still count as **one** event.
   - Nobody claims them within 15 minutes (the visitor left at the form)? They go out as they were, just later. Nothing is lost.
   - Purchase is untouched, and nothing here can release a Purchase that is waiting for its bKash payment.
2. **City key**: Meta's `ct` used to be the thana ("Kotwali", "Rangpur Sadar"), which matches nobody. It is now the district ("rangpur"), and `st` is the division ("dhaka" for Gazipur). This applies to every event that carries an address, Purchase included. TikTok has no city field, so nothing changes there.
3. **Bot PageViews** (941 desktop home-page PageViews on 16 Nov, none matched by the browser):
   - A server PageView now needs a request that asks for a web page (`Accept: text/html`, and `Sec-Fetch-Dest: document` when the browser sends it). Scripts that copy a browser name, such as python and curl, are refused.
   - One desktop browser on one IP address is reported at most 10 times a day. **Phones and ad clicks (fbclid/ttclid/gclid) are never limited.**
   - The page itself and the browser pixel are unchanged.
4. **Orders typed in from a chat or a call now reach Meta** (owner's yes, 2026-11-21).
   - Covers Online Orders → Add Order, with source Facebook, Messenger, WhatsApp, Instagram, Phone or Other. Until now Meta never heard of these sales, so the Messages ads got no credit for them.
   - Each order is sent as a `Purchase` (event id `order-{id}`) at the moment staff save it, with the order total and its products.
   - Meta's "action source" says where the sale was made: Facebook/Messenger/WhatsApp/Instagram = `chat`, Phone = `phone_call`, Other = `other`. These are never counted as website purchases.
   - Only the customer's details go: hashed phone, name, email (only if their account has one), district + division, and customer id. The staff member's IP address, browser and Facebook cookies are never sent, because they would credit (and retarget) the shop's own staff.
   - Meta only. TikTok's server connection here takes website events only.
   - Like a website cash-on-delivery order, a cancelled order is not taken back.

Files:
- `app/Support/AnonymousEventHold.php` (new), `app/Support/Divisions.php` (new), `app/Http/Requests/TrackIdentifyRequest.php` (new)
- `app/Services/MetaConversionsService.php`, `app/Services/TikTokEventsService.php`, `app/Http/Controllers/Frontend/TrackingController.php`, `app/Observers/OrderObserver.php`, `app/Support/LandingEvents.php`, `routes/api.php`
- `resources/js/services/pixelService.js`, `resources/js/components/frontend/checkout/checkout/GuestGateComponent.vue`, `resources/js/store/modules/auth.js`
- Tests: `tests/Feature/GuestEventIdentityTest.php` (new), `tests/Feature/LandingEventsGuardTest.php` (new), `tests/Feature/ManualOrderMetaTest.php` (new), `tests/Unit/DivisionsTest.php` (new), `tests/js/pixelIdentify.test.js` (new), `tests/Feature/MetaConversionsTest.php`, `tests/Feature/ManualOrderChannelTest.php`

## Commands

Retired: do not deploy this zip. It is live (on 2026-11-23 suglow.com served
its bundle `app-BPYyILfK.js`). Its code is inside
`suglow-JEWELLERY-2026-11-23.zip`: deploy that one with
`DEPLOY-JEWELLERY-2026-11-23.md`. The old zip is in
`old-releases-do-not-deploy`.

## After the deploy

1. The new bundle is live. It should print `build/assets/app-BPYyILfK.js`:

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. The new route is there. `204` = deployed. `404` = the route cache is old, so run `php artisan route:cache` again:

       curl -s -o /dev/null -w "%{http_code}\n" -X POST https://suglow.com/api/frontend/track/identify -H "Accept: application/json" -H "Content-Type: application/json" -d '{"event_ids":["deploy-check"]}'

3. Server PageViews still arrive. Wait an hour after the deploy, then run this over SSH during the day. It should be well above 0. `0` during the day would mean the new check refuses real visitors, so tell me.

       php artisan tinker --execute="echo DB::table('meta_events')->where('event_name','PageView')->where('created_at','>',now()->subHour())->count();"

4. Held guest events are released. No held guest event should be older than 20 minutes (`meta:send-events` lets them go after 15), so this should print `0`:

       php artisan tinker --execute="echo DB::table('meta_events')->where('ready',0)->whereIn('event_name',['InitiateCheckout','AddToCart'])->where('created_at','<',now()->subMinutes(20))->count();"

5. Chat orders reach Meta. Within a day of the next Messenger/WhatsApp/Facebook order saved in Add Order, this should print `1` or more (sent rows are cleared after a day):

       php artisan tinker --execute="echo DB::table('meta_events')->where('event_name','Purchase')->where('payload','like','%\"action_source\":\"chat\"%')->count();"

   In Events Manager → dataset 1570304934158671 → Purchase, these show with the action source "Chat" (or "Phone call"), apart from website purchases.

6. In Meta Events Manager, under dataset 1570304934158671 → InitiateCheckout → Event match quality, after 2-3 days with guest checkouts: "Phone number" should appear among the server's customer information parameters, and the score should rise from 4.4.
