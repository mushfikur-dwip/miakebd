> **DO NOT DEPLOY THIS ZIP (retired 2026-12-06).** It was never deployed. suglow-MASCOT-AI-2026-12-06.zip is built on it and contains all of it (the mascot, her panel, the quiz, her admin page and both of its migrations). Deploying this one after MASCOT-AI would take the AI chat, "Improve her brain" and the chat log out of the bundle again. The commands below are kept only as a record; use DEPLOY-MASCOT-AI-2026-12-06.md.

# Deploy: the shop's mascot and her chat panel, stage 1 (2026-12-05)

Zip: `suglow-MASCOT-STAGE-1-2026-12-05.zip`, built on `suglow-RECEIPT-WORDING-2026-12-05.zip`
(live bundle `app-DBgiWhez.js` checked 2026-12-05; E-RECEIPT and RECEIPT-WORDING share that name and this
zip contains both). New bundle: `app-B2-F-pzX.js`. Two migrations. No new package.

**Deploy THIS zip only.** It contains all of RECEIPT-WORDING and E-RECEIPT. Never deploy an older zip after it.

**She ships switched OFF.** After the deploy the shop looks exactly as before. Nothing shows to customers
until Admin -> AI Helper -> "Show the mascot on the shop" is switched on.

## What the owner asked

"can you give my site a muskot & some intelligence that could suggest customer product ... like my site
have own ai". The plan has three stages; this is stage 1: the mascot, her chat panel, a skin and hair quiz
that builds a routine, a product finder and typed search. No AI company is called in this stage, so there
is no AI bill. Stage 2 (typing to a real AI) is not in this zip.

Her look is the owner's: a stylist who knows skincare, round glasses, short bob with bangs, buttoned white
coat, stethoscope, pants and top, a make-up brush held like a wand.

Design: `docs/superpowers/specs/2026-12-05-mascot-ai-adviser-design.md` (in the project folder, not in the zip).

## What this release changes

### On the shop (only when she is switched on)

- A round button with her picture in the bottom corner of the shop's pages. It appears after the page
  has finished loading, so it costs the first paint nothing.
- It is NOT shown on the cart, checkout, order pages, sign-in, sign-up, forgot password and `/rate`.
- A tap opens her chat: a sheet over the lower 85% of a phone screen, a 380 x 600 card on a computer.
  Her name, the label "AI" and her greeting are at the top.
- Four buttons under her greeting:
  - **Skin routine** - skin type, up to two concerns, budget (1,000 / 2,500 / 5,000 Taka or no limit).
    She answers with four steps (cleanser, treatment, moisturizer, sunscreen), products for each step,
    the total, and whether it fits the budget.
  - **Hair routine** - the same for shampoo, conditioner and hair oil.
  - **Find a product** - pick a product type, get the best matches.
  - **Fashion** - opens the Fashion department (she gives no skincare advice about fashion).
- Typing in her box searches the shop the same way the shop's own search box does.
- Every product she shows has Add to Cart and Buy Now (products with sizes or shades open their page
  instead). A routine has "Add all to cart"; it skips what is already in the cart.
- "Talk to a person" shows the shop's WhatsApp and Call buttons.
- Eight short animations (hello, noting what you type, thinking, found it, celebrating, caring, handing
  over, idle). Visitors whose phone asks for less motion get still pictures only.
- The chat (the last 30 messages) is kept in the customer's own browser for a day, so moving between
  pages or reloading does not lose it. Nothing of it is stored on the server.
- What a customer types is a shop search, so it lands on the Customer Searches page like any search.
  Her panel says so under the text box: "I am an AI adviser, not a doctor. What you type here is saved."
- Bangla, English and right-to-left are all laid out.

She is called an AI adviser everywhere. She is never called a doctor or a dermatologist.

### Admin -> AI Helper (new sidebar row, next to Settings)

- The switch (off / on).
- Her name in Bangla and English (starting value: আভা / Abha) and her greeting in both languages.
- "How she is used": chat opened, quiz started, quiz finished, search typed, product opened, added to
  cart, Buy Now tapped, asked for a person - for today, the last 7 days and the last 30 days.
- "Server test": holds one request open for the seconds typed and says whether the hosting let it finish.
  It changes nothing on the shop. It is needed once, to decide how the AI chat of stage 2 must be built.

The page is behind the existing `settings` permission.

### Under the hood

- New table `adviser_daily_counts` (day, event, count). Counts only: no customer, no phone, no page
  address is stored anywhere by her.
- New sidebar row "AI Helper" (migration `2026_12_05_000002_add_ai_helper_menu`).
- New public routes `GET api/frontend/adviser/routine`, `GET api/frontend/adviser/find` (cached 120 s
  like the product listings; 60 a minute per address under the named throttle `adviser-ask`) and
  `POST api/frontend/adviser/event` (named throttle `adviser-event`). None of them can answer 401.
  Admin routes `api/admin/adviser` (+ `/probe`, named throttle `adviser-probe`).
