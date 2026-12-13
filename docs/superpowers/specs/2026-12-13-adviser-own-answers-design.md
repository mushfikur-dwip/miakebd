# SU answers skincare questions herself: design

Date: 2026-12-13. Status: waiting for the owner's approval.

## Intent and the why

The owner asked: *"ai assistant ke ki tumi machine learning knowledge dite parbe? ... skin care niye knowledge dite thako jeno ata sob pore and tomar moto buje sob and already api key ache jeta parbe na seta jeno automaticly api er help nei, but kuno vabe jeno answer robotic na hoy"*.

In plain words, SU (the storefront mascot, `AdviserChatController`) should:

1. know skincare well enough to answer the common questions **herself**, with no API call: free, instant, and available to guests and while the AI is switched off;
2. hand whatever she cannot answer to the AI (Claude) automatically;
3. never sound robotic.

Why now: SU is switched on for the live shop (`adviser_status` 5), but the AI is off (`adviser_ai` 10). Her 37-problem handbook (`AdviserKnowledge::HANDBOOK`) is read only by the AI. So today, when a guest types "amar mukhe onek bron, ki korbo?", the chat answers `off` and the panel shows search results with no advice (checked on live 2026-12-13). Even once the AI is on, every skincare question would be a paid call.

Success looks like this: a customer types a common skin or hair problem in their own words, in Bangla, Banglish or English, and gets an answer that reads like a knowledgeable shop assistant. She asks a question back the way a consultant would, explains the problem, says what to do and what to avoid, and suggests a few products, all without an API call. The owner pays only for the questions she really cannot answer.

## Decided by the owner

- **Guests keep the log-in card** (2026-12-13, "Keep log-in card", which repeats the rule from 2026-12-12). When SU cannot answer a guest herself, the guest sees the existing log-in card, exactly as today. SU's own answers are for everyone, guests included.
- SU's earlier consultation brief (2026-12-12) still holds: listen, ask the age first, name the usual term, explain the cause, solve it with products.
- **The log-in card still appears as soon as a guest opens SU while the AI is on** (2026-12-13, "As soon as they open"). `AdviserPanelComponent.opened()` keeps calling `tellSignin()` for guests. SU's own answers still work for a guest who types anyway, and the card appears again when she cannot answer.
- **Wording review comes before the zip** (my pick, stated to the owner, who did not object). After the build, the owner gets a readable sheet of every Bangla and Banglish answer. The zip is built once they have read it, and their corrections go in first.
- Her honesty line, the AI's privacy notice, the greeting step and the brand order stay as they are.

## Goals

- SU recognises one clear problem from the handbook in the customer's own words and answers it herself in two short steps: she asks, then she advises.
- Her answers are written for customers in all three writings: Bangla script, Banglish and English. Every answer says the same as the handbook and nothing more.
- Danger signs and the handbook's "not beauty problems" get an immediate doctor reply, with no products, for everyone.
- Everything else goes on to the existing path: the log-in card for guests, the AI for signed-in customers when the AI is on, the shop search when it is off.
- The owner can see how many questions SU answered herself.

## Non-goals

- Training or hosting a model of our own. It is impossible on the Hostinger Business plan and would be far weaker than Claude.
- Reusing old AI answers for new customers, or any "similar question" matching that needs another API.
- Product-pick quality. The session "AI product recommendation logic" is changing `AdviserPicker` / `AdviserMatch` right now. This work only calls the picker.
- Photos and voice. That is the "Skincare image analysis and voice chat" worktree session.
- Changing the AI's own instructions or handbook text (`AdviserInstructions`, `AdviserKnowledge::text()`).

## Anti-goals (failure even if it "works")

- **A canned answer to a question the customer did not ask.** Precision over recall, the same rule as `AdviserFaq`. A miss costs little: the message goes to the AI or the log-in card. A wrong hit gives bad advice and the AI never sees the message.
- **Medical claims beyond the handbook**, a diagnosis, or sounding like a doctor. She says "eke sadharonoto ... bole", never "apnar ... hoyeche".
- **Robotic replies**: the same paragraph every time, headings and bullet lists in a chat, "As an AI ...", forms of address that do not fit.
- **Sending a pregnant customer or a child the adult routine.**
- **Hijacking an AI conversation that is in progress.**

## Approaches considered

1. **SU's own answers written from the handbook** (chosen). Rules recognise the problem from the customer's words, and the replies are pre-written text in a natural voice with rotating wordings. Free, instant, safe and predictable, and it works for guests. Its limit is that it covers the 37 handbook problems only, and writing the text is the bulk of the work.
2. **Reusing stored AI answers for similar questions** (semantic cache). Rejected: matching needs embeddings, which is another paid API. It risks giving one person's skin advice to someone else, and it does nothing until the AI is on and paid for.
3. **Training or running a small model ourselves.** Rejected: shared PHP hosting has no way to run one, and the quality would be far below Claude.

