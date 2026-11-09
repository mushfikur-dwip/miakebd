# Suglow trust pages, second pass — 3 November 2026

Archive: `suglow-TRUST-PAGES-V2-2026-11-03.zip`, built on `suglow-BANNER-FIT-2026-11-03.zip` (sha256 cd2135db…, the other session's re-pack), which itself carries `suglow-TRUST-PAGES-2026-11-03.zip`. Every zip is the whole codebase and the last one deployed wins: deploy this one, and do not deploy BANNER-FIT or TRUST-PAGES after it.

## What happened on the first deploy

`suglow-TRUST-PAGES-2026-11-03.zip` went live at about 03:28 with its migrations:

- the social-link migration worked: the homepage schema and the settings API now give `facebook.com/suglow01` and `instagram.com/suglow00`;
- the page migration filled nothing. It only writes a page whose body is blank, and the live bodies were not blank: About us held `<h1 class="ql-align-center">About us</h1>` plus empty paragraphs, Legal held `<p>Legal</p>`, Support held `<p>Support</p>`. The page's own title, typed into the editor, counted as content.

## What this release changes

- `app/Support/TrustPages.php` — a body whose only words are the page's own title now counts as blank. A body with any other words is still left alone.
- `database/migrations/2026_11_03_000003_fill_title_only_trust_pages.php` — runs the fill again, so the three live pages receive the About us, Legal and Support content.
- `tests/Feature/TrustPagesTest.php` — the three live bodies as test cases, plus a page with real words that must be kept.

Everything else is exactly the BANNER-FIT zip: the wide homepage banner fix (bundle `app-DT08dneY.js`), the trust-page content, the social-link repair.

## Verification

- `TrustPagesTest` 9 tests, `ContentPageSeoTest` 9 tests, `SocialProfilesTest` 9 tests green; the full PHPUnit suite was re-run after the change (count in the chat hand-off).
- Archive: `scripts/test-release.ps1`, an independent central-directory check (no backslashes, no `.env`/`storage/`, changed files byte-identical to the tree), and a diff against the BANNER-FIT zip showing only the three files above and the notes changed, nothing lost.

## Deploy on the existing server

phpMyAdmin export first (one data migration runs).

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-TRUST-PAGES-V2-2026-11-03.zip && rm suglow-TRUST-PAGES-V2-2026-11-03.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache && php artisan sitemap:generate ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-TRUST-PAGES-V2-2026-11-03.zip
rm suglow-TRUST-PAGES-V2-2026-11-03.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan sitemap:generate
php artisan up
```

## After deployment

1. `php artisan migrate:status | tail -3` — `2026_11_03_000003_fill_title_only_trust_pages` shows `Ran`.
2. `curl -s -A "Mozilla/5.0" https://suglow.com/page/about-us | grep -c "Who we are"` — 1 or more. Same for `/page/legal` with "Terms of sale" and `/page/support` with "Contact us".
3. `curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1` — `app-DT08dneY.js` (the banner fix).
4. Open the three pages in a browser; edit any wording in Admin → Pages. Add the trade licence number and importer details there when ready.
