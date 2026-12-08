# Suglow trust pages + social profile links — 3 November 2026

Archive: `suglow-TRUST-PAGES-2026-11-03.zip` (whole codebase, built from the working tree; the CHATGPT-VISIBILITY homepage FAQ change from earlier today is already live and ships again unchanged).

## Why

Measured on 2026-11-03 (logged out, search on): ChatGPT, Perplexity and Google AI Mode rank Rangpur cosmetics shops on evidence published outside their own sites. Two things on suglow.com worked against that and are fixed here; the rest (Google Business Profiles, reviews, listings) is owner work, listed at the end.

1. **About us, Legal and Support were empty.** `/page/about-us`, `/page/legal` and `/page/support` were live with 14-18 words each (title plus footer line). The engines said in their own words that they rank on "published authenticity policies" and "available customer information".
2. **The Facebook link in Admin → Settings → Social Media was a share link** (`facebook.com/share/1Ng2pYXPBw/`). A share link returns HTTP 400 to crawlers, so the Organization schema's `sameAs` tied the shop to nothing. The page it opens is `facebook.com/suglow01` (11K followers, 8 recommendations). Instagram (`suglow00`, named in the page's intro) was not set at all.

## What ships

- `app/Support/TrustPages.php` — the About us, Legal and Support content, written from the facts the site already states (phone, outlets, source countries, warehouse, delivery time and charge, 7-day free returns, pixels). About us ends with a Bangla section.
- `database/migrations/2026_11_03_000002_fill_blank_trust_pages.php` — writes that content into each of the three pages **only while its body is blank**. A page written in Admin → Pages is never overwritten; after this deploy the owner can edit all three there.
- `app/Support/SocialProfiles.php` — the social links as crawlable profile addresses; share links are left out of `sameAs`.
- `database/migrations/2026_11_03_000001_canonical_social_profile_links.php` — rewrites that one known share link to `https://www.facebook.com/suglow01` and fills the empty Instagram field with `https://www.instagram.com/suglow00`. An address the owner typed is left alone.
- `app/Http/Requests/SocialMediaRequest.php` — Admin → Settings → Social Media now refuses a share link with an explanation.
- `app/Support/SiteSchema.php` — `sameAs` reads through SocialProfiles.
- Tests: `tests/Feature/SocialProfilesTest.php` (9), `tests/Feature/TrustPagesTest.php` (6); `SocialMediaTikTokTest` payload updated to a real page address.

No new Composer packages, no frontend change (the built assets are the ones already live).

## Verification

- PHPUnit: full suite, 1,238 tests, 10,383 assertions, 2 pre-existing skips, no failures (7 min 7 s on in-memory SQLite with `bootstrap/cache/config.php` absent).
- JavaScript: 278 tests passed (`npm test`).
- Archive: `scripts/test-release.ps1` plus an independent central-directory check (no backslashes, no `.env`/`storage/`, changed files byte-identical to the tree).

## Deploy on the existing server

Take a phpMyAdmin export first: this release runs two data migrations (settings rows and page bodies).

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-TRUST-PAGES-2026-11-03.zip && rm suglow-TRUST-PAGES-2026-11-03.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache && php artisan sitemap:generate ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-TRUST-PAGES-2026-11-03.zip
rm suglow-TRUST-PAGES-2026-11-03.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan sitemap:generate
php artisan up
```

Never `config:cache`, `optimize` or `storage:link` on this server; never extract with the file manager.

## After deployment

1. `php artisan migrate:status | tail -3` — both `2026_11_03_…` migrations show `Ran`.
2. Open https://suglow.com/page/about-us, /page/legal and /page/support — each shows the new sections (About us: "Who we are", "Our stores in Rangpur", "How we keep products authentic", a Bangla section). Then `curl -s -A "Mozilla/5.0" https://suglow.com/page/about-us | grep -c "Prime Medical College Gate"` — at least 1 (the crawler HTML carries the body).
3. `curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o '"sameAs":\[[^]]*\]'` — lists `facebook.com/suglow01` and `instagram.com/suglow00`, no `share/` link.
4. Admin → Settings → Social Media shows the page address; pasting a share link there is refused.
5. Admin → Pages: edit any wording, and add the trade licence number and importer details when ready (they were not published because they are not verified).

## Owner work the code cannot do (what actually moves the AI ranking)

- Google Business Profile: claim and complete **both** outlets; category "Cosmetics store" (the RAMC listing is "Health and beauty shop", the Prime Medical listing has no phone, no reviews and only a plus-code address); same name, phone, website, photos.
- Reviews: ask every happy customer for a Google review on the right outlet; answer each one. Google AI Mode built its whole Rangpur answer from these profiles and their review text.
- Listings and mentions: brand retailer pages (AXIS-Y lists KC Bazar), the Bangladesh Yellow Pages, local directories, a mention in any Rangpur shopping guide. Today a Google search for "suglow" excluding suglow.com returns only Suglow's own Facebook, Instagram and YouTube posts.
- Hostinger CDN: the exact official `GPTBot/1.1` user agent gets HTTP 429 (training crawler only; search crawlers are fine). If model-memory answers matter, allow it in hPanel's bot rules.
