> **DO NOT DEPLOY THIS ZIP: it is inside suglow-BLOG-SET-2-2026-11-19.zip (built on it 2026-11-19). Deploy that one; the checks below still apply after it.**

# Deploy: a better sitemap - split by section, accurate dates, updated every 15 minutes (2026-11-19)

One zip: `suglow-SITEMAP-2026-11-19.zip`, the whole website code.

It is built on `suglow-AD-EVENTS-ALERT-2026-11-19.zip` and contains it, so
deploying this zip also ships the ad-events alert (its own checks are at the
end of this note). The site served BABY-CARE-2026-11-19 when this was built.
Deploy only this zip (if AD-EVENTS-ALERT is live already, this simply goes on
top of it), and never an older zip after it.
PHP only: the bundle stays `app-MS604Ze_.js`. **No migration, no new package.**

## What was wrong

Owner, 19 Nov: "generate site map more better way".

What the live https://suglow.com/sitemap.xml held that day: 1,878 addresses
in one 663 KB file (1,566 products, 117 brands, 12 categories, 128 product-type,
concern, "best for" and origin pages, 41 blog addresses, 14 shop pages). A
check of 513 of them (every one that is not a product, plus 200 random
products) found every address answering 200, indexable, with its canonical
equal to the listed address. So nothing listed was broken. What was wrong:

1. **Wrong dates on 129 brand and category pages.** The sitemap gave each
   one the date its brand/category ROW was last edited (2026-08-01 for
   several), while the page itself says it changed when its newest product
   did. Google was told those pages had not changed in months, so it had no
   reason to come back for new products and prices on them.
2. **Once a day.** The sitemap was rebuilt at 02:00 only, so a product or
   blog post added at 09:00 waited about 17 hours.
3. **One file for everything.** Search Console could only say "N of 1,878
   indexed", never whether it is the products, the brand/category pages or
   the blog that Google leaves out.
4. **Blog rules.** A post an admin marked "noindex" would still be listed,
   and so would a blog category with no published post in it. Blog cover
   photos were not listed for Google Images.
5. Two tests wrote the real `public/sitemap.xml` (why it showed as changed in
   git after every test run).

## What changes

- `https://suglow.com/sitemap.xml` (the address in Search Console and
  robots.txt, unchanged) is now a **sitemap index** listing four files:
  `sitemap-pages.xml` (home, shop hubs, policy pages), `sitemap-products.xml`
  (every product with its photos), `sitemap-collections.xml` (categories,
  brands, product-type, concern, "best for", Korean/Japanese pages) and
  `sitemap-blog.xml` (blog home, topics, concerns, posts with cover photos).
  Each entry in the index carries the date of the newest page in its file.
  A file past 45,000 addresses continues in `-2`, `-3` (Google's limit is
  50,000). Files no longer needed are deleted; nothing else in `public/` is
  touched.
- **Brand and category dates** = the newest product on that page
  (subcategories included), the same date the page states itself.
- **Every 15 minutes** the cron asks a few COUNT/MAX questions (products,
  photos, categories, brands, pages, blog posts, topics, concerns). Only if
  an answer moved is the sitemap rebuilt. Nothing is added to admin saves.
  The first check of each day rebuilds anyway (offers ending, posts
  scheduled for later), and a full rebuild runs at 02:40, after the nightly
  `seo:generate` (02:20) that can publish new product-type pages. If the
  cron ever stops, page views run the same 15-minute check (ScheduleFallback).
- A run that finds another one writing leaves it alone (no mixed files).
- Blog: "noindex" posts and empty blog categories are left out; post covers
  are listed as images.

Not changed on purpose: no hreflang in the sitemap (every page has one URL
and states its own `en`/`x-default`; repeating that adds nothing), and the
"men skin care" product section (/product-section/men-skin-care) stays out:
it repeats the Men care category with no text of its own.

## Deploy

Over SSH, one command per line:

    cd ~/domains/suglow.com/public_html
    php artisan down
    unzip -o suglow-SITEMAP-2026-11-19.zip
    rm suglow-SITEMAP-2026-11-19.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan sitemap:generate
    php artisan schedule:list | grep sitemap

One-click (the same, pasted once):

    cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SITEMAP-2026-11-19.zip && rm suglow-SITEMAP-2026-11-19.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan sitemap:generate ; php artisan schedule:list | grep sitemap

`php artisan sitemap:generate` should end with a line like
`Generated 1878 URLs in 4 file(s), indexed at .../public/sitemap.xml`.
`schedule:list` should show two lines: `*/15 * * * *  php artisan sitemap:generate --if-changed`
and `40 2 * * *  php artisan sitemap:generate`.

## Checks after deploy

    grep -o '"release": *"[^"]*"' RELEASE-MANIFEST.json

`"release":  "SITEMAP-2026-11-19"` = this zip is live.

    curl -s https://suglow.com/sitemap.xml

Starts with `<sitemapindex` and lists `https://suglow.com/sitemap-pages.xml`,
`-products.xml`, `-collections.xml`, `-blog.xml`. `<urlset` instead = the
command above has not run yet.

    curl -s https://suglow.com/sitemap-products.xml | grep -c "<url>"

About `1566` = every product is in. (The number moves with the catalogue.)

    curl -s https://suglow.com/sitemap-collections.xml | grep -c "<lastmod>2026-08"

`0` or close to it = brand and category pages carry their products' dates now
(the old file had several brand pages dated 2026-08-01).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/setting/outlet

`401` = admin routes are cached correctly. `404` = run `php artisan route:cache` again.

Search Console: nothing to resubmit. Within a few days Sitemaps shows
`sitemap.xml` as a sitemap index with the four files under it, each with its
own "discovered pages" count; the Pages report can then be filtered per file.

The ad-events alert inside this zip (DEPLOY-AD-EVENTS-ALERT-2026-11-19.md):

    grep -c "REFUSED_ACCESS" app/Services/MetaConversionsService.php

A number above 0 = the new Meta sender is in place.

    php artisan meta:send-events ; php artisan tiktok:send-events

No error printed = both senders run. If the Meta token is still wrong, the
Telegram chat gets "Meta stopped accepting the website's ad events" within a
minute or two; with the new token in `META_CAPI_TOKEN`, Telegram stays quiet.

## What was tested

- PHPUnit, the whole suite, and `npm test`, the whole suite, in a clean copy
  of AD-EVENTS-ALERT with only this release's files added.
- New: SitemapTest (index of section files, each page in its section, index
  dates, split past the limit, stale files removed and nothing else touched,
  percent-encoded absolute addresses, no address twice, a second run while one
  writes changes nothing, noindex posts and empty blog categories left out,
  post cover photos, no empty section file), SeoSitemapRobotsTest (brand and
  category pages dated by their newest product, subcategories included),
  SitemapFreshnessTest (no change = no rebuild; a new product, a removed
  product, a scheduled post going live, a new day and a missing file each
  rebuild; the 15-minute and 02:40 schedule; the 900 s storefront fallback).
- The five other tests that read the sitemap now read the section files from
  a temporary folder instead of the real public/sitemap.xml.

## What was not verified

- The build against the live database: the local .env points at production
  and reads from it are refused here, so the counts and timings on the live
  catalogue are first seen when `php artisan sitemap:generate` runs after
  deploy. The fifteen-minute check is about 16 small COUNT/MAX queries.
- Search Console's handling of the index is Google's documented behaviour,
  not observed on this property yet.
