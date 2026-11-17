> **DO NOT DEPLOY THIS ZIP (retired 2026-11-14).** It was replaced by PRODUCT-CONTENT (built on it), and every later zip contains it. The zip itself is in `old-releases-do-not-deploy`. Deploying it would roll the site back. Deploy only the newest zip in the project folder (on 14 Nov: `suglow-PRODUCT-CONTENT-2026-11-14.zip`). The description below is kept as history.

# Deploy: real photos for 760 products that showed the grey placeholder (2026-11-14)

Two zips:

- `suglow-PRODUCT-PHOTOS-2026-11-14.zip` is the website code. It is built on
  `suglow-POS-RECEIPT-LINK-V2-2026-11-14.zip`, which was **not deployed yet**
  and is now inside this zip. So deploying this one zip also deploys the receipt
  link: read "The receipt link comes with it" below. POS-RECEIPT-LINK-V2 is
  built (through the first POS-RECEIPT-LINK zip, never deployed) on `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`, which the site was
  serving when this was written (bundle `app-lLRWC5Nl.js`). Deploy only this
  zip, and never an older zip after it.
- `product-photos-2026-11-14.zip` holds 760 product photos, one per product
  (`product-photos/<product id>.jpg`, 53 MB). It is not website code: it is
  unzipped into `storage/app`.

**Before you deploy: export the database in phpMyAdmin.** The receipt link adds
one table and rewrites the wording of one message.

## What it adds

On 2026-11-13, 1,061 of the 1,562 products in the shop showed the grey "no
image" placeholder. A real photo of each exact product was looked up on the
web: the brand's own site first, then big retailers' plain pack shots
(Watsons, iHerb, Walmart, Amazon, Olive Young, Nykaa and similar). Never
another Bangladeshi shop's photo (any shop pricing in taka was refused), and
never an AI-made picture. Each photo was checked against the product name
(brand, line, shade, size), squared up on white, and marked with the Suglow
logo in the bottom-right corner. Banners, prices, "SAVE" stickers and shop
logos were cut off.

- **760 products get a photo.** 58 of them rest on a seller's listing rather
  than on what the pack prints (for example a shade number that is not printed
  on the bottle).
- **301 were skipped** because no photo could be trusted to be that exact
  product: unbranded items (bangles, combs, brushes), a shade or size that
  could not be confirmed (a foundation or lipstick with no shade in its name),
  lines sold only in Bangladesh, or only blurry photos. They keep the
  placeholder; add their photos by hand in Admin -> Products.
- **`php artisan products:attach-photos`** attaches each photo exactly as an
  admin upload would, so staff can replace any of them in Admin -> Products.
  It **never touches a product that already has a photo**: if staff added one
  since 2026-11-13, theirs stays. Running it again attaches nothing new.
- It prints one line per photo as it goes (`[12/760] 3663  Dove Go Fresh ...
  attached`). Each photo makes five resized copies, so the whole run takes
  about **30-40 minutes**. The shop stays open meanwhile: products get their
  photo one by one.
- If one photo fails, the rest still go in: that line says "failed" and why,
  and the run ends with "N failed". Running it again retries those.

No new package, no `.env` change.

## The receipt link comes with it

This zip contains POS-RECEIPT-LINK-V2 (`DEPLOY-POS-RECEIPT-LINK-V2-2026-11-14.md`
describes it in full): after a sale at the till, the customer's SMS ends in a
private link to their receipt that closes after 3 days, and an SMS the SMS
company refused is flagged in that sale's history.

- `php artisan migrate --force` (in the lines below) runs its three migrations:
  `2026_11_14_000001_create_pos_receipt_links_table`,
  `2026_11_14_000002_use_receipt_link_in_pos_order_message` and
  `2026_11_14_000003_add_failure_to_pos_receipt_links`.
- **After the deploy:** open Settings -> Notification Alert -> SMS ->
  "POS Order Message", make sure its switch is **On** and press **Save**.
  Then ring up one small test sale to a customer saved with **your own** number.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.
The photos were attached on the live site on 2026-11-14. `php artisan
products:attach-photos` is still in the code; run again, it attaches nothing new.

## Checks after the deploy

1. The site serves this release's script. It should print
   `build/assets/app-B1EMzRB6.js`, the same as POS-RECEIPT-LINK-V2, because
   the photos change no page script:

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. Open a product that had the grey placeholder (for example a Dove body wash,
   a Medicube or a CeraVe product): the photo shows, with the Suglow logo in
   the corner, on the product page, in the shop grid and in search.
3. Receipt link (from its own note). This made-up link must answer `404` and
   `1`:

       curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/r/BCDFGHJKMNPQRSTV
       curl -s https://suglow.com/r/BCDFGHJKMNPQRSTV | grep -c "This receipt link is closed"

4. This must print `no-store`, `no-referrer` and `noindex` lines and **no**
   `set-cookie` line:

       curl -s -I https://suglow.com/r/BCDFGHJKMNPQRSTV | grep -i -E "cache-control|referrer-policy|x-robots-tag|set-cookie"

5. On the server: `php artisan receipts:destroy-expired` prints
   `Destroyed 0 expired receipt link(s).`
6. After your test sale: the SMS arrives and its link opens your receipt.
7. When everything is fine, the photo folder can go:
   `rm -rf storage/app/product-photos`

## What was tested

- Server tests (PHPUnit, in the clean copy this zip was made from): 1792 tests, 13,609 assertions, all passed (11 of them new).
  `tests/Feature/AttachProductPhotosTest.php` has 11 tests:
  - a photo is attached under the product's name (image search reads file
    names);
  - a product with a staff photo is left alone;
  - files for deleted products, and files that are not JPEGs, are skipped;
  - a second run adds nothing, and `--dry-run` changes nothing;
  - hidden and POS-only products get their photo too;
  - one failing photo does not stop the rest, and a half-made one is removed
    so the next run retries it;
  - progress prints per photo.
- Script tests: 576 of 576 passed.
- Timed here: 5 real photos attached in 13 s, with all five resized copies
  made (about 2.6 s a photo).
- The photos zip was opened with three different unzip programs: 760 entries,
  every one identical to the checked photo.
- Every finished photo was looked at on contact sheets, batch by batch. Photos
  with a price, a "SAVE" sticker, a shop banner, a model, a different shade or
  size, or the product too small in the frame were re-cropped or dropped.
  Every source page outside the big known shops was fetched and checked for
  taka prices or a Dhaka address; the ten that came from Bangladeshi shops
  were found again elsewhere (six) or dropped (four).
- Not run against the live database: the attach runs on the server only.

## Catalogue errors found on the way (not changed by this release)

- Insight Skin Tint, products 3306-3311, are all named "... Hazelnut Shot".
  The real shades are 1 Whipped Cream, 2 Vanilla Frappe, 3 Latte Please,
  4 Cappuccino, 5 Chai Chill, 6 Hazelnut Shot. Their photos follow the shade
  number, so please fix the names in Admin -> Products.
- Vaseline Deep Restore lotion, product 3440, is named "400ml", but its barcode
  (8851932281294) is the 320 ml bottle, and the photo shows 320 ml. Please
  check the bottle on the shelf and fix the name.
- Kodomo 2739 "Smooth Control": the pack reads "Smooth Comfort". It was
  skipped.
