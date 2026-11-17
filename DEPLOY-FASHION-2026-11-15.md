> **DO NOT DEPLOY `suglow-FASHION-2026-11-15.zip` (retired 2026-11-15).** It went live on 15 Nov and its code is inside `suglow-STEADFAST-2026-11-15.zip`, which was built on it: deploy that zip with `DEPLOY-STEADFAST-2026-11-15.md`. The old zip is in `old-releases-do-not-deploy`; deploying it would roll the site back. The description below is kept as history.

# Deploy: the fashion department — suglow.com/fashion (2026-11-15)

One zip: `suglow-FASHION-2026-11-15.zip`, the whole website code. It is built on
`suglow-PRODUCT-CONTENT-2026-11-14.zip` and contains it, so deploy only this
zip, and never an older zip after it.

`product-content-2026-11-14.zip` is not website code: it is the names-and-texts
file of the previous release. If its step 2 (`products:apply-content`) has not
been run yet, run it after this deploy exactly as
`DEPLOY-PRODUCT-CONTENT-2026-11-14.md` describes. The two do not depend on each
other.

## What it adds

- **A fashion department at `suglow.com/fashion`**, a shop inside the shop: the
  banner you upload, three picture buttons in this order — **Women, Men, Bags** —
  one tile for every category you add under each, then New arrivals, Best
  selling and Fashion offers, the delivery strip, and questions with answers.
- **You run it from the admin.** Settings → Product Categories: a category
  added under Women's Fashion, Men's Fashion or Bags shows on the page, in the
  menu and in the filters by itself. A category with no products yet is shown
  and marked "Coming soon". Add a fourth department under Fashion and a fourth
  button appears.
- **Banner picture.** The category form has a new field, "Banner image (wide)"
  (1689 × 600). On the Fashion category it is the banner of `/fashion`; on any
  other category it is shown across the top of that category's page. A tick
  removes it.
- **Menu links.** "Fashion" in the header, the phone menu and the footer —
  only while the Fashion category exists and is active.
- **Tiles on category pages.** A category that has categories under it
  (Women's Fashion → Saree, Kurti …) shows one tile for each above its
  products. Skin Care now shows Sunscreen and Mask the same way.
- **Written for Google as fashion, not as cosmetics.** Fashion pages and
  products no longer say "100% authentic" or "imported directly from South
  Korea, Japan…" — that is true of the cosmetics, not of a saree. They get
  their own titles ("Saree Price in Bangladesh", "Women's Fashion in
  Bangladesh — Shop Online"), descriptions, questions ("Can I return it if it
  does not fit?"), structured data, breadcrumbs that lead back to `/fashion`,
  and one line with the other names people search by — English, Banglish and
  Bangla ("Also searched as sari, sharee and শাড়ি").
- **Sitemap, llms.txt and IndexNow** list `/fashion` once it has products.
  Until then the page is open but marked `noindex`, so Google does not file an
  empty page.

It does **not** move any existing product: the churi, jhumka, bags and hair
clips stay where they are (your decision, 15 Nov). And sizes and colours for
clothes are not part of this release — no product on the site uses them yet,
so they need their own testing with stock, POS and checkout.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.
`php artisan fashion:setup` is still in the code: if `suglow.com/fashion` answers
404, run it once. It only adds what is missing.

## Then, in the admin

1. Settings → Product Categories: open **Women's Fashion**, **Men's Fashion**
   and **Bags** and upload a picture for each (square, like the other
   categories). These are the three buttons. Until then each button is a
   tinted block with its name.
2. Open **Fashion** and upload the banner (wide, 1689 × 600).
3. Add your categories under the three (Saree, Kurti, Panjabi, Vanity Bag …)
   with a picture each, and add products in them.
4. When the first products are in, tell Google (or wait a night, these run by
   themselves):

       php artisan seo:generate && php artisan seo:llms && php artisan sitemap:generate && php artisan indexnow:submit --all

Renaming is safe: a renamed category's old address redirects to the new one,
and the Fashion category keeps the address `/fashion` whatever you call it.

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-DBKAQ195.js` = the new code is live (before: `app-B1EMzRB6.js`).

    curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/fashion

`200` = the page is open. `404` = `fashion:setup` has not run.

    curl -s https://suglow.com/fashion | grep -o '<h1>[^<]*</h1>'

`<h1>Fashion for Women &amp; Men</h1>`.

    curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" https://suglow.com/product-category/fashion

`301 https://suglow.com/fashion`.

    curl -s https://suglow.com/api/frontend/fashion | head -c 90

Starts with `{"data":{"title":"Fashion for Women & Men in Bangladesh`. A reply
that says the route could not be found means `route:cache` did not run.

    curl -s https://suglow.com/fashion | grep -o 'noindex, follow' | head -1

`noindex, follow` while the department has no products — expected. It turns
into `index, follow` by itself with the first product.

In the browser: the header shows **Fashion**; `/fashion` shows the three
buttons Women, Men, Bags.

## What was tested

- PHPUnit, the whole suite, in a clean copy built from the previous zip.
  `tests/Feature/FashionPageTest.php` (21 tests) covers the page, its markup,
  the three departments and their order, the API, the product rows, the 301,
  fashion wording on category and product pages (and that cosmetics pages kept
  theirs), sitemap and llms.txt, the banner upload, a rename of the Fashion
  category, and a new category showing at once.
- `npm test`, the whole suite. `tests/js/fashionPage.test.js` (11 tests)
  renders the real page component: the heading, the three buttons in order,
  tiles, "Coming soon", the rows, the banner, the menu links.
- The page was looked at in a browser at phone and desktop width, with sample
  data (the live shop has no fashion categories until `fashion:setup` runs).
- `phpunit.xml`: the test run's memory cap is raised from 512M to 1024M. The
  first run in a freshly unpacked copy crossed 512M inside an existing
  product test that resizes a large picture; a second run in the same copy,
  and every run in the working folder, peaks at 438 MB. The file is read only
  by the tests - the website does not use it.

## To undo

Deploy the previous zip's code again — or simply switch the **Fashion**
category off in the admin: `/fashion` then answers 404 and the menu links
disappear. Nothing else in the database is touched by this release.
