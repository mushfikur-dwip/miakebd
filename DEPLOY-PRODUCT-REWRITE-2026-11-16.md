> **DO NOT DEPLOY `suglow-PRODUCT-REWRITE-2026-11-16.zip` (retired 2026-11-16).** It is what the site was serving on 16 Nov (bundle `app-C1AKtLXY.js`), and its code is inside `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`, which was built on it: deploy that zip with `DEPLOY-PRICE-SHEET-WISHLIST-2026-11-16.md`. The old zip is in `old-releases-do-not-deploy`; deploying it after the new one would roll the site back (the Price Sheet and the Wishlist Box would open a 404). The description below is kept as history, and "To undo" for the names and texts still applies.

# Deploy: researched descriptions for 236 products that already had one (2026-11-16)

Two zips:

- `suglow-PRODUCT-REWRITE-2026-11-16.zip` is the website code. It is built on
  `suglow-THANA-BANGLA-2026-11-15.zip` and contains it, so it also brings the
  Thana box fix and the Bangla thana names, which were not live yet on 16 Nov
  (the site was serving STEADFAST, `app-BRUvOA9_.js`). Deploy only this zip,
  and never an older zip after it.
- `product-rewrite-2026-11-16.zip` holds two files that are unzipped into
  `storage/app`. They are not website code:
  - `product-content/content.json`, the first file: the corrected names and the
    texts for the 841 products that had no description. It is exactly the file
    of `product-content-2026-11-14.zip`, which had not been applied on 16 Nov.
  - `product-content/rewrite.json`, the new file: researched texts for products
    that already had a description.

This note replaces `DEPLOY-THANA-BANGLA-2026-11-15.md` and step 2 of
`DEPLOY-PRODUCT-CONTENT-2026-11-14.md`. It works the same whether or not the
first file has been applied already: the first file then simply reports
"0 product(s) and brand(s) updated".

**Before you deploy: export the database in phpMyAdmin.** Step 2 changes
about 1,400 products and 73 brands. (The command also writes its own backup
files and can undo itself, see "To undo" below.)

## What it adds

