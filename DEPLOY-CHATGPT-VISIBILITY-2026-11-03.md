# Suglow homepage FAQ visibility update — 3 November 2026

Archive: `suglow-CHATGPT-VISIBILITY-2026-11-03.zip`.

This update keeps the homepage's existing FAQ answers visible after Vue loads. Bootstrap settings, the settings API, initial HTML and structured data use the same answer source. It also includes `docs/audits/2026-11-03-chatgpt-visibility.md`, a specific visibility audit, 30-day work plan and repeatable prompt checklist. It cannot guarantee a first-place ChatGPT recommendation.

No new dependencies or migrations were added for this change. This is an application-only archive of the current checkout, not a minimal file patch. It retains the installation's Composer manifests, `vendor/`, `.env`, database, uploads and runtime storage; the frontend assets are already built. Production deployment has not been performed.

## Verification

- Focused PHP tests: 18 passed, 161 assertions, using in-memory SQLite and explicit testing configuration.
- JavaScript suite: all 278 tests passed.
- Vite production build passed. Existing warnings concern chunk sizes and the mixed static/dynamic English-language import.
- Browser verification could not be completed: Computer Use stopped because it could not confidently determine the current browser URL on Windows. The automated component rendering tests passed, but they do not replace a browser layout and interaction check. Complete the checks below after deployment.
- Archive validation uses `scripts/test-release.ps1` to verify safe paths, excluded secrets/runtime data, checksums and built-asset references.

## Deploy on the existing server

Take a current hosting file/database backup, then upload the ZIP to the existing Suglow application directory containing `artisan`. The path below is the one recorded in this checkout's deployment notes; confirm it is still the correct hosting directory.

```bash
cd ~/domains/suglow.com/public_html
php artisan down --retry=60 && unzip -o -q suglow-CHATGPT-VISIBILITY-2026-11-03.zip && bash scripts/deploy-update.sh
```

The existing update script refreshes autoload files, clears caches, applies any pending migrations from the current checkout, caches routes/views and brings the site up. It does not install or replace Composer dependencies. If a command fails, fix the reported issue before rerunning the update; the site may remain in maintenance mode. Do not run `config:cache` or `php artisan optimize` for this installation.

No catalogue backfill, SEO generation or product-feed submission is required for this FAQ display change.

## After deployment

1. Load the homepage with JavaScript enabled. Find **Frequently asked questions** below the benefit section; expand the Rangpur question and confirm its answer is visible.
2. Open `/stores`, then navigate home without a full reload. Confirm the same FAQ section appears.
3. Check at phone width and use the keyboard to expand/collapse a question.
4. Confirm `/api/frontend/setting` includes `data.homepage_faqs`, and check that its questions and answers match the homepage's FAQPage data.
5. Retest product search and checkout as a brief storefront smoke check.

Review the audit's business-information requests before changing hours, map locations, branch stock claims or authenticity evidence. The code update does not modify business profiles, solicit reviews, submit feeds or change the production catalogue.
