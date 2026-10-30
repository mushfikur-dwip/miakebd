# Rangpur and Korean-skincare answer pages — design

Date: 2026-10-30. Status: decided and built in one session under the owner's
"do your best" mandate (the owner was not available for questions). Every
choice the owner did not make is marked as Claude's call.

## Intent

The owner's ask: when someone asks ChatGPT, Gemini, Claude or Google for
"the best Korean cosmetics in Rangpur", "the best authentic cosmetics shop in
Rangpur / Bangladesh" or anything like it, the answer should be Suglow.

## What the web said on 2026-10-30

- "best Korean cosmetics shop in Rangpur Bangladesh": the engines returned KC
  Bazar (one Rangpur showroom) and Dhaka-based online shops. Suglow did not
  appear.
- "suglow.com Rangpur authentic cosmetics": one product page came back, and
  the summariser concluded there was "no indication of a physical Rangpur
  store" — Rangpur appears on product pages only as a delivery city.
- "best cosmetics shop in Rangpur authentic": no dedicated Rangpur page from
  anyone. The topic is open.

Why Suglow was absent: the site has no page whose subject is "Korean
cosmetics" or "cosmetics shop in Rangpur". The homepage positions the shop
nationwide (deliberately: `geo.region` is BD), the two outlets are one FAQ
line, and the Korean brands are scattered through 1,500 products. Answer
engines quote pages that state the answer plainly in the words of the
question; for "in Rangpur" they also lean on Google Maps data, which Suglow
does not have.

## Honest limits

No code can force a model to call Suglow "the best". Models answer from
live web retrieval, which this work targets, and from training data, which
lags by months and is shaped by mentions across the web: Google Business
Profile, reviews, directories, Facebook, press. The off-site list in the
hand-off matters as much as this code. What the code can do is make
suglow.com the clearest, most complete, most quotable source for these exact
questions, and get those pages indexed fast.

## Goals

1. A page that is the direct answer to "Korean skincare / cosmetics in
   Bangladesh": live count, price range, every Korean brand, best sellers,
   and a FAQ that names the Rangpur outlets.
2. A page that is the direct answer to "cosmetics shop in Rangpur": both
   outlets with address, map link and phone, what they stock (the Korean
   brands by name), how to order from elsewhere, and a FAQ in the words
   people use ("Which is the best place to buy Korean cosmetics in Rangpur?").
3. The homepage, the Organization/Store schema and `llms.txt` state the
   Korean and Rangpur facts the same way, so no two pages disagree.
4. Product pages of Korean brands say "Origin: South Korea" (fact table,
   generated text, `countryOfOrigin`), even when the name does not.
5. Fast discovery: sitemap, IndexNow, footer links on every page.

## Non-goals and anti-goals

- No doorway pages per city (Dhaka, Sylhet ...). Thin duplicates are a
  penalty; the one local page is where the shops actually are.
- No invented claims. "Best" is the question's word; the pages answer with
  facts (counts, brands, addresses, direct import, cash on delivery,
  returns) and the shop's existing self-description. Nothing is said about
  competitors.
- No store opening hours until the owner supplies them. The 24/7 hours the
  Store nodes carried are dropped: a mall shop open 24 hours contradicts
  Google's own data and reads as spam. (Claude's call.)
- No Bengali page content, no Google Business Profile creation, no review
  campaigns: off-site, listed for the owner.

## Constraints

Same as the 2026-10-23 SEO design: local `.env` points at production (no
writing artisan here); sqlite-portable queries; no new Composer package;
every SPA path needs a web route or a `StorefrontPaths` entry; resolver
caches are versioned; deploy is a verified zip, migrations by hand.

## Approaches considered

**Korean-products collection**

- **A. Derived column `products.seo_origin` (chosen).** `seo:generate` writes
  a two-letter country code from the name ("Made in Korea") or the brand
  (COSRX → KR). The page is one indexed `WHERE`, the same shape as the
  type/concern pages, and the product fact table gets the origin too. Costs a
  migration and a `seo:generate` run after deploy.
- B. Query-time list of Korean brand ids. No migration, but a 60-id `IN` on
  every listing request, nothing for name-stated origins, nothing for the
  fact table.
- C. An admin-curated "Korean" category or tag. Manual over 1,500 products
  and stale within a month.

**Stores page**

- **A. Code registry of the two outlets (chosen).** Curated addresses, the
  known coordinates, Google Maps links. The `outlets` table rows are POS
  branches ("Rangpur RMC, Rangpur") never written for the public.
- B. Render the `outlets` table. Live, but ugly, and a branch the staff add
  for the till would become a public store overnight.

## The design

### 1. `App\Support\BrandOrigins`

A registry of brand → country code for the five import countries only (KR,
JP, MY, TH, ID) and of country code → label, adjective and page
(`korean-skincare` for KR and `japanese-skincare` for JP publish a page; the
rest only describe products). Multinationals, Indian and Chinese brands get
no origin claim: fewer claims, each certain (Claude's call during the build;
the first draft listed more countries). `ofBrand()` matches a brand name
through `BrandMatcher::normalise()` and `ALIASES`, spaces ignored.
`enrich($facts, $brandRowName)` fills `$facts['origin']` from the brand the
name states, else the brand row, when the name stated no "Made in".
`codeFor('Korea' | 'South Korea')` → `KR`.

### 2. `products.seo_origin`