The owner handed over the how (they talk about outcomes), so approach 1 is my call. "Learning" stays the existing loop: **Teach her** in Admin -> AI Helper turns a good AI answer into a lesson, and `AdviserFaq` then answers that question with no API. The other session is adding helpful / wrong-product feedback. That is theirs, and nothing here depends on it.

## How it behaves

### Where it sits in the chat

`AdviserChatController::say` today checks, in order: off, too short, owner's lessons, greeting, AI switch, signed in, AI. The new step goes **after the greeting and before the AI-switch check**:

1. mascot hidden -> `off`
2. too short -> `fallback`
3. owner's lesson -> `ok` (unchanged; a lesson always wins)
4. greeting -> `ok` (unchanged)
5. **SU's own answer -> `ok`** (new)
6. AI off -> `off` (the panel runs the shop search)
7. guest -> `signin` (the log-in card, as decided)
8. AI

Step 5 is skipped when the request carries an open AI `conversation`, so the AI keeps a thread it has started. It is also skipped when a photo is posted, once the photo/voice work lands. Like steps 3 and 4, step 5 answers guests, works with the AI off and past the day's cap, issues no visitor token and stores no chat.

### The two steps of a consultation

**Step A, she asks.** The message names exactly one handbook problem in words she recognises (each problem's `says` list, extended with more customer spellings in the three writings, normalised with the shop's `App\Support\Search` helpers the way `AdviserFaq` does). It also contains nothing she should not answer herself (see "What she leaves to the AI"). She replies with:

- a warm opening that uses the customer's own word for it ("bron", "pimple", "ব্রণ");
- the usual name, said once as general knowledge ("eke sadharonoto acne bole");
- the handbook's `ask`, usually age and skin type, as one natural question.

No products yet. The answer carries the problem's key (a new `topic` field), which the panel holds and sends back with the next message. If the first message already gives the age and skin type ("22 bochor, oily skin, mukhe bron"), she goes straight to step B.

**Step B, she advises.** The next message arrives with a `topic`, and it reads as an answer: an age, a skin type word in any of the three writings, or both. She replies, in a few short paragraphs:

- why it happens, briefly;
- what to do and how long it takes;
- what to avoid;
- when to see a doctor, if the handbook has a `doctor` line;
- two or three products: the handbook's `shop` hints passed to `AdviserPicker::find()` with the skin type she was told; the picker's own rules decide which.

Age and life stage come from `AdviserKnowledge::BY_AGE`: under 13 gets the basics only plus a doctor for real problems, and teenagers get no retinol or strong peels. If the reply is not an answer (another question, a new problem), step 5 does not apply and the message goes on to the AI or the log-in card. The panel forgets the `topic` after step B, when the panel is closed, or after 30 minutes.

When a signed-in customer's step B message goes to the AI instead, the AI is told the topic SU was asking about, so the customer does not have to repeat it.

### Danger signs and "not beauty problems"

Emergency words (tongue, lip or face swelling, trouble breathing, after a new product) get an immediate reply: get help now, no products, no questions. The `NOT_COSMETIC` list (warts, moles that change, white patches, psoriasis-like plaques, hives, lice, infections, burns, steroid-cream damage) gets a calm "this needs a dermatologist, not a product" with no products. These replies are for everyone and take precedence over steps A and B.

### What she leaves to the AI

Anything she cannot answer with certainty goes on (step 6 onwards):

- two or more problems in one message;
- pregnancy, breastfeeding or trying to conceive;
- ingredient or product questions ("niacinamide ki?", "CeraVe ta valo?", "eta ki use kora jabe?");
- comparisons, prices or availability;
- long messages (the same character and concept limits as `AdviserFaq`);
- anything not in the handbook.

### How she sounds

- **Language:** Bangla letters get a Bangla answer. Latin letters with Banglish words, or the site language bn, get a Banglish answer. Otherwise she answers in English. This is the same rule as `AdviserGreeting`, so the helper should be shared rather than copied.
- **Variety:** every connecting part (opening, "it's usually called", the age/skin question, the bridge to products, the close) has 3 or 4 wordings per writing. The choice rotates so the same customer never gets the same paragraph twice in a row. The per-problem facts (why, care, avoid) are written once per writing, so the advice never drifts between versions.
- **Mirroring:** she repeats the customer's details back ("22 bochor, oily skin, tai ...").
- **Form:** short sentences, two to five small paragraphs, no headings, no bullet lists, at most one emoji, polite "apni". Her mood is `caring` in step A and `found` in step B when products are shown.

### Where the text lives

The customer-facing text goes in its own file (or files) next to the handbook, keyed by the handbook's problem keys. It is not part of `AdviserKnowledge::text()`, so the AI's instructions and their cached version stay unchanged. A test fails when a handbook problem has no customer text in any of the three writings, or when a key in the text no longer exists in the handbook.

### Counting

`AdviserEvents` records `consult_asked` (step A), `consult_answered` (step B), `consult_doctor` (danger or not-cosmetic) and `consult_handover` (a step B reply that went on). The figures on the Admin -> AI Helper page gain a line showing how many questions SU answered herself.

