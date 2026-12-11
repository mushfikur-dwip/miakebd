> **DO NOT DEPLOY THIS ZIP (retired 2026-12-07).** It was never deployed. suglow-CASH-RESEND-2026-12-07.zip is built on it and contains all of it (the mascot, the AI Helper page and all three migrations). Deploying this one after CASH-RESEND would take the cash page's protection against a double save out of the bundle again. The commands below are kept only as a record; use DEPLOY-CASH-RESEND-2026-12-07.md. Everything else here - what the release changes, "Then, in the admin", "Known limits" - still applies after that deploy. Deploy this zip again only to undo CASH-RESEND.

# Deploy: the mascot answers with AI, stage 2 (2026-12-06)

Zip: `suglow-MASCOT-AI-2026-12-06.zip`, built on `suglow-MASCOT-STAGE-1-2026-12-05.zip`
(which was never deployed: the live bundle on 2026-12-06 is still `app-DBgiWhez.js` and
`/api/admin/adviser` answers 404). New bundle: `app-C_6PLiju.js`. Three migrations run on this deploy
(two of stage 1, one of stage 2). No new package.

**Deploy THIS zip only.** It contains all of MASCOT-STAGE-1, RECEIPT-WORDING and E-RECEIPT. Never deploy
an older zip after it.

**Everything ships switched OFF.** After the deploy the shop looks exactly as before. The mascot shows
only when "Show the mascot on the shop" is switched on, and the AI answers only when you have pasted a
key and switched "Customers can ask the AI" on. Until then no AI company is called and nothing is billed.

## What the owner asked

2026-12-06: "make interface with claude api key where i would just import api key , i can control api
and model from admin deshboard", "i can train and modefy for my own work", "if a customer ask about
anything then it can answer ... skin care super intelligent", "and suggest froduct from my site",
"for normal question helper use freaquent question for more hard question model ai agent will help for
human preference redail to our whatsapp and its the last stage", "give improve brain option that i can
train her", "brain and data save at server data so that if i change api key or use another ai that can
also gives answer".

Design: `docs/superpowers/specs/2026-12-05-mascot-ai-adviser-design.md`, "Amendment" and "Amendment 2"
of 2026-12-06 (in the project folder, not in the zip).

## What this release changes

Stage 1 (the mascot, her panel, the skin and hair quiz, the product finder, typed search, the admin page
"AI Helper") is described in `DEPLOY-MASCOT-STAGE-1-2026-12-05.md`. All of it is in this zip. New here:

### For customers (only when the mascot is shown)

A question goes through three stages:

1. **Quick questions.** A "Quick questions" button lists the questions you wrote (8 at most). A tap
   answers at once from your own words. No AI, no cost. Typing one of them as written does the same.
2. **The AI.** Anything else a customer types goes to the AI (when it is on). She answers in the
   customer's language (Bangla, Banglish or English) in a few sentences, and shows product cards with
   Add to Cart and Buy Now. The cards are only products she looked up in your shop during that chat and
   that are on sale at that moment; a product the AI made up can never become a card.
3. **A person.** When she cannot help (an order, a complaint, a medical matter) she says so and shows
   the WhatsApp and Call buttons. "Talk to a person" is always on the panel as well.

Whenever the AI is off, has reached the day's limit, is busy or fails, the customer gets the shop's own
search on the same words, as in stage 1. The customer never sees an error, a cost or anything about the key.

Under the text box she says: "I am an AI adviser, not a doctor. What you type is sent to an AI service
to answer you and is kept for 60 days. Please do not type personal details."

Limits that protect your money: a question is 300 characters at most; one question uses 3 AI requests
at most; one visitor may ask 30 questions a day; 4 questions are answered at the same time across the
shop (a fifth waits a moment); a chat is continued for 24 hours.

### Admin -> AI Helper (new cards under her name)

- **AI answers**: the switch "Customers can ask the AI"; it cannot be switched on until a key, a model
  and a daily limit are there.
  - **1. Claude API key**: paste it, "Save key". It is stored encrypted on your server and is never
    shown again; the page only says "A key is saved. It ends in XXXX". "Check key" asks the AI company
    which models the key can use (free). "Replace key", "Remove key".
  - **2. Model**: four Claude models with their prices. Haiku is the cheapest and quick.
  - **3. Daily limit (US dollars)**: the most customers' questions may cost in one day. Telegram tells
    you at 80% and when it is reached; from then until midnight she answers with the shop search.
  - "Only signed-in customers may ask the AI" (off by default).