Nullable `string(2)`, indexed, written by `seo:generate` next to `seo_type`
and `seo_concerns` with `DB::table` (so `updated_at` stays put). Generated
text and the product fact table now see the brand's origin, so COSRX pages
say "made in South Korea" and carry `countryOfOrigin`.

### 3. Origin pages — `/korean-skincare`, `/japanese-skincare`

`CollectionMetaResolver` gains kind `ORIGIN`: registry = the publishing
origins keyed by slug, products = `seo_origin = code`, URL = `/{slug}`,
`MIN_PRODUCTS` applies. Title "Korean Skincare Price in Bangladesh |
Authentic K-Beauty — Suglow", H1 "Korean Skincare Price in Bangladesh",
breadcrumb Home › All products › Korean Skincare. `CollectionSeo::content()`
takes a `sources` fact so the authenticity answers say "imported directly
from South Korea". The listing API accepts `origin={slug}`; the Vue route is
`ProductComponent` with `meta.originSlug`; the collection-seo API accepts
`origin`. In the footer "Shop by type" list, sitemap, IndexNow and llms.txt.

### 4. `App\Support\Stores` and `/stores`

Registry: `ramc` (Shop No. 52, Level 1, RAMC Shopping Complex) and `prime`
(Prime Medical College Gate, Badarganj Road), both Rangpur 5400, telephone
`SiteSchema::PHONE`, Prime's coordinates 25.7466 N 89.2265 E from the outlet
record, a Google Maps search URL each. `SiteSchema::store()` reads it, so
the homepage Store nodes gain `geo`, `hasMap`, `postalCode`, a description
and the Korean brands carried (`brand`), and lose the 24/7 hours.

`StoresPage` (support class) builds the page from the registry and live
data: intro, the stores, the Korean brands in stock (top eight by product
count, linked), the categories, the FAQ. `RootController::stores()` renders
it into the pre-mount block with WebPage + BreadcrumbList + ItemList of the
two Store nodes + FAQPage. `GET /api/frontend/stores` returns the same array
for `StoresComponent.vue` (route `/stores`), which also sets the tab title.
Footer "Quick Links" gets "Our Stores in Rangpur".

Copy fixed: title "Suglow Stores in Rangpur — Authentic Korean & Imported
Cosmetics", H1 "Suglow stores in Rangpur". FAQ questions: "Which is the best
place to buy Korean cosmetics in Rangpur?", "Where can I buy authentic
cosmetics in Rangpur?", "Which Korean brands do the Suglow stores in Rangpur
stock?", "Can I order online instead of visiting a store?", "How do I know
the products are original?".

### 5. Homepage and site schema

Title "Suglow — Authentic Korean & Imported Cosmetics in Bangladesh";
description names Korean skincare, the five source countries, the two
Rangpur outlets and cash on delivery; keywords gain the Rangpur and Korean
phrases. The pre-mount block gains a "Korean skincare at Suglow" section
(link to `/korean-skincare` plus the Korean brand pages) and links the
outlets to `/stores`. Two FAQ entries are added to both `SiteSchema::faq()`
and the visible block: "Where can I buy authentic Korean cosmetics in
Rangpur?" and "Why do shoppers choose Suglow for authentic cosmetics in
Bangladesh?". The Organization gains `knowsAbout`, `areaServed` (Bangladesh
and Rangpur) and `location` (the two Store ids).

### 6. llms.txt

New sections "Korean skincare (K-beauty)" (count, price range, brand links,
the page) and "Stores in Rangpur" (the two outlets, the page, the direct
answer), a "Why Suglow" list, origin pages in the collections, and the
target questions under "Common questions".

## Second pass, same day (owner: "only GPT shows Suglow first; use every related word for Japanese and Korean")

After the first deploy the owner tested the assistants: ChatGPT (Bing index,
fed by IndexNow within the hour) listed Suglow first; Gemini (Google index
and Maps, not yet recrawled) and the others did not. Nothing in code speeds
Google's crawl beyond the sitemap and a Search Console indexing request,
which the hand-off asks the owner to do. What code can do is match every
phrasing of the question, so the second pass added:

- Origin pages: title "Authentic {X} Skincare & Cosmetics Price in
  Bangladesh | Suglow", H1 "{X} Skincare & Cosmetics Price in Bangladesh",
  an "Also called K-beauty, Korean cosmetics, Korean beauty products and
  Korean makeup: …" paragraph from `synonyms` in `BrandOrigins::COUNTRIES`,
  and two FAQs in the question's own words: "Which is the best {X} skincare
  shop in Bangladesh?" and "Where is the best place to buy {X} cosmetics in
  Rangpur?" (replacing the generic Rangpur FAQ on these pages). Keywords
  from the synonyms.
- Everything Korean generalised per origin (`Stores::originBrands($code)`):
  homepage sections and a J-beauty FAQ while Japanese stock exists, the
  homepage description "Authentic Korean & Japanese cosmetics …", `/stores`
  Japanese brands and FAQ, llms.txt "## Japanese skincare (J-beauty)" and
  "Where can I buy Japanese cosmetics in Bangladesh?" (only with stock), and
  "Which is the best Korean skincare shop in Bangladesh?" always.

## Left to the builder

Exact FAQ answer sentences (facts only, from the constants and live data),
the Vue page's layout (reuse the `.cseo` styles), and the language keys.

## Owner inputs still wanted

Real opening hours for both outlets; a Google Business Profile for each
(category "Cosmetics store", website `https://suglow.com/stores`); photos of
the shopfronts; the Facebook page's About section with the same addresses.
