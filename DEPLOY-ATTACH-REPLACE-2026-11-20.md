# DO NOT DEPLOY THIS ZIP AGAIN: it is live (2026-11-20) and suglow-CAPI-QUALITY-2026-11-21.zip is built on it and contains it. Deploy that one instead. The record below is kept for reference.

# Deploy: ২৪টি নতুন প্রোডাক্ট ছবি + ভাঙা ছবি বদলানোর অপশন (2026-11-20)

> **LIVE since 2026-11-20. Both zips are deployed and checked, so there is nothing to run again.**
> - `--replace-missing` is present.
> - Placeholders went from 329 to 307.
> - The feed has 1,272 items.
> - llms.txt has 375 lines.
> - Admin answers 401.
> - All 24 new covers answer 200, including 2626 and 2628.
>
> The commands below are kept for reference.

Two zips, deployed in this order:

1. `suglow-ATTACH-REPLACE-2026-11-20.zip`: the whole website code.
2. `product-photos-2026-11-20.zip`: 24 product photos (1.6 MB), data only.

The code zip is built on `suglow-BLOG-SET-2-2026-11-19.zip`, which is live
(70 blog posts, `/blog/melasma-treatment` answers 200, the sitemap is an
index). Apart from the two files below, everything is byte-identical to it.
Deploy only this zip, and never an older zip after it.

PHP only: the bundle stays `app-MS604Ze_.js`. **No migration, no new package.**

## What changes

- `php artisan products:attach-photos` gets a new option, `--replace-missing`.
  - It is for products whose photo files are gone from the server: the media row is still there but every size answers 404. On the site that shows as a broken image, and the Meta catalog feed leaves the product out.
  - Without the option, the command calls such a product "has a photo" and leaves it alone. 2622-2634 looked like this on 20 Nov.
  - With it, a product whose every photo has lost its original and all its resized copies gets those dead rows removed, then the new photo attached.
  - One file that still exists anywhere in the gallery means the product is left alone. A staff photo that still works is never touched.
- Files:
  - `app/Console/Commands/AttachProductPhotos.php`
  - `tests/Feature/AttachProductPhotosTest.php` (5 new tests, 16 in total)
- **The photos zip:**
  - 24 real pack shots, each from the brand's own site or a big retailer, squared and marked with the Suglow logo.
  - 22 of them go to products that show the grey placeholder today: 3764-3767, 3769, 3771, 3774-3777, 3779-3790.
  - 2 go to products with broken images: 2626 SHEGLAM Good Grip primer (2 dead images) and 2628 Emami 7 Oils (3 dead).
  - 13 products were skipped because no trustworthy photo was found. The list is at the end.
  - The zip unpacks into its own folder, `storage/app/product-photos-2026-11-20/`. That way the command never goes over the 14 Nov folder again, which could put an old photo back on a product staff had cleared.

## Commands

Upload both zips to `public_html` (File Manager upload is fine), then over SSH:

    cd ~/domains/suglow.com/public_html
    php artisan down
    unzip -o suglow-ATTACH-REPLACE-2026-11-20.zip
    rm suglow-ATTACH-REPLACE-2026-11-20.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms
    unzip -o product-photos-2026-11-20.zip -d storage/app
    rm product-photos-2026-11-20.zip
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-11-20 --replace-missing --dry-run
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-11-20 --replace-missing
    php artisan feeds:products

`seo:llms` is needed because every code zip carries a stale static `public/llms.txt` (the AI-crawler summary), and the unzip puts it over the live one. The command rebuilds it from the live catalogue.

**What the dry run should print:** 24 lines.
- 22 of them: `would attach`.
- 2626: `would replace 2 photo(s) whose files are missing and attach`.
- 2628: `would replace 3 photo(s) whose files are missing and attach`.

If 2626 or 2628 says plain `has a photo - left alone` instead, its files are on the disk but cannot be served. Delete that product's images in Admin → Products → Images, then run the real command again.

**What the real run should print:** `24 product(s) given a photo.` It takes about 3 seconds per photo, so about a minute in all. It runs after `php artisan up`, so the site is back first.

One line for the code (the site comes back even if a middle step fails):

    cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-ATTACH-REPLACE-2026-11-20.zip && rm suglow-ATTACH-REPLACE-2026-11-20.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

Then the photos, once the dry run above looks right:

    cd ~/domains/suglow.com/public_html && unzip -o product-photos-2026-11-20.zip -d storage/app && rm product-photos-2026-11-20.zip && php artisan products:attach-photos --dir=storage/app/product-photos-2026-11-20 --replace-missing && php artisan feeds:products

## Checks after deploy

    grep -o '"release": *"[^"]*"' RELEASE-MANIFEST.json

**Expected:** `"release": "ATTACH-REPLACE-2026-11-20"`.

    php artisan products:attach-photos --help | grep -c replace-missing

**Expected:** `1`. A `0` means the code zip is not in place.

    curl -s https://suglow.com/api/frontend/product | grep -o 'default.\{1,2\}product.\{1,2\}cover.png' | wc -l

(The API writes slashes as `\/`, so a plain `images/default/product/cover.png` grep always prints 0.)

**Expected:** 307. It was 329 on 20 Nov; more if products were added since.

    curl -s https://suglow.com/feeds/products.xml | grep -c '<item>'

**Expected:** about 1,272. It was 1,248. `feeds:products` prints anything it leaves out, and why.

    curl -s https://suglow.com/api/frontend/product/show/sheglam-good-grip-hydrating-primer-45ml | grep -o 'https://suglow.com/storage/[^"]*' | head -1

**Expected:** a new URL with `sheglam-good-grip-hydrating-primer-45ml` in it, instead of the old `SHEGLAM-good-grip-...jpeg` from media 1694. Opening it should answer 200.

    curl -s https://suglow.com/llms.txt | wc -l

**Expected:** well above 154. About 154 means `seo:llms` did not run after the unzip.

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/setting/outlet

**Expected:** `401`. `404` means run `php artisan route:cache` again.

## Skipped products (no photo in the zip)

- **2622** Lip Glow Oil: no brand in the name.
- **2624** Kiss Beauty primer, **2625** BOB primer, **2634** Karite Cat spray: no official or big-retailer photo.
- **2630** SHEGLAM Complexion Pro foundation, **2633** Beauty Glazed lip liner: no shade in the name.
- **2631** "SHEGLAM Skinfinite Fixer" spray: SHEGLAM sells no such spray.
- **2632** "Fit Me! Make Up Fix 24H Control": matches a Chinese FIT ME brand spray, not Maybelline.
- 2631 and 2632 may be lookalike products. Check the item on the shelf.
- **3768** Pastel HD True 05: the brand's image shows the wrong (pale) bottle.
- **3770** Laikou Sakura 3 g sachet: the official site has only the 80 g jar.
- **3778** Dot & Key retinol 15 ml: only the old "Night Reset" pack exists officially.
- **3772 / 3773** The Face Shop Rice Water 300 ml / 100 ml: worth another try. The shops that have them refused requests from the office PC on 20 Nov.

These still show a placeholder or a broken image. A photo uploaded in Admin → Products fixes any of them.

## Tests

- PHPUnit 2100 OK (18,346 assertions) in a clean copy of this zip.
- npm test 694 OK.
- `tests/Feature/AttachProductPhotosTest.php` 16 OK, 5 of them new:
  - a dead photo is left alone without the option
  - the swap with the option
  - a gallery with one real file is never touched
  - a surviving resized copy counts as alive
  - the dry run changes nothing
