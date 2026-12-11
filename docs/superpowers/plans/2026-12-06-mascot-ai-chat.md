# Mascot AI chat (stage 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The owner pastes a Claude API key in Admin -> AI Helper, picks the model, writes notes that teach her, tries her in an "Ask her" box, sets a daily cap and switches the AI on; customers then type any beauty question in the mascot's panel and get her answer with product cards from this shop.

**Architecture:** Raw HTTP to the Messages API through Laravel's `Http` (no new package). One model request per browser request: the browser posts a message, the server runs at most one model call, stores the content blocks as received, runs any shop lookup the model asked for and answers `more` until she has answered. History, system text and model are pinned per conversation (append-only). Anything that stops her (off, cap, busy, error) makes the panel fall back to the shop's own search.

**Tech Stack:** Laravel 12, PHP 8.3, in-memory sqlite for PHPUnit, Vue 3 + Vuex + vue-i18n, node:test for JS.

**Spec:** `docs/superpowers/specs/2026-12-05-mascot-ai-adviser-design.md` ("Design: the AI chat (stage 2)", "Design: admin", and "Amendment, 2026-12-06", which wins where they differ).

## Global Constraints

- Never run `artisan migrate` or any artisan write locally (local `.env` is the production database). PHPUnit only, while `bootstrap/cache/config.php` is absent. PHP: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit --filter \"A|B\""`.
- No test calls the real API: `Http::fake()` everywhere. Nobody but the owner ever holds the key.
- The key is write-only: no response, log line, exception message, Vuex state or public setting may contain it or its ciphertext.
- No adviser endpoint answers 401. No payload carries a page URL or path.
- She is never titled doctor or dermatologist. The "AI" label and honesty line stay.
- Every numbered throttle has a third-argument bucket name (`tests/Feature/ThrottleBucketsTest.php`).
- Admin routes: inside the admin group, controller middleware `permission:settings`.
- Language JSON files have duplicate keys: insert as text, never parse and re-dump. `ar.json` gets the English text.
- API wire format (claude-api reference, 2026-12-06): `POST https://api.anthropic.com/v1/messages`, headers `x-api-key`, `anthropic-version: 2026-10-21`, `content-type: application/json`. Never send `thinking`, `temperature`, `top_p`, `top_k`, or a forced `tool_choice` (`any` / `tool`). `output_config: {effort: "low"}`, `max_tokens: 4000`. `tool_choice: {type: "none"}` is allowed. Handle `stop_reason` `end_turn`, `tool_use`, `max_tokens`, `refusal`. Usage fields: `input_tokens`, `output_tokens`, `cache_creation_input_tokens`, `cache_read_input_tokens`. Errors: JSON `{type: "error", error: {type, message}}`; 401 bad key, 402 billing, 403 permission, 404 model not available, 429 rate or spend limit, 500/504/529 their side. `GET /v1/models` lists the models a key can use (`data[].id`).
- Scratch files in `%TEMP%\suglow-mascot\`. No commits (the owner commits).

## Review Focus

- A key or its ciphertext reaching any response, the public settings, a log or an exception text.
- The AI switched on without a key, a model with a price, and a daily cap; or spending continuing past the cap.
- A replayed history that differs from what was stored (re-encoding `{}` as `[]`, changed system text, changed tools) - a 400 on every later turn for a new account.
- A visitor reading or continuing another visitor's conversation; a browser sending earlier turns or system text.
- A product card for an id the model made up, a product no longer on sale, or a price stated in her text.

---

### Task 1: AI settings, the key, the model table

**Files:** Create `config/adviser.php`, `app/Support/Adviser/AdviserAi.php`, `app/Http/Controllers/Admin/AdviserAiController.php`, `app/Http/Requests/AdviserAiRequest.php`, `tests/Feature/Adviser/AdviserAiSettingsTest.php`. Modify `routes/api.php`, `app/Services/SettingService.php`, `app/Http/Resources/SettingResource.php`.

**Interfaces - Produces:**
- `config('adviser.api')`: `url`, `version`, `connect_timeout` 5, `timeout` 20, `max_tokens` 4000, `effort` low. `config('adviser.models')`: id => `name`, `in`, `out`, `cache_read` (USD per million tokens), optional `long_over`, `long_in`, `long_out`. `config('adviser.limits')`: `requests_per_message` 3, `messages_per_visitor_day` 30, `messages_per_conversation` 20, `in_flight` 4, `message_chars` 500, `new_visitors_per_ip_day` 100, `conversation_hours` 24, `keep_days` 60.
- `AdviserAi::GROUP = 'adviser_ai'`; keys `ai_status`, `ai_model`, `ai_budget`, `ai_signin`, `ai_notes`, `ai_key`, `ai_key_hint`, `ai_models`.
- `AdviserAi::page(): array` (never the key: `ai_status`, `ai_model`, `ai_budget`, `ai_signin`, `ai_notes`, `has_key`, `key_hint`, `ready`, `models` => list of `{id, name, in, out, usable}`), `AdviserAi::key(): ?string`, `setKey(string)`, `forgetKey()`, `model(): ?string`, `notes(): string`, `budgetMicro(): int`, `ready(): bool`, `enabled(): bool`, `signinOnly(): bool`, `forStorefront(): array{adviser_ai:int, adviser_ai_signin:int}`, `usable(array $ids)`.
- Routes (admin, prefix `adviser/ai`): `GET /`, `PUT /`, `PUT /key`, `DELETE /key`.

- [ ] Tests first (`AdviserAiSettingsTest`): the page never holds the key or ciphertext; saving a key shows only its last 4; a malformed key is refused (422); removing the key switches the AI off; the switch cannot be turned on without key + model + cap; a model not in the table is refused; notes over 6000 chars refused; staff without `settings` get 403; the public settings (`GET api/frontend/setting`) carry `adviser_ai` and `adviser_ai_signin` and nothing else from the group; a key that no longer decrypts reads as no key.
- [ ] Implement; run the tests; run `ThrottleBucketsTest` and the admin route coverage test.

### Task 2: The Claude client and "Check key"

**Files:** Create `app/Services/Adviser/ClaudeClient.php`, `app/Services/Adviser/ClaudeError.php`, `tests/Feature/Adviser/ClaudeClientTest.php`. Modify `AdviserAiController` (+ `check`), `routes/api.php` (`POST adviser/ai/check`, `throttle:6,1,adviser-check`).

**Interfaces - Produces:**
- `ClaudeClient::models(string $key): array` (list of ids). `ClaudeClient::send(string $key, array|object $body): object` (the decoded response, objects not arrays, so `{}` stays `{}`). Both throw `ClaudeError`.
- `ClaudeError extends RuntimeException` with `public readonly string $kind` (`bad_key`, `billing`, `permission`, `no_model`, `rate`, `invalid`, `busy`, `timeout`, `down`), `public readonly int $status`, message = the API's own `error.message` (never headers).
- `ClaudeClient::encode(mixed): string` = `json_encode` with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION`.