## Calls made after the builder check (mine, for the owner to check)

- **What step A asks.** SU asks the age for every problem, and the skin type only for face problems. Step B accepts an age, a skin type word, or both. She does not ask the handbook's red-flag questions (blisters, fever, diabetes, sudden hair loss, thick velvety skin) and then try to parse yes or no. Instead, step B always includes the handbook's `doctor` line as "if you have ..., see a doctor". A problem with nothing to ask (for example chapped lips) is answered in one step.
- **Which problems are never hers.** Problems whose handbook entry says to refer always, or to skip product recommendations (for example fungal acne), get the doctor reply. A reaction to a product goes to the AI, or gets the doctor reply if it mentions swelling. Stretch marks go to the AI because the main case is pregnancy. The builder lists these per handbook key, and a test pins the list.
- **Pregnancy.** SU's own text never names retinol or other retinoids, hydroquinone or strong peels; those are the AI's to discuss. Wherever her text names an acid or another active (salicylic acid, AHA), step B adds one fixed line: if you are pregnant or breastfeeding, check with your doctor first. A message that mentions pregnancy, breastfeeding or trying to conceive goes to the AI. For a guest that means the log-in card, under the owner's rule.
- **Danger replies.** The emergency and "not beauty problem" check runs right after the greeting, for everyone, at any length, and even when the message names several problems. The only exception is when an AI conversation is open, because the AI follows the same rules. The check matches phrases, not single ambiguous words. "til" counts only with a change ("til boro hocche", "rong bodlacche"), and the precision tests include "til er tel" (sesame oil) as a no-match.
- **`words:` shop hints** are skipped. Cards come only from the type/concern hints through `AdviserPicker::find()`. If nothing is found, step B answers without cards.

## Constraints

- **Deploy:** the server never runs `composer install`, so there are no new PHP packages. New code is plain PHP, Laravel and Vue. There are no migrations unless the builder finds one is unavoidable.
- **Order of work:** build only after the "AI product recommendation logic" session in this folder has finished. It is editing `AdviserPicker`, `AdviserMatch`, `AdviserBrain` and adding `AdviserProfile` / `AdviserInsights`, and it may touch the chat controller and the panel. The photo/voice worktree branch also touches `AdviserChatController`; whoever merges second resolves that.
- The answer JSON stays a 200 with the existing seven fields, plus `topic`. There is never a 401 or a 422 (see the controller's docblock). The panel tests that pin the field list must be updated, not worked around.
- "hello" / "hi" are greetings (step 4). Tests must not use them as sample skincare questions.
- PHPUnit rewrites `public/llms.txt`. Restore it before building the zip.
- Release packaging follows the usual hand-off: tests, a zip checked against the previous head, and the SSH block in chat.
- **Build base.** The owner chose `suglow-SMS-SWITCH-2026-12-13.zip` (PHOTO-VOICE + PICKS + GREETING + the SMS switch) over the competing SU-ALL zip, and it went live on 2026-12-13 at about 03:00. The odd-picks fix exists only in that line, not in the main tree. Build in a clean copy extracted from it, or from a newer zip built on it, never straight from the main tree. SU-ALL has no local-answer step either, so nothing here duplicates it.

## Left to the builder

- Class and file names, and how the recognition rules are structured, provided they are pure and deterministic like `AdviserFaq` / `AdviserGreeting`.
- How the rotating wording is seeded (for example by message hash plus topic).
- How the panel stores and expires `topic` (in its existing memory, alongside `conversation`).
- How the topic reaches the AI on hand-over (a short line in front of the first message is fine).
- The exact extra customer spellings per problem, as long as precision tests cover near misses: "bron er dag" must be acne marks, not acne; "pithe bron" must be body acne.
- Copy review: give the owner a readable sheet of all Bangla and Banglish answers after the build, so they can correct wording they don't like.

## Amendment 1 (2026-12-13): build on top of the K-Beauty Book

At 04:22 on 2026-12-13, another session committed a "K-Beauty Book" to main (commit a7d2a5b: `AdviserKBeauty`, `AdviserCustomerCare`, and a new step in `AdviserChatController`). It holds 36 ready-written answers that SU gives free, with no AI, in Bangla, Banglish and English. They cover general how-to and routine questions (oily or dry skin care, how to use niacinamide, vitamin C or toner pads, double cleansing, night and Korean routines), plus reaction and pregnancy answers. It answers in one message and shows no product cards. It is not live yet.

The owner chose to **build on top of it later** (2026-12-13, "Build on top later"):

- **Order in `say()`:** lessons, then greeting, then **the Book**, then **SU's consultation (this design)**, then the AI gates. A message the Book answers never reaches the consultation. The consultation picks up the customer's own problems that the Book leaves (acne, marks, melasma, hair fall and so on).
- **Build base:** the release zip that ships the Book (built on SMS-SWITCH), not SMS-SWITCH itself. Building waits until that zip exists and the weekly usage limit has reset.
- Everything else in this design stands.