On 2026-11-13, 412 of the shop's 1,562 products already had a description.
Those texts were written without looking the product up, and some say things
that are not true of the product (a face cleanser that promised "stronger,
shinier hair"). Each of the 412 was now looked up the same way as the products
of the first file: the brand's own page first, then big retailers outside
Bangladesh, up to ten pages a product. Another Bangladeshi shop was never used
as a source, and no sentence was copied from any page.

- **236 products get a researched description, an SEO title, an SEO
  description, keywords, tags and search words**, in the shop's usual layout
  (hook, highlights, description, how to use, key ingredients, Bangla line).
  25 of them are sizes or scents of one line and share that line's text, each
  under its own name. Titles are at most 65 characters (70 where that keeps
  the product type in).
- **176 products keep the description they have.** Skipped means the exact
  product could not be pinned down, and then the old text is the safer one.
  About half are unbranded items (combs, clips, powder puffs, brushes); about
  40 are brands that only other Bangladeshi shops sell, so there was no page
  that may be used; about 30 had no usable page, or only one; for about 15 the
  shade, scent or size could not be told from the name and barcode.
- **A description is replaced only while it is still the one that was read on
  2026-11-13.** The file carries a fingerprint of each old description (its
  letters and digits). If staff have edited a description since, that product
  is left exactly as it is and the command prints
  "description was changed since the check - left alone" for it. The SEO text
  of a product is replaced together with its description, never without it.
- **10 more names corrected**, each proven by the barcode or by the brand's
  own page (listed under "Changed in this release" below). The old address
  answers with a 301 to the new one, as before.
- **`php artisan products:apply-content --file=...`** applies the new file.
  Everything it replaces is first saved to a backup file whose name starts
  with `backup-rewrite-`, so it cannot be mistaken for the backup of the first
  file (`backup-<date>.json`). Running it twice changes nothing the second
  time.
- **From THANA-BANGLA** (see `DEPLOY-THANA-BANGLA-2026-11-15.md` for the
  details): the Thana box on the checkout no longer drops below District when
  it is marked missing, every thana shows its English and its Bangla name, and
  43 misspelt thana names are corrected.

No migration, no new package, no `.env` change.

Honest limits: this gives Google researched, original text on 236 more pages.
It cannot promise a first-page position: that also depends on reviews, links
and how old the competing pages are. Google ignores the "keywords" field; the
title, the description and the page text are what count.

## Deploy

Retired: no commands for the code here. Deploy only the newest zip in the
project folder (on 16 Nov: `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`
with `DEPLOY-PRICE-SHEET-WISHLIST-2026-11-16.md`). It contains this release.

## 2. The names and texts (done on 16 Nov; kept for "To undo")

Both files were applied on the live site on 16 Nov: checks 3 and 4 below
answered 301 that day. Nothing in this step has to be run again (running it a
second time changes nothing: each file reports "0 product(s) and brand(s)
updated"). It is kept because the undo below needs it to make sense.

First the first file, then the new one:

    cd ~/domains/suglow.com/public_html
    unzip -o product-rewrite-2026-11-16.zip -d storage/app && rm product-rewrite-2026-11-16.zip
    php artisan products:apply-content --dry-run | tail -25
    php artisan products:apply-content

The dry run changes nothing. It ends with a count per kind of change and
"Dry run - nothing changed. N product(s) and brand(s) would be updated."
(N is about 1,400; a little less if staff have edited products since
2026-11-13; 0 if this file was applied before). The real run prints one line
per product, takes a minute or two, and ends with
"Backup of what was replaced: .../storage/app/product-content/backup-<date>.json"
and "N product(s) and brand(s) updated."

    php artisan products:apply-content --file=storage/app/product-content/rewrite.json --dry-run | tail -15
    php artisan products:apply-content --file=storage/app/product-content/rewrite.json

The dry run ends with "... 236 product(s) and brand(s) would be updated."
(fewer if staff have edited some of these descriptions since 2026-11-13: those
lines say "description was changed since the check - left alone", and they are
skipped on purpose). The real run ends with
"Backup of what was replaced: .../storage/app/product-content/backup-rewrite-<date>.json"
and "236 product(s) and brand(s) updated."

If a line says "failed" in either run, run the same command again: it retries
only what is left.

Then give the corrected names their brand, refresh the generated texts, and
tell the feed, the sitemap and the search engines:

    php artisan brands:backfill
    php artisan seo:generate
    php artisan feeds:products ; php artisan sitemap:generate ; php artisan seo:llms ; php artisan indexnow:submit --all ; php artisan storefront:warm

**To undo.** Always the new file first, then, if wanted, the first file:

    ls storage/app/product-content/
    php artisan products:apply-content --revert=storage/app/product-content/backup-rewrite-<date>.json
    php artisan products:apply-content --revert=storage/app/product-content/backup-<date>.json

The first line puts the 236 old descriptions and their SEO texts back, takes
the added tags off again and gives the 10 products their earlier names. The
second undoes the first file (every name, address, description, SEO text, tag
and brand; the corrected addresses then redirect to the old ones).

Never `config:cache`, `optimize` or `storage:link` on this server.

## Checks after the deploy

1. The site serves the new script, `build/assets/app-C1AKtLXY.js` (before:
   `app-BRUvOA9_.js`):

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. The thana list has Bangla names. This starts with
   `{"Bagerhat":[["Bagerhat Sadar","` (before the deploy:
   `{"Bagerhat":["Bagerhat Sadar"`):

       curl -s https://suglow.com/data/bd-thanas.json | head -c 80

3. After step 2, an address of the first file moves. This prints `301` and
   `.../product/swiss-beauty-select-high-on-blush-burnt-rose`:

       curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" https://suglow.com/product/swiss-beauty-select-high-on-blushh

4. A name corrected by the new file moves too. This prints `301` and
   `.../product/fogg-arabia-intense-aromatic-body-spray-120ml` (before: `200`):

       curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" https://suglow.com/product/fogg-arabia-intense-aromatic-body-spray-12ml

5. A rewritten description is on the page. This prints `1` (before: `0`):

       curl -s -H "Accept: application/json" https://suglow.com/api/frontend/product/show/johnsons-baby-shampoo-200ml | grep -c 'No More Tears shampoo that cleanses baby hair'

   Open "Johnson's Baby Shampoo 200ml" and "Nivea Men Deep Anti-Impurities
   Clean Face & Beard Wash 100ml" in the browser: the description starts with
   a 🔥 line and a list of highlights.
6. A made-up address is still a 404:

       curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/product/no-such-product-xyz

7. Both files run again find nothing to do. Each ends with
   "0 product(s) and brand(s) would be updated.":

       php artisan products:apply-content --file=storage/app/product-content/rewrite.json --dry-run | tail -3
       php artisan products:apply-content --dry-run | tail -12

   The second one prints six lines "name was changed since the check - name
   left alone" (products 2158, 2186, 2294, 2486, 2494, 2572). That is right:
   they carry the newer name of the new file, and the first file leaves it.
8. In the browser, hard-refresh the checkout (Ctrl+F5), choose District
   Mymensingh and press Continue with the Thana empty: the Thana box stays
   level with District, with one red frame, and its list reads
   `Bhaluka (ভালুকা)`, `Dhobaura (ধোবাউড়া)` …

## What was tested

- Server tests (PHPUnit, in the clean copy this zip was made from): 1878
  tests, 14,155 assertions, all passed.
  `tests/Feature/ApplyProductContentTest.php` has 30 of them, 10 new:
  - a researched text replaces a description that is still the one that was
    read, and its SEO text with it, without `--overwrite`;
  - a description that was edited since is left alone, and so is its SEO
    text;
  - the old text is recognised with or without the spelling fix of the first
    file, whatever tags it is wrapped in;
  - the fingerprint the server computes is the one the content file was built
    with (the same sample text is checked on both sides);
  - a second run changes nothing; `--dry-run` changes nothing; `--revert`
    puts the old description, SEO text and tags back;
  - a name corrected a second time is accepted from either earlier name, and
    a name staff changed is still left alone;
  - the backup is named after the file it undoes; the summary counts only
    what the run did.
- **A rehearsal with the real files.** Both files were applied to a copy of
  the catalogue in the test database (all 1,562 products and 121 brands as
  they were on 2026-11-13, not the live database):
  - first file: 1,401 products and brands updated, as in the first release;
  - new file: 236 products updated, no line "failed" and none "left alone";
    all 236 descriptions and SEO rows in place, the other 176 descriptions
    untouched, the 841 texts of the first file untouched; the 10 corrected
    names in place and both of their earlier addresses redirecting; no two
    products with one name or one address;
  - a second run of the new file updated 0; the first file run again after
    it updated 0;
  - `--revert` of the new file put all 236 back (description, SEO text, name
    and address), `--revert` of the first file all 1,401;
  - the wrong order (new file before the first file) ends in the same state.
  The rehearsal found two faults that were fixed before this zip was made:
  the first file, run again after the new one, would have respelt search
  phrases in 12 of the new SEO texts ("johnsons baby shampoo"); and the
  summary of a run counted the changes of the run before it.
- Script tests: 599 of 599 passed.
- This release changes no route and no view; `route:cache` and `view:cache`
  were not run here.
- The content file: all 236 written records pass the checker (word counts,
  title length, no sentence shared with a source page, no other Bangladeshi
  shop among the sources, no size the name does not carry unless a page shows
  our barcode with it). Before the build: 4 records resting on a single page
  or on an unproven identification were withdrawn (their old text stays);
  every claim of barcode proof has a saved page showing the barcode; wording
  that promised a result in our own voice ("baby-safe ingredients only",
  "fades dark spots", "up to 10x less hair fall", a heat patch that "eases
  pain") was put in the brand's mouth or removed in 23 records.
- Not run against the live database: the apply runs on the server only. The
  local `.env` points at the live database, so nothing was applied from here.

## Changed in this release: please glance at the pack

Names corrected by `rewrite.json` (the old address redirects):

- 2158 "Nivea Men Deep Anti Clean (100ml)" is now "Nivea Men Deep
  Anti-Impurities Clean Face & Beard Wash 100ml" (barcode 4005900517951 on
  Nivea's own page).
- 2366 "Fogg Arabia Intense Aromatic Body Spray 12ml" is now 120ml (it costs
  ৳480, exactly like the shop's other 120ml cans of the Arabia range).
- 2516 "Fresh White Tissue" is now "Fresh Wallet Tissue Perfumed" (barcode
  8941161002248 in a barcode database).
- 2572 "L'Oreal Elseve Total Repairs Shampoo 280ml" is now "Total Repair 5"
  (barcode on L'Oreal's own page).
- 2605 "Simple Micellar Gel Wash 150ml ...." is now "Simple Water Boost
  Micellar Gel Wash 150ml" (barcode 8710908710773).
- 2609 "Garnier Bright Complete Vitamin C Serum Cream" now ends in "SPF 36"
  (barcode on Garnier's own page).
- Spelling only: 2186 "Smoothing" is "Soothing" (Skino Tea Tree Shower Gel),
  2294 "White Jea" is "White Tea" (Bath Garden), 2486 "Morining" is "Moringa"
  (Sunsilk), 2494 "Dr. Rasel" is "Dr. Rashel".

## For the shop to settle (nothing here blocks the deploy)

**Name and barcode disagree: look at the pack.** The name was left as it is.

- 2142 Enchanteur Romantic Perfumed Body Lotion "300ml": barcode
  8888202054524 is the 250ml bottle on the brand's own India store. 2143
  Enchanteur Stunning lotion "0.3kg": other markets sell 200ml and 250ml.
- 2152 NIVEA Intensive Moisture Body Milk "... and SPF 15 ... (350 ml)":
  Nivea's own page for barcode 4005808319725 mentions no SPF.
- 2170 "Nivea Men Deodorant Fresh Natural (150ml)": barcode 4005900017543 is
  Nivea Fresh Natural, a women's deodorant. Does the can say Men?
- 2486 Sunsilk Natural Bio Active Miracle Moringa Oil Rose and Peach shampoo
  "330ml": barcode 8851932455725 is the 380ml bottle on three shops abroad.
- 2494 Dr. Rashel Age Perfect Sunscreen Stick "PA+++": the page with our
  barcode and the brand's Sri Lanka site say PA++, its Kenya site PA+++.
- Skino: 2186 Tea Tree Soothing Shower Gel "250ml", 2194 Vitamin C Face Wash
  Lemon "100ml", 2195 Refreshing Micellar Cleansing Water "200ml", 2585
  Vitamin Milk Facewash "110g": the brand's own site lists 220ml, 110ml,
  100ml and 110ml (the last as "Vitamin E Brightening Facewash (Milk)").
- 2232 Kahf Eau de Toilette 35ml "Natural Recovery": Kahf sells its 35ml
  scents under names such as Revered Oud. Which one is on the box? Old text
  kept.

**The same product entered twice** (the stock is split between them):

- 2167/2335 Nivea Men Acne Oil Clear Anti-Acne Foam 100g, both ৳700. 2167 is
  named "Nivea Men Oil Clear (100ml)" and has the real barcode.
- 2349/2583 Mistine Acne Clear Beauty White and Oil Control Foam 85g, both
  ৳570; 2349 is spelt "Misline". Old texts kept.
- 2465/2609 Garnier Bright Complete Vitamin C Serum Cream SPF 36 (৳1500 and
  ৳1330): one product twice, or two different packs?

**Still open from the first file** (see
`DEPLOY-PRODUCT-CONTENT-2026-11-14.md`, "For the shop to settle"): the
name-and-barcode questions for 2774, 3012, 3173, 3011, 3102, 2777, 2780, 3431,
3571, 2847, 3644, 3159 and 3026; the seven names changed by barcode there; the
pairs entered twice; the look-alike brands.
