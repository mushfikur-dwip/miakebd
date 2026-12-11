# DO NOT DEPLOY: already live (checked 2026-11-23: /product-category/jewellery sells 40 items). Later zips (CHECKOUT-PIXEL, INCOMPLETE-ORDERS) contain it; deploying this one again would revert them.

# Deploy: new Jewellery category under Fashion + 40 products moved into it (2026-11-23)

Zip: `suglow-JEWELLERY-2026-11-23.zip`, built on `suglow-CAPI-QUALITY-2026-11-21.zip`
(live, bundle `app-BPYyILfK.js`). Apart from the files listed below, every
file is byte-identical to it. Deploy only this zip, and never an older zip
after it.

PHP only: the bundle stays `app-BPYyILfK.js`. **No migration, no new package.**

## What changes

1. **A Jewellery department in Fashion** (owner, 2026-11-23: "make new category" → Jewellery, in Fashion).
   - `php artisan fashion:setup` now also creates **Fashion > Jewellery** (`/product-category/jewellery`). It only creates what is missing, so on the live shop it adds this one category and leaves Women's Fashion, Men's Fashion and Bags as they are.
   - /fashion shows four picture buttons: Women, Men, Bags, Jewellery (2 × 2 on phones, 4 across on a computer). The page already handled four.
   - Its page speaks as fashion, not cosmetics: title "Jewellery Price in Bangladesh", "Also searched as jewelry, ornaments, gohona and গহনা", the 7-day return question, no "100% authentic / imported from Korea" lines.
   - Its picture: `public/images/art/categories/jewellery.jpg` (model photo like the other tiles: jhumka, glass churi, ring, nose pin, pearl claw clip). `php artisan categories:attach-art` attaches it; it only fills categories without a picture, so the other 17 are untouched. The four fashion pictures (already attached on the live shop) now travel in the code zip too.
2. **40 products move into Jewellery** (owner saw the list and said "Yes, move all 22" and, for the hair clips, "Move them into Jewellery too"):
   - 22 jewellery items: churi/bangles (2550, 2556, 2557, 2558, 2563, 2564, 2565, 2682), jhumka/earrings (2267, 2268, 2269, 2561, 2562, 2644, 2645, 2646, 2647, 2648), rings (2522, 2523), Nose Pin (2661), Payel (2677).
   - 18 hair clips and bands: 2517, 2534, 2535, 2536, 2537, 2541, 2542, 2543, 2544, 2545, 2546, 2548, 2549, 2551, 2559, 2676 (Personal Care) and 2680, 2681 (Hair Care).
   - `php artisan products:jewellery` does it. A product moves only if its name still holds the word it was checked by; anything already in Jewellery is left alone; safe to run twice. Other jewellery-looking names (hidden or POS-only products the public scan could not see) are **printed, never moved** - look at them in the admin.
   - Left where they are on purpose: nail clippers, key rings, ID card holders, combs, bags, a lip liner named "Bobby Brown".
   - Stock, prices, POS and orders are not touched: only the category changes.
3. **Three product texts rewritten** (Premium Ring 2523, Baby Butterfly Hair Clips Set 2537, Mini Hair Claw Clips Jar 2559). Their own description and Google text still said "100% authentic personal care / hair care", "authentic imported stock", "Solves: sensitive skin". New text describes what the photo shows. `products:apply-content` replaces each one only while the description is still the one that was read; it writes a backup first (`--revert` undoes it).
   - The other 37 need no hand work: their cosmetics lines come from generated text, and `php artisan seo:generate` rewrites that as fashion text once they are in Fashion.
4. **Please check one photo:** "Mini Hair Claw Clips Jar" (2559) shows an advert headed **"Cute Dino Toothpick Holder"**. Its new text describes the clips from the name only. Replace the photo in the admin if the jar sold is not that one.

Files:
- `app/Console/Commands/SetupFashion.php`, `app/Console/Commands/MoveJewelleryProducts.php` (new)
- `database/data/products/jewellery-texts-2026-11-23.json` (new)
- `public/images/art/categories/jewellery.jpg` (new) + `fashion.jpg`, `womens-fashion.jpg`, `mens-fashion.jpg`, `bags.jpg` (already live, first time in a code zip)
- Tests: `tests/Feature/JewelleryMoveTest.php` (new), `tests/fixtures/premium-ring-description-2026-11-23.html` (new), `tests/Feature/FashionPageTest.php`, `tests/Feature/AttachCategoryArtTest.php`

## Commands

Upload the zip to `public_html`, then over SSH:

    cd ~/domains/suglow.com/public_html
    php artisan down
    unzip -o suglow-JEWELLERY-2026-11-23.zip
    rm suglow-JEWELLERY-2026-11-23.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan fashion:setup
    php artisan categories:attach-art
    php artisan products:jewellery --dry-run
    php artisan products:jewellery
    php artisan products:apply-content --file=database/data/products/jewellery-texts-2026-11-23.json
    php artisan seo:generate
    php artisan seo:llms
    php artisan sitemap:generate
    php artisan feeds:products
    php artisan storefront:warm
    php artisan indexnow:submit --all

- `products:jewellery --dry-run` prints the 40 rows and "40 product(s) would move to Jewellery." and writes nothing. If a row says "skipped", that product was renamed since the check and stays where it is.
- `seo:llms` also rebuilds `public/llms.txt`, because every code zip carries a stale static copy.

One line (the site comes back even if a middle step fails):

    cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-JEWELLERY-2026-11-23.zip && rm suglow-JEWELLERY-2026-11-23.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan fashion:setup && php artisan categories:attach-art && php artisan products:jewellery && php artisan products:apply-content --file=database/data/products/jewellery-texts-2026-11-23.json && php artisan seo:generate && php artisan seo:llms && php artisan sitemap:generate && php artisan feeds:products && php artisan storefront:warm && php artisan indexnow:submit --all

## After the deploy

1. The category exists. `200` = done. `404` = `php artisan fashion:setup` has not run:

       curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/product-category/jewellery

2. The 40 products are in it. It should print `Suglow Fashion sells 40 Jewellery items` (fewer if a row was skipped):

       curl -s https://suglow.com/product-category/jewellery | grep -o 'Suglow Fashion sells [0-9]* Jewellery items' | head -1

3. /fashion links the new department. It should print `1` or more:

       curl -s https://suglow.com/fashion | grep -c 'product-category/jewellery'

4. A rewritten text is live. It should print `1` or more (before: `0`):

       curl -s https://suglow.com/product/premium-ring | grep -c 'Premium Ring is a fashion ring'

5. A moved product no longer calls itself a personal care product. It should print `0`:

       curl -s https://suglow.com/product/nose-pin | grep -c 'authentic personal care'

6. The bundle did not change. It should print `build/assets/app-BPYyILfK.js`:

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

7. In the browser: open suglow.com/fashion - four picture buttons, the fourth "Jewellery" with its photo; open it - churi, jhumka, rings, clips, bands.

## Undo

- Text rewrite: `php artisan products:apply-content --revert=database/data/products/backup-jewellery-texts-2026-11-23-<date-time>.json` (the file name is printed by the run).
- Category move: move products back in Admin > Products, or ask for a reverse command; the "Was in" column of the run lists each product's old category.
