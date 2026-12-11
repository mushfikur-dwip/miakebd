> **DO NOT DEPLOY `suglow-PRODUCT-CONTENT-2026-11-14.zip` or `product-content-2026-11-14.zip` (retired 2026-11-16).** Both are replaced. The code is inside `suglow-PRODUCT-REWRITE-2026-11-16.zip`, and the names and texts (the same `content.json`, unchanged) are inside `product-rewrite-2026-11-16.zip`. Follow `DEPLOY-PRODUCT-REWRITE-2026-11-16.md`: its step 2 applies this file and then the new one. The old zips are in `old-releases-do-not-deploy`. The description below is kept as history; the questions under "For the shop to settle" are still open.

# Deploy: corrected product names, and a description, tags and SEO text for 841 products (2026-11-14)

Two zips:

- `suglow-PRODUCT-CONTENT-2026-11-14.zip` is the website code. It is built on
  `suglow-PRODUCT-PHOTOS-2026-11-14.zip`, which the site was serving when this
  was written (bundle `app-B1EMzRB6.js`). Deploy only this zip, and never an
  older zip after it.
- `product-content-2026-11-14.zip` holds one file,
  `product-content/content.json` (3 MB): the corrected names and the new
  texts. It is not website code: it is unzipped into `storage/app`.

**Before you deploy: export the database in phpMyAdmin.** Step 2 rewrites
about 1,330 products and 73 brands. (The command also writes its own backup
file and can undo itself, see "To undo" below.)

## What it adds

On 2026-11-13 the shop had 1,562 products. 1,150 of them had no description at
all, so Google had nothing to rank, and about 1,190 had a name with a spelling
mistake, a half-typed word or ALL CAPITALS ("sunscreem", "De cons truct",
"DOVE CIOUD FORM BODYWASH UITRA MOISTURE 400 MI",
"Colour red o red o red o ME 50ml"). Every product without a description was
looked up on the web: the brand's own page first, then big retailers outside
Bangladesh, up to ten pages a product. Another Bangladeshi shop was never used
as a source, and no sentence was copied from any page.

- **1,192 product names corrected** (spelling, capitals, spacing, a missing
  brand). For 474 of them a word in the address changes. The old address
  answers with a 301 to the new one, for the product page and for the product
  API, so Google results, Facebook posts, ads and saved carts keep working.
  The old spelling stays in the product's "Search words", so the shop's own
  search still finds it.
- **56 of those names were wrong or incomplete in a fact** (size, shade,
  line or brand), and were changed only where the barcode or the brand's own
  page proves it. Examples:
  "Vaseline Lotion Deep Restore - 400ml" is the 320ml bottle;
  "Johnson's Baby Oil - 200ml" is 125ml; "Pantene miracles biotin strenght
  shampoo 400ml" is 300ml; "Sasi sun cool spf35pa+++50ml" is a loose powder,
  50g; three blushes all typed "Select High on Blush" are Sweet Pink, Burnt
  Rose and Pretty Peach; "Pure Matte Lipstick #216 / #226" are Lust On and
  Expresso; "Cream It Up Blusher Natural Flush" is Rosy Cheeks (the real
  Natural Flush is product 3003); "skinfit skintint FT01" is by MARS.
- **841 products get a description, an SEO title, an SEO description, keywords
  and tags**, in the shop's usual layout (hook, highlights, description, how to
  use, key ingredients, Bangla line). 206 of them are shades or sizes of one
  line and share that line's text, each under its own name. Titles are at most
  65 characters (70 where that keeps the product type in) and end in
  "Price in Bangladesh | Suglow" or "Price in BD | Suglow".
- **309 products get no text**: 280 were researched and skipped, 29 are
  unbranded items (bangles, combs, bags) that were not researched. Skipped
  means the exact product could not be pinned down: no shade or size in the
  name, name and barcode disagreeing, a brand sold only by other Bangladeshi
  shops, or only one page to go on. They keep their empty description.
- **No description or SEO text somebody wrote is replaced.** Where a misspelt
  word was corrected in a product's name, the same word is corrected inside
  the text somebody wrote for it, and nothing else (about a dozen
  descriptions and a few dozen SEO texts).
