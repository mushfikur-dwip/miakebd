# Store pages styling, import countries and llms.txt page list

Deploy `suglow-PAGES-SEO-2026-10-19.zip` to the existing Suglow installation.

What changes on the site:

- **CMS pages** (`/page/about-us`, `/page/support`, `/page/legal` and the new policy pages) now
  show bold headings, brand-coloured underlined links and paragraph spacing. Before, Tailwind's
  reset made headings and links look exactly like body text. Empty spacer lines typed in the
  page editor are hidden, because the new margins replace them.
- **Import countries**: the homepage FAQ and schema, the no-JavaScript homepage text, the
  brand/category intros and llms.txt now say "South Korea, Japan, Malaysia, Thailand and
  Indonesia" (owner, 2026-10-19). The two short homepage meta descriptions keep the shorter
  "Malaysia, Thailand & Indonesia" wording, to stay within length.
- **llms.txt** lists every active CMS page under "Company and policy pages", instead of three
  hard-coded links, so the new policy pages appear once they are published.

No database migration. This is a full-codebase ZIP, so it also carries everything in
`suglow-BRAND-DIRECTORY-2026-10-19.zip` and the zips before it. If that zip was never deployed,
this one replaces it: read `DEPLOY-BRAND-DIRECTORY-2026-10-19.md`, `DEPLOY-HOMEPAGE-ADMIN-2026-10-19.md`
and `DEPLOY-PHP83-FIX-2026-10-19.md` for their checks.

Tested before packing: PHPUnit 573 tests pass, `npm test` 47 tests pass.

Upload the ZIP beside `artisan`, then run:

```bash
cd ~/domains/suglow.com/public_html &&
php --ri sodium &&
php artisan down --retry=60 &&
unzip -o suglow-PAGES-SEO-2026-10-19.zip &&
bash scripts/deploy.sh &&
rm suglow-PAGES-SEO-2026-10-19.zip &&
php artisan seo:llms &&
php artisan indexnow:submit
```

`scripts/deploy.sh` installs the locked dependencies, clears caches, runs migrations (none in
this release), caches routes and views, regenerates the sitemap and brings the site back up.
`seo:llms` rewrites llms.txt from the live catalogue and pages. `indexnow:submit` tells Bing and
Yandex what changed.

## Checks after deploy

```bash
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
Expect `build/assets/app-CvcQn7YN.js`. Another name means the old build is still served.

```bash
curl -s https://suglow.com/ | grep -c "South Korea, Japan"
```
Expect 2 or more (homepage schema and no-JavaScript text). 0 means the old views are cached:
run `php artisan view:cache` again.

```bash
curl -s https://suglow.com/llms.txt | grep -E "South Korea|/page/"
```
Expect the import line with South Korea and one line per active CMS page.

Then open https://suglow.com/page/about-us: headings should be bold and links underlined in the
brand colour.

## Publishing the policy pages

The page texts are in `docs/pages/` in the repository, not in this ZIP. They go into
Admin → Settings → Pages by copy-paste; see `docs/pages/README.md`. Before publishing, change
the Rangpur delivery charge to ৳50 in Admin → Settings → Order Areas, and fill in every
`[[CONFIRM` marker. After publishing, run `php artisan seo:llms` again so llms.txt lists the
new pages.

See `DEPLOY-REVIEW.md` for rollback guidance.
