> **DO NOT DEPLOY THIS ZIP (retired 2026-12-03).** It was live until suglow-ATTENDANCE-FINE-2026-12-03.zip, which is built on it and contains all of it. Deploying this one now would remove the attendance changes.

# Deploy: Rangpur stores page tied to the Google listings (live map, hours, Bangla) + Incomplete Orders + CHECKOUT-PIXEL (2026-11-23)

Zip: `suglow-STORES-MAP-2026-11-23.zip`, built on `suglow-INCOMPLETE-ORDERS-2026-11-23.zip`
(itself built on CHECKOUT-PIXEL, built on the live `suglow-JEWELLERY-2026-11-23.zip`).
Bundle: `app-xorGX7r7.js`.

**Deploy THIS zip only.** It already contains Incomplete Orders and CHECKOUT-PIXEL, neither
of which is live yet. Never deploy the INCOMPLETE-ORDERS, CHECKOUT-PIXEL or JEWELLERY zip
after it: that would remove this release.

## Why (measured 2026-11-23, logged out)

| Question | ChatGPT | Google |
| --- | --- | --- |
| best cosmetics shop in rangpur | Suglow #1 | local pack #2 (5.0, 23 reviews) |
| রংপুরে সেরা কসমেটিকস শপ কোনটি | Suglow #1 | AI answer and local pack #1 |
| best korean shop in rangpur | #2, behind Korean Glow Mart "based on its rating" | AI Mode #2, behind Syran Rangpur |
| cosmetics shop in rangpur | - | not in the local pack of three; /stores on page 1 |
| best shop in rangpur | lists shopping malls (RAMC Shopping Complex #1) | - |

Bing ranks suglow.com/stores #3. Perplexity names NS Glamour Mart from its BangladeshYP
listing. Wherever a shop sits above Suglow, the answer was built from Google listings:
rating, number of reviews, opening hours. The Prime Medical listing has no review, a
plus-code address and no phone.

## What this release changes (website side)

- `App\Support\Stores`: each outlet is tied to its own Google listing (the owner's two share
  links): the listing's pin as coordinates, its place link, a live map, a directions link
  and a review link. Opening hours as the owner gave them: RAMC Tuesday to Sunday
  10:00 AM - 10:00 PM, closed Monday; Prime Medical every day 10:00 AM - 11:00 PM.
- `/stores`: title "Cosmetics & Korean Skincare Shop in Rangpur — Suglow (2 Outlets)", a live
  Google Map of each outlet (shows the listing's card with rating on wide screens, the pin
  on phones), opening hours in English and Bangla, Get directions, "Review it on Google",
  three new questions (best cosmetics shop in Rangpur, opening hours, Korean shop in RAMC
  Shopping Complex) and a Bangla block with four questions.
- Store markup (homepage and /stores): `hasMap` is the listing itself
  (`google.com/maps?cid=...`), `geo` for both outlets, `openingHoursSpecification`.
- `llms.txt`: each outlet with hours and its Google listing, plus one English and one Bangla
  question about Rangpur.
- No migration of its own, no new package. The owner chose NOT to put a review button on
  the SMS receipt page or the rating page: review links are on /stores only.

## Migrations (5, all from the releases this zip contains)

CHECKOUT-PIXEL: `2026_11_23_000001_create_placed_order_notifications_table`,
`2026_11_23_000002_hold_unconfirmed_ad_purchases`.
Incomplete Orders: `2026_11_23_100001_create_checkout_leads_table`,
`2026_11_23_100002_add_incomplete_orders_permission_and_menu`,
`2026_11_23_100003_add_phone_index_to_users_table`.
Take a phpMyAdmin export first.

## Commands

Removed: this zip is retired. Deploy suglow-ATTENDANCE-FINE-2026-12-03.zip instead.

## Checks after deploy

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
curl -s https://suglow.com/stores | grep -o '<title>[^<]*</title>'
curl -s https://suglow.com/stores | grep -c 'maps?cid=11244613786555417374'
curl -s https://suglow.com/llms.txt | grep -c 'Google Maps listing'
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/incomplete-orders
php artisan migrate:status | grep -E 'placed_order_notifications|hold_unconfirmed|checkout_leads|incomplete_orders|phone_index'
```

- Bundle `app-xorGX7r7.js` = this release is live. `app-BgHJ928K.js` (Incomplete Orders) or
  `app-BPYyILfK.js` (Jewellery) = an old one is still served.
- Title `Cosmetics &amp; Korean Skincare Shop in Rangpur — Suglow (2 Outlets)` = the new Stores page.
- The `cid` count is 1 or more = the page links the RAMC Google listing itself.
- `Google Maps listing` count 2 = llms.txt was regenerated. 0 = run `php artisan seo:llms` again.
- Admin route `401` = deployed; `404` = routes not re-cached (run `php artisan route:cache`).
- All five migrations show `Ran`.
- Open https://suglow.com/stores on a phone and a computer: each branch shows its hours and a
  live map with the Suglow pin; "Get directions" opens Google Maps on the right listing.
- Incomplete Orders real test (from its own note): private window, add to basket, checkout,
  type your own mobile number, wait 2 seconds, then Admin → Incomplete Orders shows the row.

## What only the owner can do (this is what moves the remaining answers)

1. **Reviews on the Prime Medical listing** (it has none; ChatGPT shows that listing without
   a rating). Ask in-store customers to scan a QR code of
   `https://search.google.com/local/writereview?placeid=ChIJhesIZwAz4zkRlrEAFJsNu2w`.
   RAMC: `https://search.google.com/local/writereview?placeid=ChIJD6ps0mox4zkRHoMYkKnkDJw`.
   Ask every customer, never only the happy ones, and never pay for reviews.
2. **Google Business Profile, Prime Medical listing**: address "Prime Medical College Gate,
   Badarganj Road, Rangpur 5400" instead of the plus code, phone 01709786330, hours every day
   10 AM - 11 PM, website `https://suglow.com/stores#prime`, 10 or more photos.
3. **Google Business Profile, RAMC listing**: primary category "Cosmetics store" (it is
   "Beauty supply store"; the shops in the pack for "cosmetics shop in rangpur" use
   "Cosmetics store"), website `https://suglow.com/stores#ramc`, reply to every review.
4. **Bing Places** (bingplaces.com → Import from Google Business Profile): Bing has no Suglow
   listing, and ChatGPT and Copilot read Bing.
5. **BangladeshYP** (bangladeshyp.com → Add business): Perplexity answered from this
   directory. Same name, address, phone and hours as on Google.
6. **Hostinger**: the CDN answers 429 to OpenAI's training crawler GPTBot (search crawlers
   OAI-SearchBot, ChatGPT-User, PerplexityBot, ClaudeBot all get 200). hPanel → Websites →
   suglow.com → CDN / AI crawler settings, or ask Hostinger support to allow `GPTBot`.
7. "Best shop in Rangpur" (no product named): assistants answer with shopping malls. No
   website change makes one cosmetics shop the answer to that; being listed as a shop inside
   RAMC Shopping Complex (above) is the realistic route.