- **73 brands**: 68 renamed ("HIMALOYA" to "Himalaya"), 5 twins folded into
  the real brand ("SKINIOO4" into "SKIN1004"; the twin's page redirects). 40
  products move from a mistyped brand to the real one.
- **`php artisan products:apply-content`** writes all of this in. It refuses to
  rename a product whose name was changed since 2026-11-13, to take a name
  another product already has, and to replace a description or SEO text
  somebody wrote by hand. Everything it replaces is first saved to a backup
  file. Running it twice changes nothing the second time.

No migration, no new package, no `.env` change. The page script does not
change.

Honest limits: this gives Google real, original text on 841 pages that had
none, with the words shoppers in Bangladesh search for. It cannot promise a
first-page position: that also depends on reviews, links and how old the
competing pages are. Google ignores the "keywords" field; the title, the
description and the page text are what count.

## Deploy

Retired: no commands here. Follow `DEPLOY-PRODUCT-REWRITE-2026-11-16.md`: its step 2
applies this release's `content.json` (unchanged) and then `rewrite.json`,
and it tells how to undo both.

## Checks after the deploy

Retired: the checks are in `DEPLOY-PRODUCT-REWRITE-2026-11-16.md` (its checks 3, 6
and 7 are the ones of this release).

## What was tested

- Server tests (PHPUnit, in the clean copy this zip was made from): 1812
  tests, 13,716 assertions, all passed. `tests/Feature/ApplyProductContentTest.php`
  has 20 of them:
  - a misspelt name is corrected and the old address redirects, for the page
    and for the product API; a change of capitals alone keeps the address;
  - a name staff changed since the check is left alone, and two products
    never end up with one name;
  - a page without a description gets one; a description somebody wrote is
    kept and only its spelling fixed (`--overwrite` replaces it);
  - generated SEO text is replaced, hand-written SEO text only has its
    spelling fixed; tags and search words are added without removing any;
  - a brand is renamed and its old page redirects, a twin brand is folded
    into the real one, a product under a wrong brand moves to the right one;
  - `--dry-run` changes nothing, `--revert` puts everything back, one failing
    product does not stop the rest, a missing or foreign file is an error;
  - the admin product form also leaves a redirect behind when staff rename a
    product by hand;
  - a second run changes nothing, also when the database hands the keywords
    back re-spaced (MySQL does), and a search word with a comma in it is
    added once, not again on every run.
- **A rehearsal with the real file.** `content.json` was applied to a copy of
  the catalogue in the test database (all 1,562 products and 121 brands as
  they were on 2026-11-13, not the live database): 1,401 products and brands
  updated, no line "failed" and none "left alone"; every corrected name in
  place, no two products with one name or one address, all 474 moved
  addresses redirecting, 841 descriptions and SEO rows written, no
  description somebody wrote replaced. A second run updated 0. `--revert`
  put all 1,401 back, name for name and address for address. The rehearsal
  found three faults that were fixed before this zip was made: two pairs of
  products whose corrections crossed, so that one product's old address
  would have opened the other product; search words growing on every run;
  and a misleading "left alone" line on a second run.
- Script tests: 576 of 576 passed.
- `route:cache` was run with the new redirect handlers in place, and the
  redirect tests passed through the cached routes.
- The content file: every one of the 1,121 written records passes the checker
  (word counts, title length, no sentence shared with a source page, no other
  Bangladeshi shop among the sources, no size the name does not carry unless a
  page shows our barcode with it). Three more passes over all of it: records
  resting on a single page were re-researched (4 corrected, 13 turned into
  skips); a claim of barcode proof without a saved page showing the barcode
  was withdrawn in 95 records and 12 unproven sizes were taken out; wording
  that promised a medical result in our own voice was put in the brand's
  mouth or removed.
- Not run against the live database: the apply runs on the server only. The
  local `.env` points at the live database, so nothing was applied from here.

## For the shop to settle (nothing here blocks the deploy)

**Name and barcode disagree: look at the pack.** No text was written for
these, and the name was left as it is.

- 2774 Dove 1L "Rose x Aloe Vera": barcode 4710094111143 is Lavender &
  Chamomile. Product 3687 may hold the swapped barcode.
- 3012 SHEGLAM Color Bloom blush "Float On": barcode is the shade Love Cake.
  3173 "Swipe Right": barcode is Hush Hush (Swipe Right ends in ...255).
  3011 "Bellini Brunch" is a shade of the Glow Bloom highlighter, not of the
  blush. 3102 Complexion Boost Concealer has no shade in its name.
- 2777 Tresemme Bond Repair PeptideBond+ Conditioner: a shop abroad lists
  barcode 8999999535445 as Hair Fall Control Conditioner. 2780 Tresemme Scalp
  Care with Niacinamide: the barcode page describes tea tree oil and ZPTO.
- 3431 Vaseline "Gluta Hya Burst Serum Advance Lotion": which variant and
  size? 3571 Sunsilk Black Shine "330ml": barcode is a 400ml bottle.
  2847 SKIN1004 Water-Fit Sun Serum "30ml": the brand makes 50ml and 100ml.
- 3644 Olay "Natural White" night cream: the pack on the web reads Natural
  Aura. 3159 Sadoer sunscreen: packs read PA+++, our name PA++++.
  3026 MARS Matte Mousse Foundation #105: the brand lists no shade 105.

**Changed by barcode: please glance at the pack.** 3440 Vaseline Deep Restore
(now 320ml), 3617 Johnson's Baby Oil (now 125ml), 2779 Pantene Biotin Strength
(now 300ml), 3691 Nivea Super C+ serum (now 320ml), 2799 and 2800 Dot & Key
sunscreens (now 50ml), 3490 MARS Matte Mousse Lipstick (now 04 Trend Setter;
3491 stays 07 Celebrity).

**The same product entered twice.** Each pair should become one product (the
stock is split between them now): 2730/2331 and 2731/2687 (Sasi powders; one
barcode of each pair is mistyped), 2828/3023 (The Ordinary Niacinamide; 2828's
barcode lacks its last digit), 2691/3745/2254 (Sadoer collagen mask),
3569/2837 (Bioaqua collagen mask), 2876/3290 (SKIN1004 Tone Brightening
ampoule 30ml; 3290 costs only ৳220), 2875/2974, 2973/3213 (Medicube gel
masks), 3085/2902 (Medicube Kojic toner), 2814/3607 (The Face Shop cleanser),
3055/2531 (Rhode lip tint), 3715/3267 and 2850/2845 (Beauty of Joseon),
2688/2776 (Dove 1 Minute conditioner), 2723/3052 (Lady Speed Stick),
3612/2794 (Johnson's cornstarch powder), 3173/3013 (SHEGLAM Hush Hush),
2630/2788 (SHEGLAM Complexion Pro foundation "60ml"), 2184/2338 and 2188/2599
(Skino), 2472/2603 (Lameila cream), 2936/3754 (Swiss Beauty Liquid Concealer
11).

**Look-alike brands, no text written.** "Laicme" compacts 2652, 2997, 2656
(not Lakme), 2657 "Only Touch Fit Me" (not Maybelline), 2996 "Studio Fix"
(the barcode is not MAC's).
