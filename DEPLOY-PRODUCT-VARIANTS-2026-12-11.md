# Deploy: variants (size, colour, own price) on the Add Product form; 50 / 100 / 200 ml recommended (2026-12-11)

Zip: `suglow-PRODUCT-VARIANTS-2026-12-11.zip`, built on `suglow-ADD-ORDER-OFFERS-2026-12-11.zip`
(which was not deployed: on 2026-12-11 the live bundle is still `app-DBgiWhez.js`). New bundle:
`app-CwIK9QLb.js`. No migration of its own, no new package.

**Deploy THIS zip only, instead of ADD-ORDER-OFFERS.** It contains all of ADD-ORDER-OFFERS, CASH-RESEND,
MASCOT-AI, MASCOT-STAGE-1, RECEIPT-WORDING and E-RECEIPT. Never deploy an older zip after it.

**Because ADD-ORDER-OFFERS, CASH-RESEND and MASCOT-AI were never deployed, this deploy also brings
them:** Add Order's % discount / campaign prices / automatic coupon, the cash "saved twice" fix and the
mascot / AI Helper page switched OFF, with MASCOT-AI's three migrations and `seo:llms`. What those do:
`DEPLOY-ADD-ORDER-OFFERS-2026-12-11.md`, `DEPLOY-CASH-RESEND-2026-12-07.md` and
`DEPLOY-MASCOT-AI-2026-12-06.md` (their sections still apply; only their commands are replaced by the
ones below).

## What the owner asked

2026-12-11, a screenshot of Products -> Add Product: "product ar varient ami add product page theke add
korte parbo amon system chai, jodi varient na thake tahole no varient select korbo ar varient thakle size
color wise varient select korte parbo, chaile 2 tai size and color dite parbo ar jodi chai only size
varient tahole seta oo possible, ami chaile alada varient a alada price set korte parbo ... make plan
annalize other site varient system and execute it". While the form was being checked in the browser:
"in recomendation keep 50 ml , 100 ml 200 ml".

Plan and the comparison with Shopify / WooCommerce / Daraz / Shopee:
`docs/superpowers/specs/2026-12-11-product-variants-on-add-product-design.md`.

## What changes on Products -> Add Product

Under Buying price / Selling price there is a new **Variants** block.

- **No variants** (chosen at the start): the form works exactly as before.
- **Has variants (size, colour ...)**: every variant type from Settings -> Product Attributes is one line
  of buttons (Size: S, M, L ... / Color: Red, Blue ...). Tick the values this product comes in.
  - Ticks in one type only (just sizes) = one variant per size.
  - Ticks in two types (sizes and colours) = every combination (S / Red, S / Blue, M / Red ...).
- **Recommended sizes: 50 ml, 100 ml, 200 ml** are always among the Size buttons, also when Settings does
  not have them yet. The first tick saves the value into Settings -> Product Attributes (and makes the
  "Size" type if the shop has none) and ticks it. If the shop has a type called "Volume", they sit there
  instead. "100ML" typed by hand earlier counts as "100 ml": nothing is offered twice.
- **A price per variant.** Below the buttons there is one row per variant: name, price, SKU / barcode.
  Each row starts at the Selling price and follows it until its own price is typed. "Same price for all"
  + Apply fills every row. The line above the rows says how many variants will be made and the lowest
  price (the price the website lists the product "from").
- **SKU / barcode per variant.** Leave it empty and a 20-digit one is made, like the product's own SKU.
  A typed one must be digits, not the product's own SKU, and not used by another product or variant.
- **Take a combination out** with the cross (S / Blue does not exist); it waits under "Taken out:" and
  one click puts it back.
- **"+ New"** at the end of a line adds a value to that type, **"+ New variant type"** adds a type
  (e.g. Shade). Both are saved straight into Settings -> Product Attributes.
- At most 100 variants in one save. With "Has variants" chosen and nothing ticked, the save is stopped
  with a plain message. An error on one variant shows under that row, with only the wrong box outlined,
  and in the red summary at the top ("Variant 2: that SKU already belongs to another product or variant").
- **Stock** is added afterwards as for any product (Purchase / Stock page), per variant.
- **Editing a product**: the block is replaced by one line; variants of a saved product are added and
  changed on the product's own page, Variations tab, as before.

The variants are saved in the same tables the Variations tab always used, so the till, the website
product page, stock, purchases and barcode printing show them with no other change.

## A bug fixed on the way

Product page -> Variations -> Add: on a product with an EAN-13 or UPC-A barcode the pop-up answered
"invalid" about nine times in ten when the SKU was left on automatic. The 20-digit automatic SKU went
whole into the barcode drawer, which read its 13th digit as a check digit. The barcode picture is now
drawn from the last 12 (EAN-13) / 11 (UPC-A) digits; a correct 13 / 12-digit SKU is drawn as typed.

## Who can do what

- Adding a variant type or value from the form needs **Settings or "Products: create"** (it was Settings
  only), the rule the brand quick-add has. Renaming and deleting stay Settings only.
- The brand quick-add's "Save" button on the same form is a real button now (it was plain text: its CSS
  class did not exist).

