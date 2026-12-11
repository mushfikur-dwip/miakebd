# Deploy: the site against Google's 2026 updates, blog spelling, product names (2026-12-03)

Code zip: `suglow-GOOGLE-UPDATE-2026-12-03.zip`, built on the live `suglow-STORES-MAP-2026-11-23.zip`
(bundle `app-xorGX7r7.js`, unchanged: this release is PHP and data only, no migration, no new package).

Data zip: `product-fixes-2026-12-03.zip` (one file, `product-content/product-fixes-2026-12-03.json`,
unzips into `storage/app`). Works with the code that is live today; apply it after the code zip anyway.

**Deploy THIS code zip only.** Never deploy STORES-MAP or an older zip after it: that would undo it.
The attendance late-fine work another session has in progress is NOT in this zip.

## What Google changed (checked 2026-12-03 on Google's own pages)

| When | What | What it means here |
|---|---|---|
| 10-24 Nov 2026 | November 2026 core update | Sites lost ground for pages made by the dozen with little on them, filler written to hold search phrases, and generated question blocks |
| 24 Nov 2026 | December 2026 core update announced, not started | "Long, complex questions" and personalised results. Nothing done now can change its outcome: core updates judge months of history |
| Mar, Jun, Aug, Sep 2026 | Four spam updates | Scaled content abuse (many low-value pages), keyword stuffing |
| 7 May / 15 Jun 2026 | FAQ rich results removed | The question blocks no longer earn anything in Google's results. The markup is harmless and stays (other engines read it) |
| 15 May 2026 | Guide: optimising for AI features | Same rules as normal search. No special "AI SEO" markup needed |
| 15 Jun 2026 | llms.txt | Google ignores it. Harmless; stays for the other AI engines |
| 1 Oct 2026 | Generated-content guidance | Every generated title, description and answer must be checked against the facts |

## What this release changes

1. **Keyword list in a product's Google description.** A product SEO row whose blank lines were lost on
   import was published whole: 3,379 characters on `/product/lotus-herbals-oil-control-facewash-100g`, with
   about sixty search phrases. 30 products have such a row. Now only the describing sentences are
   published (meta description, social preview, Product markup, About text), at most 200 characters.
2. **"Best X for Y" pages: 94 down to about 45.** A page now needs 6 products from 3 brands and a
   combination people really search for. Gone: "Best Eyeshadow for Sensitive & Soothing", "Best Shampoo
   for Acne", "Best Makeup Remover for Dandruff", the "best concealer" page that listed 7 shades of one
   concealer. Their addresses answer 301 to the type's page (or the concern's), so no visitor meets a dead end.
3. **The delivery charge is stated as the checkout charges it.** Every product page, the delivery, legal,
   support and about pages, /stores and /fashion said "৳130 anywhere in Bangladesh, including Dhaka and
   Rangpur". The checkout has charged ৳50 / ৳70 / ৳95 / ৳130 by area since 15 Nov. The text now reads the
   same delivery areas the checkout does.
4. **"Is it original?"** no longer says "imported directly from South Korea, Japan, Malaysia, Thailand and
   Indonesia" on products from other countries (Lotus Herbals, Rajkonna, Skin'O, Nivea from Spain ...).
5. **The filler question is gone** ("What size is X 100g?" - "X 100g comes as 100g.").
6. **Blog:** Bangla articles are served as Bangla (`lang="bn"`, they said `en`); the author "Suglow Beauty
   Team" is declared an organisation with the About page, not a person.
7. **Blog spelling:** all 70 articles were proofread. Corrections in 32 of them (107 words): one spelling per
   ingredient across the blog (ট্রেটিনোইন, হায়ালুরনিক, পারক্সাইড, গ্লুটাথায়োন, হিউমেক্ট্যান্ট, পেট্রোলাটাম, কোক্রেন) and two
   broken sentences. `blog:publish-set` corrects the words inside the published articles (staff edits stay).
8. **Product names (data zip):** 56 names corrected - capitals, punctuation, typos ("MOSTUIRISER", "EYALASS",
   "Power Duo", "Toffe"), two foreign-language titles put into English, brand spelling (SHEGLAM, CeraVe,
   SKIN1004, MARS, Dot & Key). Old addresses answer 301. Ten descriptions lose the old template's
   search-phrase sentences ("Whether you found us by searching ...", "lowest price in Bangladesh").

## Steps

