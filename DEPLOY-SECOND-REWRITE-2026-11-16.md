# Deploy: new texts for the products that kept their old description (2026-11-16)

One small zip: `product-second-rewrite-2026-11-16.zip`. It holds one file,
`product-content/second-rewrite.json`, which is unzipped into `storage/app`.
It is **not** website code and there is no code zip with it: nothing in the
website's code changed.

It works with the code that is live today (PRODUCT-REWRITE, bundle
`app-C1AKtLXY.js`) and equally with `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`,
which is waiting in the project folder. The order does not matter: apply this
file before or after that code deploy.

**Before you run it: export the database in phpMyAdmin.** The file changes the
description of 195 products. (The command also writes its own backup file and
can undo itself, see "To undo".)

## What it does

The PRODUCT-REWRITE release of 16 Nov rewrote 236 of the 412 products that
already had a description. 176 kept their old text, because no two usable pages
about the exact product could be found. This file is the second try for those
176, done three other ways, and it also puts right two faults found on the way.

**1. New texts for 159 of the 176.** Each gets a description, an SEO title, an
SEO description, keywords, tags and search words, in the shop's usual layout.

- **34 researched as usual.** For brands that are sold only in Bangladesh
  (Rajkonna, Lavino, Skin'O, Let Me Glow, Lily, Lata Herbal) the brand's own
  site was read this time; before, it was wrongly treated as "another
  Bangladeshi shop". Unilever Bangladesh's own shop was read for its Sunsilk and
  Glow & Lovely packs. A few others (Garnier, Simple, TRESemmé, Ellips, Mistine,
  8 The Thalasso, Bioaqua, YC, Innsaei) could be read on pages that failed
  before. Another Bangladeshi shop was never a source, and no sentence was
  copied.
- **1 about the whole line** (FOGG Arabia Body Spray): the text is true of the
  Arabia range and names no single scent.
- **124 written from the product's own name and the shop's own photo.** These
  are the combs, clips, bangles, earrings, attars and pocket perfumes, and the
  branded packs for which no trustworthy page exists. Such a text says only
  what the item is, what its photo shows ("as pictured") and how to order it.
  It states no material, size, count, scent, ingredient or performance that the
  name does not carry, and a claim in the name ("Waterproof", "Long Lasting",
  "Premium") appears only as the seller's word ("sold as ...", "the name calls
  it ..."). These texts are short on purpose: 40 to 110 words.
- These 124 pages do **not** carry the line "Authentic Import by Suglow": they
  carry "Cash on Delivery | Delivery All Over Bangladesh". Products with a
  Bangladesh barcode, or written from a Bangladeshi brand's own site, carry
  "100% Original Product | Cash on Delivery | Delivery All Over Bangladesh".

**2. 17 of the 176 still keep their old text**, and so does 1 more (see fault B).
For 15 of them the shop's own photo does not show what the name says, so
nothing can be written until the shop says which is right. They are listed
under "For the shop to settle".

**3. Fault A, put right: "Authentic Import" on packs made for Bangladesh.**
The first two files put the line "Authentic Import by Suglow" under the
highlights of every page. On 13 of those pages the product has a barcode issued
in Bangladesh or its own text says "made in Bangladesh" (Jui hair oils, Sepnil
soaps, Lily face washes, Pond's Vanishing Cream, Glow & Lovely BB Cream 18g,
Fresh Wallet Tissue, Ultra Sensitive Toothbrush, Skin'O Herbal Hair Oil, NIOR
Tea Tree Face Wash). On these the line becomes "100% Original Product | Cash on
Delivery | Delivery All Over Bangladesh". Nothing else on those pages changes.

**4. Fault B, put right: 25 products were missed on 13 Nov.** The catalogue
snapshot of 13 Nov counted them as "no description", but they had a short one.
So the first file's researched text was refused for them by the server ("has
its own description - left alone", which was the right thing for it to do), and
the rewrite never looked at them.

- 18 of them now get the researched text that was written for them in the
  first file: 2153, 2171, 2173, 2176, 2177, 2180, 2181, 2182, 2206, 2208, 2211,
  2213, 2214, 2215, 2216, 2236, 2241, 2619. Two of these carried **another
  product's text**: 2206 Skino Onion Hair Oil had the Herbal Hair Oil text, and
  2215 Garnier Men Turbo Bright Duo Foam had an OilClear face wash text. 2619
  Sadoer Hand Mask had a list of search phrases where the description belongs.
- 6 get a new text: 2237, 2239, 2240 (Lily body washes, from Lily's own site),
  2165, 2172, 2217 (from name and photo).
- 1 keeps its text: 2218, see the first question below.

**A description is replaced only while it is still the one that was read.**
Every row carries a fingerprint of the text it replaces. If staff edit a
description before this file is applied, that product is left exactly as it is
and the command prints "description was changed since the check - left alone".
On 16 Nov at 22:30 all 195 rows were compared with the live site: every one
would apply.

No name is changed by this file, so no address moves. No migration, no new
package, no `.env` change.

Honest limits: a text written from a name and a photo is honest but thin. It
gives Google a clean title, description and page text in place of unchecked
claims; it will not rank like a researched page.

## Upload

Upload `product-second-rewrite-2026-11-16.zip` to `public_html` (File Manager),
then open SSH. Never extract with File Manager; use the commands below. The site
stays up: there is no `php artisan down` in this deploy.

## Commands

One-click line:

    cd ~/domains/suglow.com/public_html && unzip -o product-second-rewrite-2026-11-16.zip -d storage/app && rm product-second-rewrite-2026-11-16.zip && php artisan products:apply-content --file=storage/app/product-content/second-rewrite.json && php artisan seo:generate ; php artisan feeds:products ; php artisan sitemap:generate ; php artisan seo:llms ; php artisan indexnow:submit --all ; php artisan storefront:warm

Or line by line (this way you see the dry run first):

    cd ~/domains/suglow.com/public_html
    unzip -o product-second-rewrite-2026-11-16.zip -d storage/app && rm product-second-rewrite-2026-11-16.zip
    php artisan products:apply-content --file=storage/app/product-content/second-rewrite.json --dry-run | tail -12
    php artisan products:apply-content --file=storage/app/product-content/second-rewrite.json
    php artisan seo:generate
    php artisan feeds:products ; php artisan sitemap:generate ; php artisan seo:llms ; php artisan indexnow:submit --all ; php artisan storefront:warm

The dry run changes nothing and ends with "Dry run - nothing changed. 195
product(s) and brand(s) would be updated." (fewer if staff have edited some of
these descriptions since 16 Nov: those lines say "description was changed since
the check - left alone", and they are skipped on purpose). The real run prints
one line per product and ends with

    Backup of what was replaced: .../storage/app/product-content/backup-second-rewrite-<date>.json
      SEO text                           about 165
      description rewritten              195
      search words                       about 165
      tags                               about 165
    195 product(s) and brand(s) updated.

If a line says "failed", run the same command again: it retries only what is
left.

**To undo.** This file first, before the two older backups:

    ls storage/app/product-content/
    php artisan products:apply-content --revert=storage/app/product-content/backup-second-rewrite-<date>.json

That puts the 195 old descriptions and their SEO texts back and takes the added
tags and search words off again. The backups of the two earlier files
(`backup-rewrite-<date>.json`, `backup-<date>.json`) are separate and are not
touched.

Never `config:cache`, `optimize` or `storage:link` on this server.

## Checks after the deploy

1. A text written from name and photo is on the page. This prints `1`
   (before: `0`):

       curl -s -H "Accept: application/json" https://suglow.com/api/frontend/product/show/tip | grep -c 'tiny forehead dot'

2. The "Authentic Import" line is gone from a Bangladesh-made product. This
   prints `0` (before: `1`):

       curl -s -H "Accept: application/json" https://suglow.com/api/frontend/product/show/jui-multi-vitamin-coconut-hair-oil-200ml | grep -c 'Authentic Import'

3. The onion hair oil no longer carries the herbal hair oil's text. This prints
   `0` (before: `1`):

       curl -s -H "Accept: application/json" https://suglow.com/api/frontend/product/show/skino-onion-hair-oil-hair-regrowth-strengthening-with-blackseed-100ml | grep -c 'Herbal Hair Oil is enriched with 12'

4. The file run again finds nothing to do. It ends with "0 product(s) and
   brand(s) would be updated.":

       php artisan products:apply-content --file=storage/app/product-content/second-rewrite.json --dry-run | tail -3

5. In the browser open "Tip", "Rajkonna Sunscreen SPF 40 PA+++ (60gm)" and
   "Jui Multi Vitamin Coconut Hair Oil 200ml": the description starts with a
   🔥 line and a list of highlights, and the Jui page says "100% Original
   Product" under them.

If you ever run the two earlier files again (nobody has to): each still ends
with "0 product(s) and brand(s) would be updated", but `rewrite.json` now prints
11 lines "description was changed since the check - left alone" and
`content.json` prints 8 lines "left alone" (the six names of the old note, plus
2241 and 2370). That is right: those are the pages whose line this file
corrected.

## What was tested

- **A rehearsal with the real file.** In the test database (a copy of the
  catalogue as it was on 13 Nov, with the 25 missed descriptions put in as the
  live site showed them on 16 Nov; not the live database), the two earlier
  files were applied first, then this one:
  - a dry run changed nothing and announced 195;
  - the real run updated 195, no line "failed", none "left alone"; every new
    description, SEO title, SEO description and keyword list was in place; on
    the 12 pages where only the line was corrected, nothing but that line
    changed; all 1,367 other products were exactly as before; no two products
    with one name or one address, and no new page shares an SEO title with
    another page;
  - a second run updated 0; the two earlier files run again updated 0;
  - `--revert` put all 195 back exactly;
  - a description edited by hand before the run was left alone, and so was its
    SEO text.
  The rehearsal of this final file (2 tests, 4,850 assertions) ran on the
  PRICE-SHEET-WISHLIST code; an earlier build of the file (184 of the 195
  rows) passed the same rehearsal on the live PRODUCT-REWRITE code. The
  command that applies the file is byte-for-byte the same in both. The
  rehearsal of the two earlier files still passes too (2 tests, 19,812
  assertions).
- **The whole test suites**, in a clean copy outside the project. On
  PRODUCT-REWRITE (live): PHPUnit 1878 tests, 14,155 assertions; script tests
  599 of 599. On PRICE-SHEET-WISHLIST (the newest zip): PHPUnit 1998 tests,
  14,764 assertions; script tests 671 of 671. All passed. This release changes
  no code, so these show only that the code the file runs on is sound.
- **Every row against the live site** (read-only): all 195 would apply.
- **The texts.** Every record passes the checker (word counts, title length,
  no sentence shared with a source page or with the shop's old text, no other
  Bangladeshi shop among the sources, no size the name does not carry). Helpers
  wrote the first drafts; a second pass compared every researched text with its
  saved pages and every name-and-photo text with its photo; then all of them
  were read through once more by hand and 71 were corrected. What was
  taken out: invented detail ("the cap does not leak in a travel bag", "Suglow's
  own attar range", "the colour that arrives matches the photo"), claims about
  germs, dandruff, hair growth and dark spots, and origins read off a picture.
- Not run against the live database: the apply runs on the server only. The
  local `.env` points at the live database, so nothing was applied from here.

## For the shop to settle (nothing here blocks the deploy)

**Urgent: is this food or henna?**

- 2218 "Kashmiri Premium Dates Rose Flavored (25gm)", ৳30: the pack in the
  photo is a cone and reads "কাশ্মীর ... মেহেদী". It looks like a mehedi
  (henna) cone. The name and the description on the site call it dates and
  describe it as a snack. Please check the pack and correct the name and the
  text by hand. Nothing was changed.

**The photo does not show what the name says** (old text kept; tell us which is
right and the text can be written):

- 2398 "Premium Parts" and 2399 "Regular Parts": the photos show ladies'
  purses. Should the names say "Purse"?
- 2539 "Hair Comb M": the photo shows a "Hair Combo" pack (a brush, two clips
  and a scrunchie). 2540 "Hair Comb B": the photo shows a paddle hairbrush.
- 2537 "Baby Butterfly Hair Clips Set": the photos show bow clips, no
  butterfly. 2559 "Mini Hair Claw Clips Jar": the picture is labelled "Cute
  Dino Toothpick Holder". 2523 "Premium Ring": the photo shows a hand wearing
  about a dozen different rings.
- 2404 "Blue Bird Perfume 80ml": box and bottle in the photo say 100ml.
- 2382 "YC Whitening Aloe Vera Extract Facewash 100ml": the tube in the photo
  says Green Tea Extract.
- 2162 "Skino Extreme Moisturizing Face Cream ... (70gm)": the photo shows
  Skin'O Hydration Boost Gel Moisturizer, 50ml.
- 2175 "Lotus Herbals Safe Sun UV Screen Matte Gel PA+++ SPF 30": Lotus's own
  site lists this gel only as SPF 50, and the tube in the photo prints SPF 50.
- 2226 "ROREC SADOER SPF60+ PA+++ ... 30g": the photo shows a Sadoer "White
  Sunscreen" pouch marked SPF 50 PA+++.
- 2201 "FOGG Red Body Spray ... (25ml)": the photo shows a tall Fogg Intense
  bottle, not a 25ml can.
- 2219 "ORI Sauvage Perfume For Men 100ml", ৳2150: the photo shows a Dior
  Sauvage box. If the bottle is not Dior's, the photo should be changed.
- 2264 "Nogtika Artificial Nails": the photo is the same "Romantic Cool" box as
  2242 "Cool 12/24pcs Press-On Nails" (both ৳200). One product entered twice?
- 2234 "Uniq Wholesale Perfume Assortment": a mixed lot, not one product.
- 2482 "Ginbi Avocado Ice Cream Body Scrum": is it a scrub or a serum?

**Written, but please glance at the pack:**

- 2468 "Pocket Sunscreen Minimum Size **Minimum** Protection": the pack in the
  photo says "minimum size, maximum protection". The SEO title leaves the
  phrase out; the name should be corrected by hand.
- 2224 Pazium sunscreen: the name says PA++++, the bottle in the photo PA+++.
  The text gives only SPF 50+.
- 2217 Sunsilk Black Shine Shampoo 300ml "Made in Malaysia": barcode
  8851932355131 is a Thai one, and shops abroad list it as the Thai bottle. The
  new text does not say where it is made.
- 2299 Sunsilk Hijab Segar & Anti Rambut Gugur "Shampoo": barcode
  8851932373531 is the conditioner on Sunsilk Malaysia's site; the pack in the
  photo says Shampoo. Is the barcode typed right?
- 2407 "Fogg Mobile Pack Nich Perfume": the can says "Nice".
- 2437 "Nivea Attar Roll On" and 2438 "212 Men Aqua Limited Edition": the boxes
  name Taha Perfumes as the maker. The texts call them attars and name no maker.
  2263 "Ator Best Quality": the box in the photo carries another famous perfume
  name; the text does not repeat it.
- 2528 "Acne Pimple Master Patch": the photo shows a COSRX pack, but barcode
  6971696612027 is not a Korean code. The text names no brand.
- 2269 "Earring Mid Pro", ৳50: the photo shows a card of 24 studs and two more
  strips. The text does not say what one order contains: please add that.
- 2582 "Lotus Herbals Oil Control Facewash 100g": the tube says "Teatreewash".
  With that word in the name it could be researched properly.
- 2344 to 2348 "Skin Whitening ... Facial Cleanser": these are Let Me Glow
  products (the barcodes are on Let Me Glow's own site); the names do not say
  so. 2348's photo shows a YC tube although its barcode is Let Me Glow's.
- 2272 "Foreign Pocket Perfume": the photo shows the Firnas Secret Code pocket
  perfume, which is also product 2458 (both ৳130).

**The same product entered twice** (the stock is split between them): 2237 and
2449 (Lily Whipped Shea Body Wash), 2240 and 2447 (Lily Melon Fresh), 2165 and
2350 (Mistine Bright & Hydrate), 2169 and 2357 (Lavino Neem), 2349 and 2583
(Mistine Acne Clear).

**Not changed, for you to know:** many photos of unbranded items are graphics
with printed claims ("premium quality", "latex free", "1 pair"). The new texts
repeat none of them. Skin'O products keep the "Authentic Import" line: their
barcodes are not Bangladeshi ones, so where they are made was not settled here.

**Still open from the earlier notes:** the questions in
`DEPLOY-PRODUCT-REWRITE-2026-11-16.md` and `DEPLOY-PRODUCT-CONTENT-2026-11-14.md`
("For the shop to settle").