- Her answers are light on the server: the shelf of a product type is read once a minute for everybody
  (`AdviserPicker::candidates`), and each customer's answer is arithmetic over that list. An admin change
  (a price, a product switched off) clears it at once, like the rest of the shop's cached answers.
- A step's "See more" opens the page of the product type she picked, or the category when that type
  has fewer than three products and so has no page of its own.
- Her panel and her animations are separate files that load on the first tap. Every shopper's first
  load grows by about 5 KB (compressed); the panel is 8.7 KB more on the first tap; the art is 321 KB in
  total, fetched one clip at a time and only when that clip plays.
- Product cards in the shop and her cards now share one cart line (`resources/js/services/cardCartLine.js`)
  and one price rule (`app/Support/CardPrice.php`), so a price or stock rule cannot differ between them.

## Steps

Before: phpMyAdmin -> Export (this release adds one table and one sidebar row).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-MASCOT-STAGE-1-2026-12-05.zip
    php artisan down
    unzip -o suglow-MASCOT-STAGE-1-2026-12-05.zip
    rm suglow-MASCOT-STAGE-1-2026-12-05.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print `2026_12_05_000001_create_adviser_daily_counts_table ... DONE` and
`2026_12_05_000002_add_ai_helper_menu ... DONE`.
`seo:llms` is there because every zip brings its own stale copy of `public/llms.txt`.

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-MASCOT-STAGE-1-2026-12-05.zip ] && php artisan down --retry=60 && unzip -o suglow-MASCOT-STAGE-1-2026-12-05.zip && rm suglow-MASCOT-STAGE-1-2026-12-05.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-B2-F-pzX.js` (it was `app-DBgiWhez.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/adviser

`401` = the admin page's route is live, cached and guarded (before this release: `404`).

    curl -s "https://suglow.com/api/frontend/adviser/routine?kind=skin&skin=oily&budget=2500" | grep -c '"steps"'

`1` = she can build a routine from the live products. This reads products only and stores nothing.

## Then, in the admin (the owner)

1. Reload the admin once. "AI Helper" is in the sidebar next to Settings.
2. Type her name (Bangla and English) and read the two greetings. Save.
3. Switch "Show the mascot on the shop" on.
4. Open the shop on a phone: her button is in the bottom corner. Try a skin routine, "Add all to cart",
   typing a product name, and "Talk to a person".
5. Server test: type 30, press "Run test", keep the page open, and note the line it shows. Stage 2 is
   built from it. It says one of four things:
   - green, "The server answered after 30 seconds": long requests are allowed;
   - red, "The hosting stopped the request after N seconds (code ...)": that N is the limit;
   - red, "No answer came back ... cut off after N seconds, or the internet dropped": run it once
     more; the same N twice is the limit;
   - amber, "The server refused the test (code ...)": nothing was measured (for example more than 6
     tests in a minute). Wait a minute, reload the page and run it again.

If anything looks wrong on the shop, switch her off on the same page: customers then see nothing of her.

## Known limits

- She does not understand free text yet. What a customer types is a product search; the quiz and the
  product finder are fixed questions. Real conversation is stage 2.
- Her picks follow rules (product type, concern, price, stock), not a person's judgement. She shows what
  the shop has in stock for a step and says so when a step has nothing within the budget.
- Not checked on a real phone: how the sheet sits above a real keyboard (checked with a simulated one),
  and an iPhone in Low Power Mode refusing to play the clips (covered by a test only: she then shows the
  still picture).
- Page speed was measured on this computer, mascot on against mascot off: first paint 84 ms against
  84 ms, layout shift 0 against 0. PageSpeed itself can only measure the live site, after the deploy.

## To undo

The quick way: Admin -> AI Helper -> switch her off. The shop is then exactly as before.

The full way: deploy `suglow-RECEIPT-WORDING-2026-12-05.zip` again (old-releases folder) with its own
commands. The new table stays and harms nothing. The "AI Helper" sidebar row also stays and then opens a
"not found" page, because the older bundle does not have it.

## Tests

Clean run on 2026-12-05 in the project tree: `npm test` 916 tests, 0 failed; PHPUnit 2345 tests, 20891
assertions, 0 failed, 2 skipped (as before).
Real Chrome, phone and desktop, against a saved copy of the live pages with every API call answered
locally: 108 of 108 checks (phone flows, product page, hidden pages, Bangla, right-to-left, desktop,
less motion, cookie pop-up).
An independent review of the whole change found nothing critical and three things to fix before
release (server load, a "See more" link that could open a missing page, the server test's wording);
all three are fixed in this zip, each with a test that failed first.