- **Improve her brain**: "What she should know" (notes, up to 6,000 characters: delivery, payment,
  returns, how she should talk) and **Lessons** ("When a customer asks ... She answers ...", 40 at
  most). Tick "Also a quick question for customers" and the lesson is also a stage-1 button.
- **Ask her**: try her before customers do. It works while the switch is off and while the mascot is
  hidden. Under each answer: how many requests, what it cost, how long it took, and a **Teach her**
  button that opens a lesson filled with that question and her answer for you to correct.
- **AI figures**: questions, answered, went to the shop search, cost of customers' questions, cost of
  your own tests; today, 7 days, 30 days.
- **Chats**: what customers asked and what she said; "Only what she could not answer"; "Read" opens a
  chat; "Teach her" works there too. A chat is deleted 60 days after it was last used.
- The status line is green only when customers are really being answered. With the AI on but the mascot
  hidden it says so in amber.

**Your data is yours.** Her notes, lessons and all chats are in the shop's own database. Changing or
removing the key, or choosing another model, keeps all of it. This build talks to Claude models only.

### Telegram (the bot you already have)

- 80% of the daily limit used; the daily limit reached.
- Once a day for each reason, when customers' questions are failing for a reason that does not pass by
  itself: the key was refused, the account has no credit, the key cannot use the chosen model, the
  account's own limit was reached, or the AI company rejected the request itself.

### Under the hood

- Five new tables (migration `2026_12_06_000001_create_adviser_ai_tables`): `adviser_lessons`,
  `adviser_prompts`, `adviser_conversations`, `adviser_messages`, `adviser_ai_days`.
- New public routes `GET api/frontend/adviser/faq` (cached 5 minutes), `POST api/frontend/adviser/chat`
  and `chat/more` (named throttles `adviser-faq`, `adviser-chat`, `adviser-chat-more`). They always
  answer 200 and can never answer 401. Admin routes under `api/admin/adviser/ai`, behind the `settings`
  permission.
- The server talks to `https://api.anthropic.com/v1/messages` with Laravel's own HTTP client. One AI
  request per browser request, 20 seconds at most; the browser asks again while she looks things up.
- `adviser:prune` runs daily at 03:30 (and through the scheduler fall-back): chats older than 60 days.
- The mascot's switch is the master switch: with the mascot hidden the chat address answers "off" and
  nothing reaches the AI, whatever the AI's own switch says.
- An answer that takes longer than 20 seconds is dropped. The AI company still bills it, so it is
  counted against the daily limit as an estimate on the high side.

## Steps

Before: phpMyAdmin -> Export (this release adds six tables and one sidebar row).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-MASCOT-AI-2026-12-06.zip
    php artisan down
    unzip -o suglow-MASCOT-AI-2026-12-06.zip
    rm suglow-MASCOT-AI-2026-12-06.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print three lines ending in DONE:
`2026_12_05_000001_create_adviser_daily_counts_table`, `2026_12_05_000002_add_ai_helper_menu`,
`2026_12_06_000001_create_adviser_ai_tables`.
`seo:llms` is there because every zip brings its own stale copy of `public/llms.txt`.

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-MASCOT-AI-2026-12-06.zip ] && php artisan down --retry=60 && unzip -o suglow-MASCOT-AI-2026-12-06.zip && rm suglow-MASCOT-AI-2026-12-06.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-C_6PLiju.js` (it was `app-DBgiWhez.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/adviser/ai

`401` = the AI page's routes are live, cached and guarded (before this release: `404`).

    curl -s https://suglow.com/api/frontend/adviser/faq

`{"data":[]}` = the new tables exist (the migration ran) and the quick-questions address is live. It is
empty until you tick a lesson as a quick question.

    curl -s -X POST -H "Accept: application/json" -H "Content-Type: application/json" -d '{"message":"hello"}' https://suglow.com/api/frontend/adviser/chat

`{"data":{"state":"off", ...` = the chat address is live and switched off. Off, it stores nothing and
calls nobody.

## Then, in the admin (the owner)