- [ ] Tests first: headers and URL of a send; the body goes out as given; each status maps to its kind; a connection failure is `timeout`; `models()` reads `data[].id`; the key never appears in an exception message; `check` saves the usable ids and answers `{ok, models}` or `{ok:false, kind, message}`; `check` without a key is 422.
- [ ] Implement; run.

### Task 3: Her shop tools

**Files:** Create `app/Services/Adviser/AdviserTools.php`, `tests/Feature/Adviser/AdviserToolsTest.php`.

**Interfaces - Produces:**
- `AdviserTools::definitions(): array` - three tools: `search_products` (`query` string, `type` enum of `ProductTypes` slugs, `concern` enum of concern slugs, `max_price` integer; all optional), `product_details` (`id` integer, required), `shop_info` (no input).
- `AdviserTools::run(string $name, mixed $input): array{content: string, error: bool, ids: int[]}`; `content` is compact JSON.
- `search_products` rows (8 at most): `id`, `name`, `brand`, `type`, `concerns`, `price`, `rating`, `reviews`, `department` (`beauty` / `fashion`). Only storefront, active, on sale now (`StorefrontStock::reported() > 0`, price > 0). With `query`: `ProductSearch::forCatalogue()` order; without: concern match, rating, popularity, photo.
- `AdviserTools::cards(array $ids): array` - `SimpleProductResource` cards for ids still on sale, in the given order, `wishlist` relation set to null.