Before: phpMyAdmin -> Export (the blog and product steps change text in the database).
Upload BOTH zips to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-GOOGLE-UPDATE-2026-12-03.zip product-fixes-2026-12-03.zip
    php artisan down
    unzip -o suglow-GOOGLE-UPDATE-2026-12-03.zip
    rm suglow-GOOGLE-UPDATE-2026-12-03.zip
    unzip -o product-fixes-2026-12-03.zip -d storage/app
    rm product-fixes-2026-12-03.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:trust-pages
    php artisan blog:publish-set --dry-run
    php artisan blog:publish-set
    php artisan products:apply-content --file=storage/app/product-content/product-fixes-2026-12-03.json --dry-run
    php artisan products:apply-content --file=storage/app/product-content/product-fixes-2026-12-03.json
    php artisan seo:generate
    php artisan feeds:products
    php artisan sitemap:generate
    php artisan seo:llms
    php artisan indexnow:submit --all

One line (stops before maintenance mode if a zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-GOOGLE-UPDATE-2026-12-03.zip ] && [ -f product-fixes-2026-12-03.zip ] && php artisan down --retry=60 && unzip -o suglow-GOOGLE-UPDATE-2026-12-03.zip && rm suglow-GOOGLE-UPDATE-2026-12-03.zip && unzip -o product-fixes-2026-12-03.zip -d storage/app && rm product-fixes-2026-12-03.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:trust-pages && php artisan blog:publish-set && php artisan products:apply-content --file=storage/app/product-content/product-fixes-2026-12-03.json && php artisan seo:generate && php artisan feeds:products && php artisan sitemap:generate && php artisan seo:llms && php artisan indexnow:submit --all

What the commands should print:

- `seo:trust-pages`: "delivery charge corrected on /page/..." for the pages that still said ৳130 nationwide.
- `blog:publish-set`: "32 article(s) with spelling corrected" (fewer if staff already fixed some) and a
  backup file. A second run says 0.
- `products:apply-content`: 56 renamed, 10 "description rewritten". A row that says "left alone" means the
  name or text was changed by staff since 3 Dec: nothing to do.

## Checks after the deploy

    curl -s https://suglow.com/product/lotus-herbals-oil-control-facewash-100g | grep -o '<meta name="description" content="[^"]*"' | wc -c

Under 250 (it was 3,379).

    curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" https://suglow.com/best/eyeshadow-for-soothing

`301 https://suglow.com/product-type/eyeshadow`.

    curl -s https://suglow.com/page/delivery-charges-and-time | grep -c "Rangpur Sadar"

1 or more (after `seo:trust-pages`).

    curl -s https://suglow.com/blog/exfoliation-guide | grep -o '<html dir="ltr" lang="[a-z]*"'

`lang="bn"`.

    curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/product/6d-fit-magic-eyalass

301 (after `products:apply-content`).

## To undo

- Code: deploy `suglow-STORES-MAP-2026-11-23.zip` again (old-releases folder).
- Blog words: `php artisan blog:publish-set --revert=storage/app/blog-corrections/backup-<date>.json`
- Product names/descriptions: `php artisan products:apply-content --revert=storage/app/product-content/backup-product-fixes-2026-12-03-<date>.json`

## Left for the owner

- **The same product entered twice** (the corrected name already belongs to another product, so these were
  left): 2973 / 3213 Medicube Kojic Acid Turmeric Brightening Gel Mask; 3715 / 3267 Beauty of Joseon Dynasty
  Cream; 3793 / 3850 Medicube PDRN Pink Collagen Capsule Cream 55g (৳2,550 and ৳2,440); 2472 / 2603 Lameila
  Anti-Aging Cream; 2821 / 2893 Dr. Althea 345 Relief Cream 15ml; 2845 / 2850 Beauty of Joseon Relief Sun;
  2936 / 3754 Swiss Beauty Liquid Concealer 11; 2318 / 2166 Dove Ultra Care Straight & Silky 330ml;
  2349 / 2583 Mistine Acne Clear Foam 85g. Delete one of each pair, or tell us how they differ.
- **Names not certain enough to change:** 2775 "Wetn Little Monster", 3004 "Shiney Shout", 3097 "MARS FACE
  POWDER MARS mistique BB", 3345 "226 Expresso", 3768 "HD True Retouch-Free Foundation" (no brand), 3799,
  3821, 3822, 3824 (no brand), 3833 "DOVE S-CON CERAMIDE INTENSE REP", 3841 (no brand), 3861 / 3862
  (Herbal Essences).
- **Google Search Console** is not connected to this workspace, so the effect of the November update on
  Suglow's own clicks could not be measured. Compare 1-7 Dec with 3-9 Nov in Search Console -> Performance.
- **No release can promise a ranking.** What still decides Suglow's place is outside the website: Google
  reviews on both Rangpur listings, the Business Profile category, and other sites mentioning the shop.