1. Reload the admin once. Open "AI Helper" (next to Settings). Type her name and read the two
   greetings. Save. Leave "Show the mascot on the shop" off for now if you want to test first.
2. Server test (bottom of the page): type 30, "Run test", keep the page open. Note the line it shows.
3. Get a key: console.anthropic.com -> API keys -> Create key. In the same console add a little credit
   and **set a monthly spending limit**: the daily limit on this page is an estimate from token counts,
   the console's limit is the real ceiling.
4. Paste the key under "1. Claude API key" -> "Save key" -> "Check key". It should say "The key works."
   I never see or hold your key; paste it yourself.
5. Choose "Claude Haiku 5.5", type a daily limit (start with 1), "Save".
6. "Improve her brain": write the notes (delivery charges and days, payment, returns, shop addresses,
   how she should talk), "Save notes". Add your most common questions as lessons and tick up to 8 of
   them as quick questions.
7. "Ask her": try 10 questions the way customers write (Bangla, Banglish, English). Read the cost under
   each answer. Where she is wrong, press "Teach her", correct the answer, save.
8. Switch "Show the mascot on the shop" on, then "Customers can ask the AI" on. The line under it turns
   green: "The AI is answering customers."
9. On a phone: open the shop, tap her, try "Quick questions" and type a question.
10. Add one sentence to the shop's privacy page (Admin -> Pages): "Our AI adviser: when you type a
    question to her, your words are sent to an AI service (Anthropic) to write the answer, and the chat
    is kept on our server for up to 60 days. Please do not type personal details."
11. In the first days open "Chats" -> "Only what she could not answer" and teach her from them.

If "Ask her" shows a red line, read the small grey line under it: those are the AI company's own
words. "No answer came in time" = choose a faster model. "She could not finish an answer" with a grey
line about the request = send me that line; customers are not affected while the AI switch is off.

If anything looks wrong on the shop: switch "Customers can ask the AI" off (customers keep the quiz,
the quick questions and the shop search) or switch the mascot off (the shop is exactly as before).

## Known limits (read before switching the AI on)

- **Never run against the real AI service.** I do not hold a key, so every test here used recorded or
  made-up answers. The request format follows the AI company's reference of 2026-12-06. Your "Check
  key" is the first real call (free) and your first "Ask her" is the first real answer (a fraction of a
  cent). Do both before switching the AI on.
- To watch in the first live tries, because only a live key can show them: how long an answer takes on
  this hosting; whether the bigger models finish inside 20 seconds; whether an answer is ever cut short;
  what a typical question really costs (the page shows it).
- The daily limit is an estimate. A few questions already being answered can finish after it is
  reached, and your own tests in "Ask her" are not stopped by it (they are shown apart).
- Prices in her words: she is told not to write prices, the cards carry them. It is an instruction to
  her, not a lock.
- A quick question matches only when typed as written; a reworded one goes to the AI.
- Claude models only. Another AI company would be new work on the same saved brain and chats.
- The Bangla labels are mine and have not been read by a native reader. Arabic shows the English text.
- Not checked on a real phone; checked in Chrome at phone size.

## To undo

Quick: switch the AI off, or the mascot off, on the AI Helper page.

Full: deploy `suglow-RECEIPT-WORDING-2026-12-05.zip` again (old-releases folder) with its own commands.
The new tables stay and harm nothing; the "AI Helper" sidebar row stays and then opens "not found".

## Tests

Clean run on 2026-12-06 in the project tree: `npm test` 977 tests, 0 failed; PHPUnit 2498 tests, 21895
assertions, 0 failed, 2 skipped (as before).
Real Chrome: the admin page against answers recorded from the real server code, 68 of 68 checks (key
box, model and limit, the switches, lessons, Ask her with cost, chat log, removing the key, phone
width); the shop's panel at phone and desktop size, 146 of 146 checks (all of stage 1, plus quick
questions, an AI answer with cards, the hand-over, falling back to the shop search, signed-in only).
An independent review of the whole change found nothing critical and two things to fix before the AI
is switched on: an answer dropped for being too slow was billed but not counted, and nothing told the
owner when a refused key or an empty account stopped the AI. Both are fixed in this zip, each with
tests that failed first. Six smaller remarks are listed in the hand-off and left as they are.
