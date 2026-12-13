# SU Answers Skincare Questions Herself: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** SU answers one clear skin or hair problem from her handbook herself (no API), in Bangla, Banglish or English, in two consultation steps, and passes everything else to the existing path (log-in card / AI / shop search).

**Architecture:** A pure recogniser (`AdviserConsult::read`) turns a message plus an optional `topic` into a plan (ask / advise / doctor / emergency) or null. A composer (`AdviserConsultReply::write`) builds the reply from pre-written text in three writings with rotating wordings. `AdviserConsultShop::cards` adds up to 3 product cards. `AdviserChatController::say` runs this as a new step after the greeting. The panel keeps the `topic` for 30 minutes and sends it back.

**Tech Stack:** Laravel (PHP 8.3), PHPUnit, Vue 3, `node --test`. No new packages, no migrations.

**Spec:** `docs/superpowers/specs/2026-12-13-adviser-own-answers-design.md` (approved by the owner 2026-12-13). Read it before Task 1.

## Global Constraints

- **Build in a clean copy, never the main tree** `E:\suglow-web\miakebd`: other sessions edit adviser files there, and the main tree lacks the live odd-picks fix. Base = `suglow-SMS-SWITCH-2026-12-13.zip`, which the owner chose over SU-ALL and which went live on 2026-12-13 at about 03:00. If a newer zip has been built on it by the time you start, use that one. Task 0 sets this up.
- **No git commits.** The owner commits the tree. Each task ends with its tests green instead of a commit.
- No new composer or npm packages. The server never runs `composer install`. No migrations.
- The chat answer is always HTTP 200 with exactly these fields, in this order: `state, conversation, visitor, reply, products, mood, posts, topic`. Never a 401 or a 422.
- Precision over recall: when anything is unclear, `AdviserConsult::read` returns null and the message goes on unchanged.
- SU's own text (all three writings) never contains: `retinol`, `retinoid`, `tretinoin`, `adapalene`, `hydroquinone`, `peel` (case-insensitive; Bangla spellings too: `রেটিনল`, `হাইড্রোকুইনোন`, `পিল`).
- Any advise reply whose care or avoid text names an acid (`salicylic`, `glycolic`, `lactic`, `AHA`, `BHA`, `azelaic`, or the Bangla spellings) ends with that writing's pregnancy line.
- At most 3 product cards. Mood: `caring` for ask / doctor / emergency and for advise with no cards; `found` for advise with cards.
- Local answers only for messages of at most `AdviserFaq::MAX_CHARACTERS` (160) characters. Emergency replies have no length limit.
- `hello`, `hi` and `salam` are greetings. Never use them as skincare samples in tests.
- Language JSON files: insert keys as text, never by JSON decode/encode round-trip (duplicate keys exist).
- PHPUnit only while `bootstrap/cache/config.php` is absent (else the tests hit production). PHP is Herd's `php.bat`.
- PHPUnit rewrites `public/llms.txt`: restore it from the base zip before `make-zip.ps1`.

## Review Focus

1. **Mixed script** ("amar ত্বক oily, mukhe bron"): any Bangla letter means a Bangla reply (Task 1 test).
2. **Bangla digits and bare numbers in step B** ("২২ বছর, তৈলাক্ত", "22"): read as age 22 (Task 2 test).
3. **Impossible ages** ("boyos 120", "boyos 0"): no age read, so a step B with nothing else is null; ages 1–12 take the child path (Task 2 and Task 4 tests).
4. **A stale topic on an unrelated question** (topic `acne` + "CeraVe ta valo?"): null, so the message goes on (Task 3 test).
5. **The same problem again while its topic is open** (topic `acne` + "amar bron"): ask again, not advise (Task 2 test).

---

### Task 0: Build copy

**Files:** none in the product. Working copy at `%TEMP%\suglow-own-answers` (Git Bash: `$TEMP/suglow-own-answers`).

- [ ] **Step 1: Create the copy.** `git -C /e/suglow-web/miakebd worktree add --detach "$TEMP/suglow-own-answers" HEAD`, then `unzip -o <base zip> -d "$TEMP/suglow-own-answers"`.
- [ ] **Step 2: Make it runnable.** Copy `.env` and `storage/installed` from the main tree. Create `storage/framework/{cache/data,sessions,views,testing}`, `storage/logs`, `storage/app/public` and `bootstrap/cache` (empty, with no `config.php`). Copy `vendor/` and `node_modules/` from the main tree, and compare file counts afterwards (a temp-folder sweep has emptied vendor before).
- [ ] **Step 3: Baseline.** Run `php.bat vendor/bin/phpunit --filter Adviser` and `npm test`. Expected: green. Record the counts; every later task keeps them green plus its new tests.