Not changed: the product list, the product page and its Variations tab (except the barcode fix), POS,
website, stock, purchases.

Files: `app/Http/Requests/ProductRequest.php`, `app/Services/ProductService.php`,
`app/Services/ProductVariationService.php`, `app/Http/Controllers/Admin/ProductAttributeController.php`,
`app/Http/Controllers/Admin/ProductAttributeOptionController.php`, `lang/{en,bn,ar}/all.php` (11
`message.variant_*` lines), `resources/js/services/productVariants.js` (new),
`resources/js/components/admin/products/ProductVariantBuilderComponent.vue` (new),
`resources/js/components/admin/products/ProductCreateComponent.vue`,
`resources/js/languages/{en,bn,ar}.json` (section `product_variants`, 34 labels); tests
`tests/Feature/ProductVariantsOnCreateTest.php`, `tests/js/productVariants.test.js`.

## Steps

Before: phpMyAdmin -> Export (MASCOT-AI's three migrations add six tables and one sidebar row).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-PRODUCT-VARIANTS-2026-12-11.zip
    php artisan down
    unzip -o suglow-PRODUCT-VARIANTS-2026-12-11.zip
    rm suglow-PRODUCT-VARIANTS-2026-12-11.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print three lines ending in DONE:
`2026_12_05_000001_create_adviser_daily_counts_table`, `2026_12_05_000002_add_ai_helper_menu`,
`2026_12_06_000001_create_adviser_ai_tables` (if they were run already, "Nothing to migrate").

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && { [ -f suglow-PRODUCT-VARIANTS-2026-12-11.zip ] || mv ~/suglow-PRODUCT-VARIANTS-2026-12-11.zip . ; } && php artisan down --retry=60 && unzip -o suglow-PRODUCT-VARIANTS-2026-12-11.zip && rm suglow-PRODUCT-VARIANTS-2026-12-11.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-CwIK9QLb.js` (it was `app-DBgiWhez.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/adviser/ai

`401` = the routes are re-cached (before: `404`).

    curl -s https://suglow.com/api/frontend/adviser/faq

`{"data":[]}` = the migrations ran.

Then in the admin: **reload the page (F5) on every computer that has the admin or a till open.** Open
Products -> Add Product: under the two price boxes there is "Variants" with "No variants" and "Has
variants (size, colour ...)". Choose "Has variants": the Size line ends with 50 ml, 100 ml, 200 ml.
Add one test product with two sizes at two prices, open it, Variations tab: both are there with their
prices and a barcode each. Delete the test product afterwards.

## Known limits

- Variants are made on Add Product only. A product that already exists gets them one at a time on its
  Variations tab, as before (a "make all combinations" button there is not built).
- No photo, buying price or stock per variant on this form: the photo is the product's, the buying price
  is the product's, stock comes in through Purchase / Stock.
- The recommended list (50 ml, 100 ml, 200 ml) is fixed in the code (`SUGGESTED_TYPES` in
  `resources/js/services/productVariants.js`); changing it needs a new build.
- A value ticked from the recommended list is saved into Settings at that moment, also if the product is
  then not saved. It simply stays as a Size value.
- "Same price for all" fills the rows that exist at that moment; a size ticked afterwards starts at the
  Selling price again.
- Type and value names (Size, Red, 50 ml) show as they are saved, also in the Bangla screen.
- Not clicked through on the live shop. Checked in a browser with the real form, store and labels
  against a stand-in for the API: ticking, rows, own prices, same price, take out / put back, "+ New",
  "+ New variant type", the recommended chips (three quick taps; a shop with no Size type), what is sent
  on Save, a refused SKU landing on the right row, Bangla, phone width, the edit form. The server side
  (what is written for those requests) is covered by the PHPUnit tests below.

## To undo

Deploy `suglow-ADD-ORDER-OFFERS-2026-12-11.zip` again (old-releases folder) with the commands of its
note: Add Product is as before. No data to undo: products saved with variants keep them (they are
ordinary variations), and sizes added to Settings stay.

## Tests

- `tests/Feature/ProductVariantsOnCreateTest.php` 27/27: no variants; sizes only; size + colour (tree
  roots and leaves); typed and automatic SKUs; a barcode picture for every variant on EAN-13 and UPC-A;
  the Variations tab reads them; 14 kinds of refused lists, each naming its variant and saving nothing;
  more than 100 refused; edit ignores a variant list; the pop-up with a 20-digit SKU; who may quick-add.
  Written first: 25 of the 27 did not pass before the code existed.
- Full PHPUnit 2026-12-11: 2540 tests, 22170 assertions, all passed, 2 skipped (as before).
  The run rewrote `public/llms.txt` again; it was restored from the ADD-ORDER-OFFERS zip before packing.
- `npm test` 1016/1016, 21 of them the variant rules (`tests/js/productVariants.test.js`): rows,
  prices that follow the selling price, a taken-out row, the list sent, which row a server error
  belongs to, the recommended 50 / 100 / 200 ml.
- `scripts/test-release.ps1` and the zip comparison against ADD-ORDER-OFFERS: only this release's
  files, the retired ADD-ORDER-OFFERS note and `public/build` differ.