- [ ] Tests first: words find a product; type and concern narrow; `max_price` uses the card's charged price; a sold-out or inactive product never appears; fashion rows carry `department: fashion` and no concerns; an unknown tool or bad input is an error result, not an exception; `product_details` of an unknown id is an error result; `shop_info` holds the delivery charges; `cards()` drops ids no longer on sale.
- [ ] Implement; run.

### Task 4: Conversations, her instructions, one step of her brain, spend

**Files:** Create migration `database/migrations/2026_12_06_000001_create_adviser_ai_tables.php` (`adviser_conversations`, `adviser_messages`, `adviser_ai_days`), `app/Models/AdviserConversation.php`, `app/Models/AdviserMessage.php`, `app/Models/AdviserAiDay.php`, `app/Support/Adviser/AdviserInstructions.php`, `app/Support/Adviser/AdviserShow.php`, `app/Services/Adviser/AdviserBrain.php`, `app/Services/Adviser/AdviserSpend.php`, tests `AdviserBrainTest`, `AdviserSpendTest`, `tests/Unit/AdviserShowTest.php`.

**Interfaces - Produces:**
- `adviser_conversations`: `token` (32, unique), `visitor` (40, index), `user_id` nullable, `locale`, `model`, `engine`, `system` (text), `customer_messages`, `pending` (model requests used by the open customer message; 0 = idle), `seen` (text, JSON ids from lookups), `cost_micro`, `is_test`, `flags` nullable, `first_question` (200), `closed_at` nullable, `last_at`, timestamps.
- `adviser_messages`: `conversation_id` (index), `role` (`user` / `assistant`), `kind` (`text`, `tools`, `results`, `answer`), `content` (longText, JSON as sent to / received from the API), `text` nullable (what the log shows), `products` nullable (JSON ids shown), `input_tokens`, `output_tokens`, `cache_read`, `cache_write`, `cost_micro`, `ms`, `created_at`.
- `adviser_ai_days`: `day` (date, unique), `cost_micro`, `test_cost_micro`, `questions`, `answered`, `fell_back`, `alerted`.
- `AdviserInstructions::text(string $nameEn, string $nameBn, string $notes): string` (no dates, no per-request values).
- `AdviserShow::read(string $text): array{text: string, ids: int[], mood: string}`.
- `AdviserBrain::ENGINE = 1`; `ask(AdviserConversation, string $message): void`; `step(AdviserConversation, string $key): array{state: 'more'|'ok'|'failed', reply?: string, products?: int[], mood?: string, error?: string, kind?: string, usage?: array}`.
- `AdviserSpend::cost(string $model, object $usage): int` (micro USD, rounded up), `add(int $micro, bool $test): void`, `count(string $column): void`, `todayMicro(): int`, `capReached(): bool`, `figures(): array` (`today`, `last_7`, `last_30` each `{questions, answered, fell_back, cost}`).

- [ ] Tests first: a plain answer (one request) is stored and returned without the show line; a lookup makes the step answer `more`, stores the assistant blocks and the results, and the next request replays both byte-for-byte as stored (`{}` input stays `{}`); the third request carries `tool_choice: none`; ids not seen in a lookup are dropped; an id no longer on sale is dropped; `refusal`, an API error and `max_tokens` with no text give `failed` and close the conversation; the system text and tools of request 2 equal request 1 even after the notes changed; cost for each model from a usage object (Haiku long tier included); the cap closes at the budget; Telegram once at 80% and once at 100%.
- [ ] Implement; run.