### Task 1: Shared writing detector

**Files:**
- Create: `app/Support/Adviser/AdviserWriting.php`
- Modify: `app/Support/Adviser/AdviserGreeting.php` (its private `writing()` and `words()` call the new class; its `BANGLISH` list moves there)
- Test: `tests/Unit/AdviserWritingTest.php`; `tests/Unit/AdviserGreetingTest.php` unchanged and green

**Interfaces:**
- Produces: `AdviserWriting::words(string $text): list<string>`, which is SearchText-normalised, NFC, with doubled letters collapsed (exactly today's `AdviserGreeting::words`).
- Produces: `AdviserWriting::of(string $message, list<string> $words, string $lang): string`, returning `'bn'|'banglish'|'en'`. Any `\p{Bengali}` gives `bn`. A word in `AdviserWriting::BANGLISH` gives `banglish`. Otherwise `$lang === 'bn'` gives `banglish`, else `en`.
- `BANGLISH` = the greeting's list plus: `amar, apnar, mukhe, mukh, gale, nake, kopale, pithe, chul, chule, hoise, hoyeche, hocche, hoy, ache, nai, ki, korbo, korte, kivabe, keno, onek, khub, bron, dag, shushko, tel, tailakto, boyos, bochor`.

- [ ] **Step 1: Write the failing test** `AdviserWritingTest`:
  - `of('আমার মুখে ব্রণ', …)` returns `'bn'`;
  - `of('amar ত্বক oily, mukhe bron', …)` returns `'bn'`;
  - `of('amar mukhe bron', …, 'en')` returns `'banglish'`;
  - `of('I have acne', …, 'en')` returns `'en'`;
  - `of('I have acne', …, 'bn')` returns `'banglish'`;
  - `words('Hiii   BRON!!')` returns `['hi', 'bron']`.
- [ ] **Step 2: Run it.** `php.bat vendor/bin/phpunit tests/Unit/AdviserWritingTest.php`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement** `AdviserWriting` and point `AdviserGreeting` at it.
- [ ] **Step 4: Run** `tests/Unit/AdviserWritingTest.php tests/Unit/AdviserGreetingTest.php`. Expected: PASS.

### Task 2: Recognising a problem, the age and the skin type

**Files:**
- Create: `app/Support/Adviser/AdviserConsultWords.php` (vocabulary only)
- Create: `app/Support/Adviser/AdviserConsult.php`
- Test: `tests/Unit/AdviserConsultTest.php`

**Interfaces:**
- Consumes: `AdviserWriting::words`, `AdviserWriting::of`, `AdviserKnowledge::HANDBOOK`.
- Produces: `AdviserConsultWords::TOPICS`, of type `array<string, array{phrases: list<string>, needs: list<'age'|'skin'>}>`, keyed by **every** HANDBOOK key (37). `phrases` = the handbook `says` words plus more customer spellings in Latin and Bangla script, as typed, normalised at first use. `needs` follows one rule, and a test pins it:
  - `['age','skin']` when the topic's handbook `shop` hints name a type in `AdviserConsultWords::FACE_TYPES = ['face-wash','moisturizer','sunscreen','serum','toner']` and the topic is not in `SKIN_TOPICS`;
  - `[]` for `chapped-lips`;
  - `['age']` for everything else.
- Produces: `AdviserConsultWords::SKIN_TOPICS`, of type `array<string, 'oily'|'dry'|'combination'|'sensitive'>`, equal to `['oily-skin' => 'oily', 'dry-skin' => 'dry', 'combination-skin' => 'combination', 'sensitive-skin' => 'sensitive']`. When one of these is the plan's topic, it also sets the plan's `skin`.
- Produces: `AdviserConsultWords::SKIN`, of type `array<string, 'oily'|'dry'|'combination'|'sensitive'|'normal'>` (word or phrase to skin type, in the three writings: oily/tailakto/tel tel/তৈলাক্ত, dry/shushko/শুষ্ক, combination/mixed/মিশ্র, sensitive/songbedonshil/সংবেদনশীল, normal/সাধারণ).
- Produces: `AdviserConsult::read(string $message, ?string $topic, string $lang): ?array`, returning `array{kind: 'ask'|'advise'|'doctor'|'emergency', topic: ?string, age: ?int, skin: ?string, writing: 'bn'|'banglish'|'en', said: string}` or null. `said` is the customer's own matched words for the problem (for mirroring). `$topic` that is not a HANDBOOK key is treated as null.

Rules `read()` must follow (this task covers only ask and advise; Task 3 adds the gates in front):
- A phrase matches as a contiguous word sequence. If one topic's match lies wholly inside a longer match of another topic, the shorter one is dropped ("bron er dag" is `acne-marks`, not `acne`; "pithe bron" is `body-acne`).
- A `SKIN_TOPICS` match counts as a topic only when no other topic matched; otherwise it is read as the skin type.
- Two or more topics left: null.
- Age: an integer 1–99 next to `bochor/bochhor/boyos/years/yrs/yo/বছর/বয়স`, or a bare integer 1–99 when a topic is open or a topic matched. Outside 1–99: no age.
- No topic matched, `$topic` open, and an age or a skin type read: advise for `$topic`. Nothing read: null.
- One topic matched: advise when every `needs` item is known, otherwise ask. This holds even if it equals the open `$topic` (asked again).
- A topic with `needs = []`: always advise.

- [ ] **Step 1: Write the failing tests** (`$r = AdviserConsult::read(...)`):
  - `read('amar mukhe onek bron, ki korbo?', null, 'bn')` gives kind `ask`, topic `acne`, writing `banglish`, and `said` contains `bron`;
  - `read('আমার মুখে ব্রণ', null, 'bn')` gives `ask`, `acne`, `bn`;
  - `read('I have pimples on my face', null, 'en')` gives `ask`, `acne`, `en`;
  - `read('bron er dag jacche na', null, 'bn')` gives topic `acne-marks`; `read('pithe bron', null, 'bn')` gives `body-acne`;
  - `read('22 bochor, oily skin, mukhe bron', null, 'bn')` gives `advise`, `acne`, age 22, skin `oily`;
  - `read('22, oily', 'acne', 'bn')` gives `advise`, `acne`, 22, `oily`; `read('২২ বছর, তৈলাক্ত', 'acne', 'bn')` gives `advise`, 22, `oily`;
  - `read('22', 'acne', 'bn')` gives `advise`, age 22, skin null;
  - `read('amar bron', 'acne', 'bn')` gives `ask` (Review Focus 5);
  - `read('amar skin oily', null, 'bn')` gives `ask`, topic `oily-skin`;
  - `read('oily skin, bron hoy', null, 'bn')` gives topic `acne` and skin `oily`;
  - `read('boyos 120', 'acne', 'bn')` is null; `read('boyos 0', 'acne', 'bn')` is null;
  - `read('amar bron ar chul pore', null, 'bn')` is null (two topics);
  - `read('dhonnobad', 'acne', 'bn')` is null;
  - `read('thot fete geche', null, 'bn')` gives `advise`, `chapped-lips` (`needs = []`);
  - topic `'nonsense'` behaves exactly like null.
  - Also a test that `array_keys(AdviserConsultWords::TOPICS)` equals `array_keys` of the flattened HANDBOOK, and that every `needs` is a subset of `['age','skin']`.
- [ ] **Step 2: Run** `tests/Unit/AdviserConsultTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** `AdviserConsultWords` and `AdviserConsult::read`. Keep it pure: no DB, cache, clock or facade (like `AdviserFaq`). Normalise phrases once into a static index.
- [ ] **Step 4: Run** the test. Expected: PASS.

### Task 3: Danger, doctor-only and leave-to-the-AI gates

**Files:**
- Modify: `app/Support/Adviser/AdviserConsultWords.php`, `app/Support/Adviser/AdviserConsult.php`
- Test: `tests/Unit/AdviserConsultTest.php` (more tests)

**Interfaces:**
- Produces: `AdviserConsultWords::EMERGENCY`, of type `list<array{0: list<string>, 1: list<string>}>`. It fires when one word or phrase of the first list and one of the second appear in the message. The pairs are: a swelling word (`fule, fula, ফুলে, swell, swollen, swelling`) with a face word (`thot, thont, lip, jibh, jib, tongue, mukh, face, chokh, eye, gola, throat`); and a breathing word (`shash, nishash, nisshas, শ্বাস, breath, breathing`) with a trouble word (`kosto, problem, parchi na, nite pari na, difficult, hard, can't, cannot`).
- Produces: `AdviserConsultWords::NOT_COSMETIC`, of type `array<string, list<string>>`, with ids `warts, mole-change, vitiligo, psoriasis, hives, lice, infection, steroid-damage`, built from `AdviserKnowledge::NOT_COSMETIC`. `mole-change` needs `til/তিল/mole` **and** a change word (`boro, bodlacche, bodlay, rong, change, changing, growing, rokto, bleeding`).
- Produces: `AdviserConsultWords::DOCTOR_TOPICS = ['fungal-acne','eczema','seborrhoeic-dermatitis']` and `AI_TOPICS = ['product-reaction','stretch-marks']`.
- Produces: `AdviserConsultWords::LEAVE`, of type `list<string>`, covering:
  - pregnancy, breastfeeding and conceiving (`pregnant, pregnancy, garbhoboti, গর্ভবতী, breastfeeding, buke dudh, বুকের দুধ, conceive, baby nite chai`);
  - ingredient names (`niacinamide, vitamin c, hyaluronic, ceramide, salicylic, retinol, aha, bha, benzoyl`);
  - product types (`face wash, facewash, sunscreen, serum, toner, moisturizer, moisturiser, lotion, shampoo, conditioner, hair oil, face oil, night cream, face cream`). Bare `oil` and `cream` are deliberately left out: "mukhe onek oil" describes oily skin, and "cream dile jole" is a reaction;
  - money words (`taka, tk, ৳, টাকা, price, dam, budget`);
  - use and compare words (`use kora jabe, use korbo, can i use, safe, valo naki, better, vs, naki, kon ta, which`).
- `read()` order:
  1. EMERGENCY, which returns kind `emergency`, topic null, at any length;
  2. length over 160, which returns null;
  3. NOT_COSMETIC, which returns kind `doctor`, topic `'nc:<id>'`;
  4. any LEAVE phrase, which returns null;
  5. topic matching (Task 2); a matched `DOCTOR_TOPICS` topic returns kind `doctor` with that topic; a matched `AI_TOPICS` topic returns null.

- [ ] **Step 1: Write the failing tests:**
  - `read('notun cream lagiye thot fule geche, shash nite kosto hocche', null, 'bn')['kind']` is `emergency`;
  - `read(str_repeat('amar mukhe onek bron ', 12) . 'jibh fule geche', null, 'bn')['kind']` is `emergency`;
  - `read('hater upor achil hoyeche', null, 'bn')` gives `doctor`, `nc:warts`;
  - `read('til ta boro hocche', null, 'bn')` gives `doctor`, `nc:mole-change`; `read('til er tel ki valo?', null, 'bn')` is null;
  - `read('kopale choto choto chulkani dana, ghame bare', null, 'bn')` gives `doctor`, `fungal-acne`;
  - `read('ami pregnant, mukhe bron', null, 'bn')` is null;
  - `read('bron er jonno face wash dao', null, 'bn')` is null;
  - `read('bron, 900 takar moddhe', null, 'bn')` is null;
  - `read('CeraVe ta valo?', 'acne', 'bn')` is null (Review Focus 4);
  - `read('niacinamide ki bron kome?', null, 'bn')` is null;
  - `read('pete fata dag (stretch marks)', null, 'bn')` is null;
  - `read('notun product dile chulkay', null, 'bn')` is null;
  - an existing Task 2 positive still gives `ask`.
- [ ] **Step 2: Run** the test. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the gates in that order.
- [ ] **Step 4: Run** `tests/Unit/AdviserConsultTest.php`. Expected: PASS.

### Task 4: Reply composer and the English text

**Files:**
- Create: `app/Support/Adviser/AdviserConsultReply.php`
- Create: `app/Support/Adviser/ConsultText/English.php` (class `App\Support\Adviser\ConsultText\English`)
- Test: `tests/Unit/AdviserConsultReplyTest.php`

**Interfaces:**
- Consumes: the plan array from `AdviserConsult::read`, and `AdviserKnowledge::BY_AGE` (for meaning only; the text is written in the class).
- Produces: each writing class has `public const TOPICS`, of type `array<string, array{name: string, term: string, why: string, care: string, avoid: string, doctor: ?string}>`, keyed by every HANDBOOK key except `AI_TOPICS`. It also has `public const NOT_COSMETIC`, of type `array<string, string>` (id to name), `public const SKIN` (skin to word), and `public const FRAMES`, of type `array<string, list<string>>`, with keys:
  - `open` with `{said}`, 3 or more variants;
  - `term` with `{term}`, 3 or more;
  - `ask_age_skin`, 3 or more;
  - `ask_age`, 3 or more;
  - `mirror` with `{age}` and/or `{skin}`, 3 or more;
  - `bridge`, 3 or more;
  - `none_found`, 2 or more;
  - `close`, 3 or more;
  - `doctor_lead`, 2 or more;
  - `not_cosmetic` with `{name}`, 2 or more;
  - `child` (age 1–12), 1 or more;
  - `teen` (13–19), 1 or more;
  - `pregnancy`, exactly 1;
  - `emergency`, exactly 1.
- Produces: `AdviserConsultReply::write(array $plan, int $cards, int $seed): string`, plus `AdviserConsultReply::textFor(string $writing): class-string` (returns `ConsultText\Bangla`, `Banglish` or `English`; Task 5 adds the other two).
- Composition rules:
  - **ask:** `open` + `term` + (`ask_age_skin` if `needs` has skin, else `ask_age`).
  - **advise:**
    - `mirror` (only the parts known), then `why`, then `care`, then `avoid`;
    - plus `child` for ages 1–12, or `teen` for 13–19;
    - plus `doctor_lead` + `doctor` when the topic has one;
    - plus the `pregnancy` line when care or avoid names an acid;
    - plus `bridge` when `$cards > 0`, else `none_found`; then `close`;
    - for `acne` at age 1–7: the `doctor` reply only, with no cards (the handbook sends a child under 8 to a doctor).
  - **doctor:** `doctor_lead` + the topic's `doctor`. For a topic `'nc:<id>'`, use `not_cosmetic` with `{name}` = `NOT_COSMETIC[<id>]` (the prefix stripped).
  - **emergency:** the `emergency` line only.
  - Each variant list is indexed by `($seed + crc32($frameKey)) % count`. `ask` and `advise` use disjoint frames, so two replies in a row never repeat a paragraph. Parts are joined with a blank line; at most 6 paragraphs; no headings or bullets.

- [ ] **Step 1: Write the failing tests** (writing `en`):
  - **ask:** a plan with topic `acne` and `said` = `'pimples'` gives text containing `pimples`, `acne`, and the age question.
  - **advise:** a plan with age 22 and skin `oily`, with 2 cards, gives text containing `22`, `oily` and the bridge line; with 0 cards it contains the `none_found` line.
  - **Child:** a plan with topic `acne` and age 6 is a doctor reply, with no bridge.
  - **Seeds:** seeds 0..11 give at least 3 distinct ask texts for one plan.
  - **Pregnancy line:** an `advise` for every topic whose English `care` or `avoid` matches `/salicylic|glycolic|lactic|\bAHA\b|\bBHA\b|azelaic/i` ends with the `pregnancy` line.
  - **Banned words:** no string anywhere in `English::TOPICS` or `FRAMES` matches `/retinol|retinoid|tretinoin|adapalene|hydroquinone|peel/i`.
  - **Coverage:** `array_keys(English::TOPICS)` equals the HANDBOOK keys minus `AI_TOPICS`; every `FRAMES` key is present with its minimum count; every `{placeholder}` used by a frame is one of `said, term, age, skin, name`.
  - **emergency:** the reply equals `English::FRAMES['emergency'][0]`.
- [ ] **Step 2: Run** `tests/Unit/AdviserConsultReplyTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** the composer. **Write `English`** from the handbook: each `why`, `care` and `avoid` restates that entry's handbook text in plain customer words and adds nothing it does not say. `term` is short ("acne"). Use short sentences, the second person, no "As an AI", and at most one emoji per reply (in `close` only).
- [ ] **Step 4: Run** the test. Expected: PASS.

### Task 5: Bangla and Banglish text

**Files:**
- Create: `app/Support/Adviser/ConsultText/Bangla.php`, `app/Support/Adviser/ConsultText/Banglish.php`
- Modify: `app/Support/Adviser/AdviserConsultReply.php` (`textFor`)
- Test: `tests/Unit/AdviserConsultReplyTest.php` (the coverage, banned-word and pregnancy tests run for all three writings through a data provider)

**Interfaces:** the same constants as `English`, with the same keys.

- [ ] **Step 1: Turn the Task 4 coverage, banned-word, pregnancy and placeholder tests into a data provider** over `['bn' => Bangla::class, 'banglish' => Banglish::class, 'en' => English::class]`. Add the Bangla banned spellings and the acid spellings `স্যালিসাইলিক`, `গ্লাইকোলিক`, `ল্যাকটিক`. Also assert:
  - **Bangla:** every `Bangla` string contains Bengali letters, and none contains a Latin word other than ingredient and term names;
  - **Banglish:** `Banglish` contains no Bengali letters;
  - **Polite form:** neither contains the familiar `tumi`, `tomar` or `তুমি`.
- [ ] **Step 2: Run** the test. Expected: FAIL (classes missing).
- [ ] **Step 3: Write `Bangla` and `Banglish`** from the English meaning, as a Bangladeshi shop assistant would say it: polite `apni`/`আপনি`, everyday words ("tel tel bhab", "bron", "dag"), and scientific terms kept in English ("eke sadharonoto *acne* bole"). Same rules as Task 4.
- [ ] **Step 4: Run** the test. Expected: PASS.

### Task 6: Product cards for step B

**Files:**
- Create: `app/Services/Adviser/AdviserConsultShop.php`
- Test: `tests/Feature/Adviser/AdviserConsultShopTest.php` (uses the `BuildsAdviserShop` trait like `AdviserChatTest`)

**Interfaces:**
- Consumes: `AdviserPicker::find(...)` **as it exists in the build base**. On the PICKS chain the signature is `find(string $type, array $concerns, ?int $budget)`; on the main tree it also takes `string $skin`. It also consumes `AdviserTools::cards(array $ids): array` and `AdviserQuiz::SKIN_WEIGHTS`.
- Produces: `AdviserConsultShop::cards(string $topic, ?string $skin): array`, a list of `SimpleProductResource` arrays with at most 3 items, in this way:
  - walk the topic's handbook `shop` hints in order, skipping `words:` hints;
  - `"type/concern"` becomes `find(type, [concern], null)`; a bare `"type"` becomes `find(type, $skinConcerns, null)`, where `$skinConcerns` are the `SKIN_WEIGHTS[$skin]` concerns with weight 1.0 (`[]` for null, `normal` or `combination`);
  - take the first product of each hint not already taken, until 3;
  - return `AdviserTools::cards($ids)`;
  - for a topic in `DOCTOR_TOPICS` or `AI_TOPICS`, return `[]`;
  - wrap everything in try/catch, returning `[]` on any Throwable.

- [ ] **Step 1: Write the failing tests:**
  - with the trait's shop holding an acne face wash, a moisturizer and a sunscreen, `cards('acne', 'oily')` returns 3 cards in hint order (face wash first);
  - `cards('fungal-acne', 'oily')` returns `[]`;
  - with an empty catalogue, `cards('acne', null)` returns `[]`;
  - never more than 3 cards.
- [ ] **Step 2: Run** `tests/Feature/Adviser/AdviserConsultShopTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test. Expected: PASS.

### Task 7: The chat step, the `topic` field, hand-over and counting

**Files:**
- Modify: `app/Http/Controllers/Frontend/AdviserChatController.php` (`say()`, `answer()`, the class docblock step list)
- Modify: `app/Support/Adviser/AdviserEvents.php` (`NAMES` gains `consult_asked`, `consult_answered`, `consult_doctor`, `consult_handover`)
- Test: `tests/Feature/Adviser/AdviserChatTest.php`, plus any test that asserts the field list or used a sample message that now gets a local answer

**Interfaces:**
- Consumes: `AdviserConsult::read`, `AdviserConsultReply::write`, `AdviserConsultShop::cards`.
- Produces: the answer gains `'topic' => $ok ? ($with['topic'] ?? null) : null` as its 8th field. The request may carry `topic` (string); one that is not a HANDBOOK key is null.
- In `say()`, inside the existing `if (!$claimed)` path, right after the greeting:
  1. Load `$ai = AdviserAi::load()` earlier if needed.
  2. Skip local when `$ai->enabled()` and the request's `conversation` is a non-empty string.
  3. Otherwise `$plan = AdviserConsult::read($message, $topic, $lang)`. For a plan:
     - advise: cards from `AdviserConsultShop::cards($plan['topic'], $plan['skin'])` (none for other kinds);
     - reply: `AdviserConsultReply::write($plan, count($cards), crc32($message))`;
     - mood per Global Constraints;
     - `topic` in the answer: `$plan['topic']` for kind `ask`, else null;
     - events: `consult_asked` (ask), `consult_answered` (advise), `consult_doctor` (doctor / emergency).
     - It returns `ok` before the AI switch, sign-in, visitor token and day count, like the lesson and greeting steps.
  4. With no plan but a valid `$topic`: record `consult_handover`, and when the message goes on to `$this->talk->say(...)`, send `'[SU asked about: ' . <HANDBOOK name> . '] ' . $message` in place of `$message`.

- [ ] **Step 1: Write the failing feature tests:**
  - **Guest, AI off:** with the mascot shown and the AI off, a guest's `amar mukhe onek bron, ki korbo?` gives `state` `ok`, `topic` `acne`, `products` `[]`, `mood` `caring`, `conversation` null and `visitor` null. `Http::assertNothingSent()`. No `AdviserConversation` rows. `adviser_daily_counts` has `consult_asked` = 1.
  - **Step B:** the same guest sends `{message: '22, oily', topic: 'acne'}` and gets `ok`, `topic` null, at most 3 products, and mood `found` when products are not empty. `consult_answered` = 1.
  - **Signed in, AI on:** with `aiReady()` and `customer()`, `amar mukhe bron` is answered locally (`Http::assertNothingSent()`).
  - **Open AI conversation:** with the AI on and `conversation` set to an existing token, the same message goes to the AI (fake the Claude reply as the existing AI tests do).
  - **Hand-over:** with the AI on and a signed-in customer, `{message: 'ami pregnant, eta ki use kora jabe?', topic: 'acne'}` reaches the AI. The stored first user message starts with `[SU asked about: Acne (pimples)] `. `consult_handover` = 1.
  - **Guest hand-over:** a guest with the same body gets `signin`.
  - **Lesson first:** the owner's lesson "bron hole ki korbo" (taught with `teach()`) still wins over the local answer.
  - **Greeting first:** `salam` still gets the greeting.
  - **Hidden mascot:** with the mascot hidden, the answer is `off`.
  - **Photo:** with a photo posted, the local step is skipped (on the PHOTO-VOICE base; mirror that suite's photo-post helper).
  - **Emergency:** `jibh fule geche, shash nite kosto` gives `ok`, no products, and the reply equals the emergency line for its writing.
  - **Field list:** every `array_keys($answer->json('data'))` assertion expects the 8 keys in order.
- [ ] **Step 2: Run** `php.bat vendor/bin/phpunit --filter AdviserChatTest`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Sweep the old tests.** Run `php.bat vendor/bin/phpunit --filter Adviser`. Some old tests will now fail because a sample message gets SU's own answer (known: `test_a_greeting_is_answered_in_kind_with_no_products_while_the_ai_is_off`, whose `amar mukhe bron hoise` used to expect `off`). For each one:
  - if the test is about the AI or the search fallback, change its message to one with no handbook problem (e.g. `niacinamide ar vitamin C eksathe use kora jabe?`);
  - if it pinned the old `off` answer for a skincare problem, assert the new local `ok` instead.
- [ ] **Step 5: Run** `php.bat vendor/bin/phpunit --filter Adviser`. Expected: PASS.

### Task 8: The panel keeps and sends the topic

**Files:**
- Modify: `resources/js/services/adviser/adviserMemory.js` (`TOPIC_KEY = "suglow_adviser_topic"`, `TOPIC_MAX_AGE_MS = 30 * 60 * 1000`)
- Modify: `resources/js/services/adviser/adviserTalk.js` (`talk()`)
- Modify: `resources/js/components/frontend/adviser/AdviserPanelComponent.vue` (`closed()` calls `this.memory.setTopic(null)`)
- Test: `tests/js/adviserMemory.test.js`, `tests/js/adviserTalk.test.js`

**Interfaces:**
- Produces: `memory.topic(): string|null` and `memory.setTopic(value: string|null): void`. The stored value is `{topic, at}`. It is accepted only when `topic` matches `/^[a-z0-9-]{1,40}$/` and `now() - at < TOPIC_MAX_AGE_MS`; otherwise `topic()` returns null. It survives storage that throws, like the other keys.
- `talk()`: when no `photo` is given, the request body includes `topic: memory.topic()`. On a final `ok`, it calls `memory.setTopic(typeof chat.topic === "string" ? chat.topic : null)`. Any other state leaves the topic alone.

- [ ] **Step 1: Write the failing tests:**
  - memory: `setTopic('acne')` then `topic()` gives `'acne'`; after 30 min + 1 ms (injected `now`), `null`; `setTopic('<x>')` gives `topic()` null; storage that throws gives null and no throw;
  - talk, with a fake api whose `chat` records its body:
    - the body has `topic: 'acne'` after the memory was set;
    - an `ok` reply with `topic: 'acne'` stores it;
    - an `ok` reply with `topic: null` clears it;
    - a `signin` reply leaves it;
    - a call with a photo sends no `topic`.
- [ ] **Step 2: Run** `node --test tests/js/adviserMemory.test.js tests/js/adviserTalk.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `npm test`. Expected: PASS.

### Task 9: The admin figure

**Files:**
- Modify: `resources/js/components/admin/adviser/AdviserComponent.vue` (the `events` list gains `"consult_answered"` after `"faq_answered"`)
- Modify: `resources/js/languages/en.json`, `ar.json`, `bn.json`: insert as text after the `"event_faq_answered"` line:
  - en / ar: `"event_consult_answered": "Skin questions SU answered herself (no AI)",`
  - bn: `"event_consult_answered": "SU নিজে যে ত্বকের প্রশ্নের উত্তর দিয়েছে (এআই ছাড়া)",`
- Test: `tests/js/adviserAdminPage.test.js` (and any test pinning the events list)

- [ ] **Step 1: Write the failing test.** The admin page's events list includes `consult_answered`, and each language file has `event_consult_answered` exactly once (read as text and count it).
- [ ] **Step 2: Run** `node --test tests/js/adviserAdminPage.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement** (text insertion only).
- [ ] **Step 4: Run** `npm test`. Expected: PASS.

### Task 10: The wording sheet for the owner (STOP for review)

**Files:**
- Create: `scripts/consult-sheet.php` (CLI: `php.bat scripts/consult-sheet.php <out.html>`; requires `vendor/autoload.php`; pure classes only, no Laravel boot)
- Output: `E:\suglow-web\miakebd\docs\adviser\consult-sheet-2026-12-13.html` (so the owner can open it in the app)

- [ ] **Step 1: Write the script.** For every topic and each of `bn`, `banglish` and `en`, it writes two rows:
  - the step A reply (the `said` word is the topic's first phrase in that writing);
  - the step B reply, at age 24 with skin `oily` for face topics, and 2 cards.
  It also writes the doctor reply for each `DOCTOR_TOPICS` and `NOT_COSMETIC` id, and the emergency line. Use seed 0. Output is an HTML table (UTF-8, `<meta charset="utf-8">`), one row per reply, with columns topic, step, writing, text.
- [ ] **Step 2: Run it.** Open the file and check the row count.
  - Handbook keys: 37.
  - Minus the 2 AI topics and the 3 doctor topics: 32 consultation topics.
  - Of those, `chapped-lips` has one step only. The other 31 have both steps.
  - Rows per writing: 31 × 2 + 1 + 3 doctor + 8 not-cosmetic + 1 emergency = 75.
  - Total: × 3 writings = **225 rows**.
  If Task 2/3 changed a list, recompute and state the number.
- [ ] **Step 3: Hand the sheet to the owner and stop.** Ask them to mark any wording to change. Apply their corrections to the `ConsultText` classes and re-run Tasks 4–5 tests before Task 11.

### Task 11: Release

- [ ] **Step 1: Full suites in the build copy.** `bootstrap/cache/config.php` must be absent. Run `php.bat vendor/bin/phpunit` (whole suite) and `npm test`. Expected: green, with counts = baseline + new tests.
- [ ] **Step 2: Build.** Restore `public/llms.txt` from the base zip, then run `npm run build` and `powershell -NoProfile -ExecutionPolicy Bypass -File make-zip.ps1 -Name ADVISER-OWN-ANSWERS-<date> -Extra @('DEPLOY-ADVISER-OWN-ANSWERS-<date>.md')`.
- [ ] **Step 3: Verify.** Run `powershell -File scripts/test-release.ps1 -Archive <zip>` and ZIPCHECK against the base zip. The only differences may be this plan's files, the rebuilt `public/build`, and the note.
- [ ] **Step 4: Hand off.** Write the deploy note and paste the old-style SSH block in chat. It needs no `migrate` (unless the base still needs its own). Post-deploy marker: a guest `POST api/frontend/adviser/chat` with `{"message":"amar mukhe onek bron, ki korbo?","lang":"bn"}` answers `"state":"ok"` with `"topic":"acne"`. Tell the owner which other sessions' work the zip carries.

## Amendment 1 (2026-12-13)

See spec Amendment 1. Changes to this plan:
- **Task 0:** the base is the zip that ships the K-Beauty Book (`AdviserKBeauty`), built on SMS-SWITCH. Rebuild the build copy from that zip. The existing copy at `.claude/worktrees/adviser-own-answers` is based on SMS-SWITCH only.
- **Task 7:** insert the consultation step right **after** the Book's step in `AdviserChatController::say`. Add a test showing that a Book question (`amar dry skin hole ki korbo?`) still gets the Book's card and that the consultation does not answer it. Add `consult_*` events only on the consultation's own answers.
- **Task 3:** if the Book already answers reactions, emergencies or pregnancy before this step, keep this plan's emergency gate anyway, as a second safety net. Its tests call `AdviserConsult::read` directly.
