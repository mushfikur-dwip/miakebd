> **DO NOT DEPLOY THIS ZIP (retired 2026-12-05).** suglow-MASCOT-STAGE-1-2026-12-05.zip is built on it and contains all of it (the lock page's new wording and all of E-RECEIPT). Deploying this one after MASCOT-STAGE-1 would take the mascot's files and her admin page out of the bundle again. Deploy it again only to undo MASCOT-STAGE-1 (see that note's "To undo").

# Deploy: simpler wording on the bill link's lock page (2026-12-05)

Zip: `suglow-RECEIPT-WORDING-2026-12-05.zip`, built on the live `suglow-E-RECEIPT-2026-12-04.zip`
(live bundle `app-DBgiWhez.js` and `POST /r/...` = 404 checked 2026-12-05). Bundle unchanged: this release is
one page of PHP/HTML. No migration, no new package.

**Deploy THIS zip only.** It contains all of E-RECEIPT. Never deploy E-RECEIPT or an older zip after it.

## What the owner asked

After opening a real e-receipt link on the phone: "likho apner mobile number er last 4 digit din".

## What this release changes

The lock page of the bill link (`/r/...`) now says:

- English: "Enter the last 4 digits of your mobile number."
  (was: "Enter the last 4 digits of the mobile number this SMS was sent to.")
- Bangla: "আপনার মোবাইল নম্বরের শেষ ৪ ডিজিট দিন।"
  (was: "যে মোবাইল নম্বরে এই SMS এসেছে, তার শেষ ৪টি সংখ্যা লিখুন।")

Nothing else changes: the same number opens the bill (the one the SMS was sent to), 5 wrong tries still lock
the link, and the heading, the button and the error lines stay as they were.

File: `resources/views/receipt.blade.php`; test: `tests/Feature/PosReceiptLinkTest.php`
(`test_the_link_alone_shows_a_lock_and_nothing_of_the_sale` now pins both lines and refuses the old one).

## Steps

Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-RECEIPT-WORDING-2026-12-05.zip
    php artisan down
    unzip -o suglow-RECEIPT-WORDING-2026-12-05.zip
    rm suglow-RECEIPT-WORDING-2026-12-05.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`seo:llms` is there because every zip brings its own stale copy of `public/llms.txt`.

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-RECEIPT-WORDING-2026-12-05.zip ] && php artisan down --retry=60 && unzip -o suglow-RECEIPT-WORDING-2026-12-05.zip && rm suglow-RECEIPT-WORDING-2026-12-05.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s -o /dev/null -w "%{http_code}\n" -X POST https://suglow.com/r/BCDFGHJKMNPQRSTV

`404` (as before: the lock is still there and the routes are cached).

The bundle name stays `app-DBgiWhez.js`, so it cannot show this release. The real check: open the link from
the e-receipt SMS again (opening it is not a wrong try; links work for 3 days). It should read "Enter the
last 4 digits of your mobile number." and "আপনার মোবাইল নম্বরের শেষ ৪ ডিজিট দিন।"

## To undo

Deploy `suglow-E-RECEIPT-2026-12-04.zip` again (old-releases folder), with the same commands.

## Tests

Clean run on 2026-12-05 in the project tree: `npm test` 771 tests, 0 failed; PHPUnit 2274 tests, 20342 assertions, 0 failed, 2 skipped (as before).