### Task 5: The customer's chat

**Files:** Create `app/Support/Adviser/AdviserVisitor.php`, `app/Services/Adviser/AdviserTalk.php`, `app/Http/Controllers/Frontend/AdviserChatController.php`, `tests/Feature/Adviser/AdviserChatTest.php`. Modify `routes/api.php` (frontend `POST adviser/chat` `throttle:20,1,adviser-chat`, `POST adviser/chat/more` `throttle:60,1,adviser-chat-more`; neither cached).

**Interfaces - Produces:**
- `AdviserVisitor::issue(): string`, `AdviserVisitor::id(?string $token): ?string`.
- `AdviserTalk::open(?string $token, string $visitor, ?int $userId, string $locale, bool $test): AdviserConversation` (continues only a conversation of this visitor that is open, idle, same model, same engine, under 20 messages, used in the last 24 h; otherwise a new one), `say(AdviserConversation, string $message, string $key): array`, `more(AdviserConversation, string $key): array`.
- Response, always 200: `{data: {state, conversation, visitor, reply, products, mood}}`; `state` one of `ok`, `more`, `off`, `signin`, `limit`, `busy`, `fallback`. Only `ok` has `reply`, `products` (cards) and `mood`.

- [ ] Tests first: off by default (`off`, no model call); signed-in only without a login is `signin`; a happy answer returns cards; `more` continues; over the day's cap is `limit` with no model call; the visitor's 31st message is `limit`; all slots taken is `busy`; another visitor's conversation token starts a new conversation and never reads the old one; a failed step is `fallback`; a 600-character message is cut to 500; earlier turns or a `system` field in the body are ignored; never a 401 (bad bearer token included); throttled is 429.
- [ ] Implement; run.

### Task 6: Admin: Ask her, figures, chats, pruning

**Files:** Modify `AdviserAiController` (+ `ask`, `askMore`, `chats`, `chat`), `routes/api.php`, `routes/console.php`, `app/Support/ScheduleFallback.php`. Create `app/Console/Commands/PruneAdviserChats.php` (`adviser:prune`), `tests/Feature/Adviser/AdviserAiAdminTest.php`.

**Interfaces - Produces:** `POST admin/adviser/ai/ask` `{message, conversation?}` and `POST admin/adviser/ai/ask/more` `{conversation}` (`throttle:20,1,adviser-ask-staff`) -> the chat payload plus `usage: {input, output, cost_micro, ms, model}` and, when it failed, `error` (the API's text) and `kind`; `GET admin/adviser/ai/chats?page=&unanswered=` -> `{rows: [{token, at, first_question, messages, cost_micro, flags, test}], total, page, pages}`; `GET admin/adviser/ai/chats/{token}` -> `{messages: [{role, text, products: [{id, name}], cost_micro, at}]}`. The `GET admin/adviser/ai` page gains `figures`.

- [ ] Tests first: ask works while the customer switch is off; ask without a key is 422; a failed ask shows the API's message; test chats are marked and excluded from customer figures; the list is newest first and pages; `unanswered` keeps only fallen-back chats; a transcript shows texts and product names, never the system text; `adviser:prune` deletes chats older than 60 days with their messages; staff without `settings` get 403 everywhere.
- [ ] Implement; run.

### Task 7: The admin page

**Files:** Create `resources/js/components/admin/adviser/AdviserAiComponent.vue`, `resources/js/services/adviser/adviserAiAdmin.js` (pure helpers: money text, the reason the switch is locked, the ask loop), `tests/js/adviserAiAdmin.test.js`. Modify `AdviserComponent.vue` (mounts the new card under her name), `resources/js/store/modules/adviser.js`, the three language files (`adviser_admin.ai_*`).

- [ ] Tests first: the key box is a password field with autocomplete off and is emptied after saving; the key is never put in the store; the switch is disabled with the reason until key, model and cap exist; the ask loop follows `more` to the end and stops after 8 rounds; money text for 0, 120 and 1500000 micro dollars; every `adviser_admin.ai_*` key used by the component exists in the three languages.
- [ ] Implement; run `npm test`.

### Task 8: The panel on the shop

**Files:** Create `resources/js/services/adviser/adviserTalk.js` (the chat round: post, follow `more`, give up to search), `tests/js/adviserTalk.test.js`. Modify `adviserApi.js` (`chat`, `more`), `adviserMemory.js` (visitor token and conversation token), `AdviserPanelComponent.vue` (typed text goes to her when `adviser_ai` is on; message kind `ai`; sign-in line; the text box takes 300 characters), language files (`adviser.ai_*`), `tests/js/adviserPayload.test.js`.

- [ ] Tests first: with the AI off the typed text is a shop search as before; `ok` shows her paragraphs and cards and plays the mood; `more` is followed; every other state and a failed request run the shop search on the same words; `signin` adds her sign-in line; the visitor and conversation tokens are sent back and survive a reload; nothing sent holds a URL or path.
- [ ] Implement; run `npm test`.

### Task 9: Everything together

- [ ] `npm test`; full PHPUnit; restore `public/llms.txt` if PHPUnit rewrote it; `npm run build`; the real-browser driver (`mascot-release/run.mjs`) with two added scenarios: AI answer with cards, and fall back to search.

### Task 10: Review

- [ ] One fresh reviewer (Opus, read-only) on the whole change against `suglow-MASCOT-STAGE-1-2026-12-05.zip`, with the Review Focus list. Re-grade, one fix pass (each fix RED -> GREEN), ledger.

### Task 11: Release

- [ ] `make-zip.ps1` (new zip on MASCOT-STAGE-1), `test-release.ps1`, `zipcheck.mjs`, deploy note, retire the MASCOT-STAGE-1 note and move its zip, memory.

---

## Built beyond this plan (2026-12-06, the owner's later messages)

Recorded here so the plan matches what shipped; the design is "Amendment 2,
2026-12-06" in the spec.

- **Task 5b: Improve her brain and quick questions.** `adviser_lessons`
  (`app/Models/AdviserLesson.php`, `QUICK_MAX` 8, 40 lessons), lessons CRUD
  under `admin/adviser/ai/lessons`, lessons folded into her instructions
  (`AdviserInstructions`), `GET frontend/adviser/faq` (cached list of the
  quick questions), the ninth counter `faq_answered`
  (`tests/Feature/Adviser/AdviserLessonsTest.php`).
- **Task 4, changed:** her instructions are stored once per version in
  `adviser_prompts`; a conversation holds `prompt_id`, `key_epoch` and the
  engine (constant + hash of the tool list). No `AdviserAiDay` model.
- **Task 7, grown:** the admin AI part is four components
  (`AdviserAiComponent`, `AdviserLessonsComponent`, `AdviserAskComponent`,
  `AdviserChatLogComponent`) and `adviserAiAdmin.js`; "Teach her" from the
  try-box and from the chat log.
- **Task 8, grown:** the panel's three stages (quick questions, the AI,
  WhatsApp last), `adviserTalk.js` (`talk`, `quickAnswer`, `quickList`),
  the visitor and conversation tokens in `adviserMemory.js`.
- **Task 9, found in the browser check:** the mascot's switch is the master
  switch (`AdviserChatController::open()`), and the admin status line says
  so (`statusOf` in `adviserAiAdmin.js`, label `ai_on_hidden`).
- **Browser checks** (scratch, not in the repo): the admin page replays
  answers recorded from the real API by a PHPUnit recorder; the storefront
  driver plays the AI itself. Backed up outside the project.
