# Bangla, Banglish and Misspelt Product Search Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A customer who types a product name in Bangla script, in Banglish or with spelling mistakes sees the real product on the results page and in the phone sheet's live suggestions, with a per-product "Search words" box and an admin page of logged customer searches.

**Architecture:** Five pure PHP classes under `App\Support\Search` turn text into Latin tokens with Banglish sound keys and match a query against a word index of the catalogue (name, brand, categories, product type, tags, search words); the index is built from the database and cached under the public response cache's version so it rebuilds after any admin write. `ProductService::list` (suggestions) and `ProductService::categoryWiseProducts` (results page) swap their `name LIKE` for the engine's ordered id list through two `Product` scopes. The results page records each unfiltered first-page search in `search_logs`, read by a `products`-gated admin page.

**Tech Stack:** Laravel 11 (PHP 8.4 via Herd), MySQL in production / in-memory SQLite in PHPUnit, Vue 3 + Vuex admin SPA, Spatie permissions, `voku/portable-ascii` (already present, used through `Str::ascii`). No new Composer or npm packages.

**Spec:** `docs/superpowers/specs/2026-10-29-bangla-banglish-search-design.md`

## Global Constraints

- PHP is Herd's: run tests with `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"` (or `tests\Unit\X.php`). Never run `php artisan migrate`, `db:seed` or anything that touches the database from the project directory: `.env` points at the production store. Tests run only while `bootstrap/cache/config.php` is absent.
- No git commits by the builder: the owner commits the whole tree. Scratch files go in `%TEMP%`, never in the project folder.
- Everything must run identically on MySQL and SQLite: no full-text, no `FIELD()`, no JSON SQL; `CASE`, `EXISTS`, `LIKE`, `whereIn` only. No `intl` dependency.
- Admin routes live inside the existing `Route::prefix('admin')` group (which carries `auth:sanctum`, `active`, `staff`, `throttle`, `flush.public`) and their controller declares a `permission:` middleware (`AdminAccessTest::test_every_admin_route_declares_a_permission`).
- Values pinned by the spec: loose tiers only when strict matches cover fewer than **8** products; at most **500** results; tier scores exact **1.0**, prefix **0.9**, translated **0.9**, sound key **0.75**, close distance 1 **0.65** / distance 2 **0.5**, near key **0.5**; LIKE-union bonus **1.0**; the phone sheet asks for **8** suggestions; `limit` accepts **1–50**; `search_terms` up to **1000** characters; log terms **2–120** characters; keep **2,000** log rows; index cache **24 hours**; menu url `customer-searches`, language key `customer_searches`, permission `products`.
- Storefront responses are cached per URL in tests too (`CACHE_STORE=array`): between two identical storefront requests in one test call `\App\Http\Middleware\CachePublicResponse::flush()` (what every admin write does), which also moves the index to a new cache key.
- Tests use `RefreshDatabase`; never run the Site, Company or Currency seeders; one failing request per test (a 4xx/5xx wipes the fixtures).
- Translations go in `resources/js/languages/en.json` only (fallback locale is `en`); add a key only if it is absent.

## Review Focus

1. A long pasted query (hundreds of characters, dozens of words) must answer in milliseconds: the engine reads at most the first 200 characters and 12 words. Test in Task 3 (`SearchText::queryTokens` cap) and Task 4 (search of a 300-word term returns without error).
2. A query of only punctuation or emoji normalises to nothing: the engine returns `null` and the caller keeps today's `LIKE`, so the storefront answers 200 with an empty list, never 500. Test in Task 7.
3. Zero-width joiner / non-joiner (U+200D / U+200C) that phone keyboards insert inside Bangla words must not split or hide a word. Test in Task 3.
4. If the cache store fails while loading the index (full disk, unwritable file store), the search must still answer by building the index uncached. Test in Task 5.
5. A soft-deleted product stays in the cached index until the next admin write; it must never appear, because the SQL still filters deleted rows. Test in Task 7.

---

### Task 1: Bangla script to Latin

**Files:**
- Create: `app/Support/Search/BanglaTransliterator.php`
- Test: `tests/Unit/BanglaTransliteratorTest.php`

**Interfaces:**
- Produces: `BanglaTransliterator::toLatin(string $text): string` — every Bangla character replaced by lowercase Latin letters per the spec's table; every other character passes through unchanged; the hasanta `্` is dropped; the ba-phala `্ব` is silent (dropped with its hasanta); chandrabindu `ঁ` is dropped; both spellings of য়/ড়/ঢ় (one code point U+09DF/U+09DC/U+09DD, or base letter + nukta U+09BC) give the same output; Bangla digits ০–৯ become 0–9; the danda `।` becomes a space.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit;

use App\Support\Search\BanglaTransliterator;
use PHPUnit\Framework\TestCase;

class BanglaTransliteratorTest extends TestCase
{
    public function test_words_customers_type_become_their_banglish_spelling(): void
    {
        $cases = [
            'ক্রিম'       => 'krim',
            'নিভিয়া'      => 'nibhiya',
            'শ্যাম্পু'     => 'shyampu',
            'ফেস ওয়াশ'    => 'phes oyash',
            'সানস্ক্রিন'   => 'sanskrin',
            'ভ্যাসলিন'     => 'bhyaslin',
            'কন্ডিশনার'    => 'kndishnar',
            'চুলের তেল'    => 'chuler tel',
            'সাবান'       => 'saban',
            'লিপস্টিক'     => 'lipstik',
            'ত্বক'        => 'tk',
            'গার্নিয়ার'    => 'garniyar',
        ];

        foreach ($cases as $bangla => $latin) {
            $this->assertSame($latin, BanglaTransliterator::toLatin($bangla), $bangla);
        }
    }

    public function test_both_spellings_of_nukta_letters_agree(): void
    {
        $this->assertSame(BanglaTransliterator::toLatin("\u{09DF}"), BanglaTransliterator::toLatin("\u{09AF}\u{09BC}"));
        $this->assertSame(BanglaTransliterator::toLatin("\u{09DC}"), BanglaTransliterator::toLatin("\u{09A1}\u{09BC}"));
        $this->assertSame('y', BanglaTransliterator::toLatin("\u{09DF}"));
        $this->assertSame('r', BanglaTransliterator::toLatin("\u{09DC}"));
    }

    public function test_digits_punctuation_and_non_bangla_text_pass_through(): void
    {
        $this->assertSame('250 ml', BanglaTransliterator::toLatin('২৫০ ml'));
        $this->assertSame('krim  nivea', BanglaTransliterator::toLatin('ক্রিম। nivea'));
        $this->assertSame('Nivea Soft Cream 100ml', BanglaTransliterator::toLatin('Nivea Soft Cream 100ml'));
        $this->assertSame('', BanglaTransliterator::toLatin(''));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\BanglaTransliteratorTest.php"`
Expected: FAIL with "Class App\Support\Search\BanglaTransliterator not found".

- [ ] **Step 3: Implement `BanglaTransliterator::toLatin(string $text): string`**

A `final class` with one `private const MAP` (code point string → Latin) covering: consonants ক k, খ kh, গ g, ঘ gh, ঙ ng, চ ch, ছ chh, জ j, ঝ jh, ঞ n, ট t, ঠ th, ড d, ঢ dh, ণ n, ত t, থ th, দ d, ধ dh, ন n, প p, ফ ph, ব b, ভ bh, ম m, য j, র r, ল l, শ sh, ষ sh, স s, হ h, ড় r, ঢ় rh, য় y, ৎ t, ং ng, ঃ h; independent vowels অ o, আ a, ই i, ঈ i, উ u, ঊ u, ঋ ri, এ e, ঐ oi, ও o, ঔ ou; vowel signs া a, ি i, ী i, ু u, ূ u, ৃ ri, ে e, ৈ oi, ো o, ৌ ou; digits; `।` → space; `ঁ`, `্` → empty. Before mapping, replace the two-code-point nukta forms (`য` + U+09BC, `ড` + U+09BC, `ঢ` + U+09BC) with their single code points and delete `্ব` (hasanta followed by ব). Walk the string with `preg_split('//u', ...)` or `mb_str_split`, mapping each character, leaving unknown characters as they are.

- [ ] **Step 4: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\BanglaTransliteratorTest.php"`
Expected: PASS (3 tests).

---

### Task 2: The Banglish sound key

**Files:**
- Create: `app/Support/Search/SoundKey.php`
- Test: `tests/Unit/SoundKeyTest.php`

**Interfaces:**
- Produces: `SoundKey::of(string $token): string` — the key of one lowercase ASCII token; `''` when the token contains no letter (digits only) or is empty.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit;

use App\Support\Search\SoundKey;
use PHPUnit\Framework\TestCase;

class SoundKeyTest extends TestCase
{
    public function test_spellings_of_one_sound_share_a_key(): void
    {
        $groups = [
            'smp'    => ['shampoo', 'sampu', 'shampu', 'champu', 'shyampu', 'sempu'],
            'krm'    => ['cream', 'crim', 'krim', 'kream'],
            'fs'     => ['face', 'fes', 'fesh', 'phes'],
            'as'     => ['wash', 'wos', 'oyash', 'oash'],
            'snskrn' => ['sunscreen', 'sanskrin', 'sanscreen', 'sunscren'],
            'lsn'    => ['lotion', 'loson', 'losion', 'loshon'],
            'nb'     => ['nivea', 'nivia', 'nibhiya', 'nibia'],
            'bsln'   => ['vaseline', 'vaselin', 'baslin', 'bhyaslin'],
            'kndsnr' => ['conditioner', 'kondisonar', 'kondishonar'],
            'srm'    => ['serum', 'siram', 'cerum'],
            'grnr'   => ['garnier', 'garniar', 'garniyar'],
            'lpstk'  => ['lipstick', 'lipstik'],
            'db'     => ['dove', 'dov', 'dabh'],
            'jl'     => ['gel', 'jel'],
            'srb'    => ['cerave', 'serave', 'serabe'],
            'pdr'    => ['powder', 'paudar'],
            'lrl'    => ['loreal', 'lorel', 'loriyal'],
        ];

        foreach ($groups as $key => $tokens) {
            foreach ($tokens as $token) {
                $this->assertSame($key, SoundKey::of($token), $token);
            }
        }
    }

    public function test_the_rules_in_order(): void
    {
        $this->assertSame('mstrjr', SoundKey::of('moisturizer'));
        $this->assertSame('msrjr', SoundKey::of('moscharizer'));
        $this->assertSame('pnds', SoundKey::of('ponds'));
        $this->assertSame('pns', SoundKey::of('pons'));
        $this->assertSame('hr', SoundKey::of('hair'), 'an initial h is kept');
        $this->assertSame('jnsns', SoundKey::of('johnsons'), 'h after a vowel is dropped');
        $this->assertSame('al', SoundKey::of('oil'), 'an initial vowel becomes a');
        $this->assertSame('al', SoundKey::of('aloe'));
        $this->assertSame('ardl', SoundKey::of('yardley'), 'an initial y becomes a');
        $this->assertSame('ardl', SoundKey::of('iyardli'));
        $this->assertSame('sbn', SoundKey::of('shaban'));
        $this->assertSame('sbn', SoundKey::of('saban'));
        $this->assertSame('sl', SoundKey::of('chul'));
        $this->assertSame('tk', SoundKey::of('twok'));
    }

    public function test_tokens_without_letters_have_no_key(): void
    {
        $this->assertSame('', SoundKey::of('250'));
        $this->assertSame('', SoundKey::of(''));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\SoundKeyTest.php"`
Expected: FAIL with "Class App\Support\Search\SoundKey not found".

- [ ] **Step 3: Implement `SoundKey::of(string $token): string`**

Exactly the spec's three steps, in this order:
1. Spelling to sound, applied as ordered string replacements on the whole token: `tion`→`shon`, `sion`→`shon`, `ph`→`f`, `sh`→`s`, `ch`→`s`, `th`→`t`, `dh`→`d`, `bh`→`b`, `kh`→`k`, `gh`→`g`, `jh`→`j`, `ck`→`k`, `q`→`k`, `x`→`ks`, `z`→`j`, `v`→`b`; then `g` before `e`/`i` → `j`; then `c` before `e`/`i`/`y` → `s`, any other `c` → `k`.
2. First letter: if it is a vowel, `y` or `w` it becomes `a`; otherwise it is kept.
3. The rest: remove `a e i o u y w h`; join first letter + rest; collapse consecutive repeated letters.
Return `''` if the token has no `[a-z]` character after lowercasing.

- [ ] **Step 4: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\SoundKeyTest.php"`
Expected: PASS (3 tests).

---

### Task 3: Normalising text, fillers and Bangla word translations

**Files:**
- Create: `app/Support/Search/SearchText.php`
- Test: `tests/Unit/SearchTextTest.php`

**Interfaces:**
- Consumes: `BanglaTransliterator::toLatin`, `SoundKey::of`.
- Produces:
  - `SearchText::normalize(string $text): string` — lowercase; zero-width characters (U+200B–U+200D, U+FEFF) removed; Bangla digits to ASCII; Bangla to Latin; apostrophes (`'`, `’`, `‘`) deleted; remaining Latin accents to ASCII via `Str::ascii`; every character outside `[a-z0-9]` to a space; a space inserted between a letter and a digit in either direction; spaces collapsed; trimmed.
  - `SearchText::tokens(string $text): array` — `normalize()` split on spaces, empty strings dropped, fillers kept.
  - `SearchText::queryTokens(string $text): array` — `tokens()` of the first 200 characters, minus `FILLERS`, at most the first 12 tokens.
  - `SearchText::translations(string $token): array` — English words for a Bangla word. Three forms are tried in order: the token, then the token without a trailing `er` (when longer than 4 letters), then without a trailing `r` (when longer than 3). A form matches a listed spelling when they share a sound key AND their Levenshtein distance is at most 2 for a form of 5 or more letters, at most 1 otherwise (the sound key alone collides: `chul`/`chele` and `chokh`/`shushko` share keys). The words of every matching spelling are merged without duplicates; the first form with a match wins; `[]` when nothing matches.
  - `SearchText::FILLERS` = `['er','r','ta','ti','ar','and','the','for','of','price','dam','koto','kinbo','kinte','chai','lagbe','ki','kon']`.
  - `SearchText::TRANSLATIONS` (Banglish spelling → English words): `shaban`→soap, `tel`→oil, `chul`→hair, `mukh`→face, `thot`→lip, `chokh`→eye, `dat`→tooth, `shorir`→body, `tok`→skin, `chele`→men, `baccha`→baby, `bachcha`→baby, `shishu`→baby, `sugondhi`→perfume, `forsha`→fair, whitening, brightening, `phorsa`→fair, whitening, brightening (the transliteration of ফর্সা), `bron`→acne, pimple, `dag`→spot, `rod`→sun, `khushki`→dandruff, `shushko`→dry, `toilakto`→oily, `gosol`→bath, shower.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit;

use App\Support\Search\SearchText;
use PHPUnit\Framework\TestCase;

class SearchTextTest extends TestCase
{
    public function test_normalize_lowercases_transliterates_and_splits_digits_from_letters(): void
    {
        $this->assertSame('nivea soft light moisturizing cream 100 ml', SearchText::normalize('Nivea Soft Light Moisturizing Cream 100ml'));
        $this->assertSame('ponds bright beauty face wash 100 g', SearchText::normalize("Pond's Bright Beauty Face Wash 100g"));
        $this->assertSame('loreal', SearchText::normalize('L’Oréal'));
        $this->assertSame('dot key', SearchText::normalize('Dot & Key'));
        $this->assertSame('dr jart cicapair', SearchText::normalize('Dr.Jart Cicapair'));
        $this->assertSame('spf 50', SearchText::normalize('SPF50'));
        $this->assertSame('250 ml', SearchText::normalize('২৫০ml'));
        $this->assertSame('phes oyash', SearchText::normalize('ফেস ওয়াশ'));
        $this->assertSame('krim', SearchText::normalize("ক্\u{200D}রিম"), 'zero-width joiner removed');
        $this->assertSame('', SearchText::normalize('😀 !!'));
    }

    public function test_query_tokens_drop_fillers_and_cap_the_length(): void
    {
        $this->assertSame(['nivea', 'men', 'face', 'wash'], SearchText::queryTokens('nivea men face wash dam'));
        $this->assertSame(['sunscreen'], SearchText::queryTokens('sunscreen er price koto'));
        $this->assertSame([], SearchText::queryTokens('dam'));
        $this->assertSame(['and'], SearchText::tokens('and'), 'tokens() keeps fillers for the index');
        $this->assertCount(12, SearchText::queryTokens(str_repeat('word ', 40)));
        $this->assertLessThanOrEqual(12, count(SearchText::queryTokens(str_repeat('abcdefghij ', 100))));
    }

    public function test_bangla_product_words_translate_by_sound(): void
    {
        $this->assertSame(['soap'], SearchText::translations('saban'));
        $this->assertSame(['soap'], SearchText::translations('shaban'));
        $this->assertSame(['soap'], SearchText::translations('sabun'));
        $this->assertSame(['oil'], SearchText::translations('tel'));
        $this->assertSame(['hair'], SearchText::translations('chul'));
        $this->assertSame(['hair'], SearchText::translations('chuler'), 'possessive -er stripped');
        $this->assertSame(['face'], SearchText::translations('mukher'));
        $this->assertSame(['skin'], SearchText::translations('tk'));
        $this->assertSame(['fair', 'whitening', 'brightening'], SearchText::translations('phorsa'));
        $this->assertSame(['baby'], SearchText::translations('bachcha'));
        $this->assertSame([], SearchText::translations('toner'), 'an English word is never translated');
        $this->assertSame([], SearchText::translations('250'));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\SearchTextTest.php"`
Expected: FAIL with "Class App\Support\Search\SearchText not found".

- [ ] **Step 3: Implement `SearchText`**

`normalize()` in the order the Interfaces block lists; `Str::ascii()` only after `BanglaTransliterator::toLatin()` (portable-ascii has its own Bengali chart that gives different letters). `translations()` builds, once per process, a static map `sound key → [spelling => words]` from `TRANSLATIONS` via `SoundKey::of`, then for each candidate form in order takes the spellings under the form's key that are within the Levenshtein limit (2 for 5+ letters, else 1) and returns their merged words; the first form with a hit wins.

- [ ] **Step 4: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\SearchTextTest.php"`
Expected: PASS (3 tests).

---

### Task 4: The word index and the matching engine

**Files:**
- Create: `app/Support/Search/ProductSearchIndex.php` (this task: `fromRows` only)
- Create: `app/Support/Search/ProductSearch.php`
- Create: `app/Support/Search/ProductSearchResult.php`
- Create: `app/Enums/SearchMatch.php`
- Test: `tests/Unit/ProductSearchTest.php`

**Interfaces:**
- Consumes: `SearchText::normalize/tokens/queryTokens/translations`, `SoundKey::of`.
- Produces:
  - `interface SearchMatch { const EXACT = 'exact'; const LOOSE = 'loose'; const NONE = 'none'; const ALL = [self::EXACT, self::LOOSE, self::NONE]; }` (same style as `App\Enums\FollowUpGroup`).
  - `ProductSearchIndex::fromRows(iterable $rows): array` — each row `['id' => int, 'name' => string, 'extra' => string[]]` (extra: brand name, category names, product type name, tag names, search words). Returns `['products' => [id => normalisedName], 'words' => [token => int[] ids], 'keys' => [soundKey => string[] tokens], 'lengths' => [int length => string[] tokens]]`. Tokens come from `SearchText::tokens()` of the name and of every extra string; for every string the joined pairs of adjacent tokens (`facewash`, `cerave`, `drjart`, `250ml`) are added as tokens too. Deterministic: id lists ascending, token lists sorted.
  - `final class ProductSearchResult` with `public readonly string $term` (trimmed input), `public readonly string $normalized`, `public readonly array $ids` (closest first, max 500), `public readonly array $ranks` (`id => int` dense rank from 0, equal scores share a rank), `public readonly string $match` (a `SearchMatch` constant), and `public function count(): int`.
  - `ProductSearch::__construct(array $index)`, `ProductSearch::STRICT_LIMIT = 8`, `ProductSearch::MAX_RESULTS = 500`, `ProductSearch::search(string $term): ?ProductSearchResult` — `null` when `SearchText::queryTokens($term)` is empty (the caller keeps today's `LIKE`). A typed or joined token that contains a digit uses the strict tiers only (exact, prefix), never sound key, Levenshtein or near key.

- [ ] **Step 1: Write the failing test**

The fixture is the spec's catalogue plus decoys. Put it in a private method `rows(): array` returning `['id','name','extra']` rows: 1 "Nivea Soft Light Moisturizing Cream 100ml" extra [Nivea, Skin Care, Moisturizer]; 2 "Nivea Men Dark Spot Reduction Face Wash 100g" [Nivea, Skin Care, Face Wash]; 3 "Garnier Men Oil Clear Face Wash 100g" [Garnier, Skin Care, Face Wash]; 4 "CeraVe Hydrating Cleanser 236ml" [CeraVe, Skin Care, Face Wash]; 5 "Pond's Bright Beauty Face Wash 100g" [Pond's, Skin Care, Face Wash]; 6 "Lakme Sun Expert SPF 50 Sunscreen Lotion 50ml" [Lakme, Sunscreen, Sunscreen]; 7 "Dove Intense Repair Shampoo 340ml" [Dove, Hair Care, Shampoo]; 8 "Tresemme Keratin Smooth Conditioner 340ml" [Tresemme, Hair Care, Conditioner]; 9 "Parachute Advansed Coconut Hair Oil 250ml" [Parachute, Hair Care, Hair Oil & Treatment]; 10 "Vaseline Intensive Care Body Lotion 400ml" [Vaseline, Body Care, Body Lotion]; 11 "Dettol Original Soap 125g" [Dettol, Bath & Body]; 12 "Enchanteur Perfumed Body Lotion 250ml (Charming)" [Enchanteur, Body Care, Body Lotion]; 13 "The Ordinary Niacinamide 10% + Zinc 1% Serum 30ml" [The Ordinary, Skin Care, Serum]; 14 "Lakme Absolute Matte Lipstick" [Lakme, Lip Care, Lipstick]; 15 "Dr.Jart Cicapair Tiger Grass Cream" [Dr.Jart, Skin Care, Moisturizer]; 16 "Olay Total Effects Day Cream 50g" [Olay, Skin Care, Moisturizer]; decoys 17 "Mini Travel Kit" [], 18 "Aloe Vera Gel 99%" [], and 19–24 "Fogg Men Body Spray No. 1" … "No. 6" [Fogg] (so "men" has eight exact matches: 2, 3, 19–24).

```php
<?php

namespace Tests\Unit;

use App\Enums\SearchMatch;
use App\Support\Search\ProductSearch;
use App\Support\Search\ProductSearchIndex;
use PHPUnit\Framework\TestCase;

class ProductSearchTest extends TestCase
{
    private function rows(): array { /* the fixture above */ }

    private function search(string $term): ?\App\Support\Search\ProductSearchResult
    {
        return (new ProductSearch(ProductSearchIndex::fromRows($this->rows())))->search($term);
    }

    public function test_the_index_holds_words_pairs_and_keys(): void
    {
        $index = ProductSearchIndex::fromRows($this->rows());

        $this->assertSame([2, 3, 4, 5], $index['words']['face'], "CeraVe's cleanser carries the Face Wash type word");
        $this->assertSame([2, 3, 4, 5], $index['words']['facewash'], 'adjacent words are also indexed joined');
        $this->assertSame([15], $index['words']['drjart']);
        $this->assertSame([1, 15, 16], $index['words']['moisturizer'], 'the product type name counts as a word');
        $this->assertSame([9, 12], $index['words']['250']);
        $this->assertContains('shampoo', $index['keys']['smp']);
        $this->assertSame('nivea soft light moisturizing cream 100 ml', $index['products'][1]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptance')]
    public function test_acceptance_examples(string $typed, array $expectedFirst, string $match): void
    {
        $result = $this->search($typed);

        $this->assertNotNull($result, $typed);
        $this->assertSame($expectedFirst, array_slice($result->ids, 0, count($expectedFirst)), $typed);
        $this->assertSame($match, $result->match, $typed);
    }

    public static function acceptance(): array
    {
        return [
            'banglish brand and type'   => ['nivia crim', [1], SearchMatch::LOOSE],
            'bangla script'             => ['নিভিয়া ক্রিম', [1], SearchMatch::LOOSE],
            'sampu'                     => ['sampu', [7], SearchMatch::LOOSE],
            'shampu'                    => ['shampu', [7], SearchMatch::LOOSE],
            'champu'                    => ['champu', [7], SearchMatch::LOOSE],
            'bangla shampoo'            => ['শ্যাম্পু', [7], SearchMatch::LOOSE],
            'fes wash'                  => ['fes wash', [4, 3, 2, 5], SearchMatch::LOOSE],
            'feswash'                   => ['feswash', [4, 3, 2, 5], SearchMatch::LOOSE],
            'bangla face wash'          => ['ফেস ওয়াশ', [4, 3, 2, 5], SearchMatch::LOOSE],
            'sanskrin'                  => ['sanskrin', [6], SearchMatch::LOOSE],
            'sunscren'                  => ['sunscren', [6], SearchMatch::LOOSE],
            'sun screen'                => ['sun screen', [6], SearchMatch::EXACT],
            'bangla sunscreen'          => ['সানস্ক্রিন', [6], SearchMatch::LOOSE],
            'cera ve'                   => ['cera ve', [4], SearchMatch::EXACT],
            'cerave'                    => ['cerave', [4], SearchMatch::EXACT],
            'serave'                    => ['serave', [4], SearchMatch::LOOSE],
            'pons face wash'            => ['pons face wash', [5], SearchMatch::LOOSE],
            'chuler tel'                => ['chuler tel', [9], SearchMatch::EXACT],
            'bangla hair oil'           => ['চুলের তেল', [9], SearchMatch::EXACT],
            'shaban'                    => ['shaban', [11], SearchMatch::EXACT],
            'bangla soap'               => ['সাবান', [11], SearchMatch::EXACT],
            'vaselin (a prefix: strict)' => ['vaselin', [10], SearchMatch::EXACT],
            'baslin'                    => ['baslin', [10], SearchMatch::LOOSE],
            'bangla vaseline'           => ['ভ্যাসলিন', [10], SearchMatch::LOOSE],
            'kondisonar'                => ['kondisonar', [8], SearchMatch::LOOSE],
            'bangla conditioner'        => ['কন্ডিশনার', [8], SearchMatch::LOOSE],
            'moscharizer'               => ['moscharizer', [15, 1, 16], SearchMatch::LOOSE],
            'lipstik'                   => ['lipstik', [14], SearchMatch::LOOSE],
            'bangla lipstick'           => ['লিপস্টিক', [14], SearchMatch::LOOSE],
            'siram'                     => ['siram', [13], SearchMatch::LOOSE],
            'dr jart'                   => ['dr jart', [15], SearchMatch::EXACT],
            'drjart'                    => ['drjart', [15], SearchMatch::EXACT],
            'filler dropped'            => ['nivea men face wash dam', [2], SearchMatch::EXACT],
            'bangla digits'             => ['২৫০ml', [12, 9], SearchMatch::EXACT],
            'split size'                => ['250 ml', [12, 9], SearchMatch::EXACT],
            'exact name stays first'    => ['Nivea Soft Light Moisturizing Cream', [1], SearchMatch::EXACT],
            'mid-word like hit kept'    => ['ivea', [2, 1], SearchMatch::EXACT],
        ];
    }

    public function test_face_cream_shows_the_creams_by_the_half_the_words_rule(): void
    {
        $ids = $this->search('face cream')->ids;

        foreach ([1, 15, 16] as $cream) {
            $this->assertContains($cream, $ids);
        }
    }

    public function test_a_word_with_eight_exact_matches_takes_no_sound_alikes(): void
    {
        $ids = $this->search('men')->ids;

        $this->assertCount(8, $ids);
        $this->assertNotContains(17, $ids, 'Mini shares the sound key mn but is never shown');
    }

    public function test_a_word_with_few_exact_matches_also_takes_sound_alikes_ranked_below(): void
    {
        $result = $this->search('oil');

        $this->assertSame([3, 9], array_slice($result->ids, 0, 2));
        $this->assertContains(18, $result->ids, 'aloe shares the key al and follows the exact matches');
        $this->assertSame($result->ranks[3], $result->ranks[9]);
        $this->assertGreaterThan($result->ranks[9], $result->ranks[18]);
        $this->assertSame(SearchMatch::EXACT, $result->match);
    }

    public function test_equal_scores_share_a_rank_and_order_by_name(): void
    {
        $result = $this->search('nivea');

        $this->assertSame([2, 1], $result->ids, 'Nivea Men before Nivea Soft, by name');
        $this->assertSame(0, $result->ranks[2]);
        $this->assertSame(0, $result->ranks[1]);
    }

    public function test_nothing_found_and_fillers_only(): void
    {
        $none = $this->search('xqzw');
        $this->assertSame([], $none->ids);
        $this->assertSame(SearchMatch::NONE, $none->match);

        $this->assertNull($this->search('dam'));
        $this->assertNull($this->search('   '));
    }

    public function test_results_are_capped_at_five_hundred_closest_first(): void
    {
        $rows = [];
        for ($i = 1; $i <= 600; $i++) {
            $rows[] = ['id' => $i, 'name' => "Sample Body Milk {$i} 100ml", 'extra' => ['Body Lotion']];
        }
        $rows[] = ['id' => 601, 'name' => 'Lotion', 'extra' => []];
        $rows[] = ['id' => 602, 'name' => 'Enchanteur Body Milk', 'extra' => ['Body Lotion']];

        $result = (new ProductSearch(ProductSearchIndex::fromRows($rows)))->search('lotion');

        $this->assertCount(500, $result->ids);
        $this->assertSame(601, $result->ids[0], 'the only name holding the term carries the LIKE bonus');
        $this->assertGreaterThan($result->ranks[601], $result->ranks[602], 'a type-word match without the term in its name ranks below');
    }

    public function test_a_very_long_query_still_answers(): void
    {
        $result = $this->search(str_repeat('nivea soft cream ', 60));

        $this->assertSame([1], array_slice($result->ids, 0, 1));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\ProductSearchTest.php"`
Expected: FAIL with "Class App\Support\Search\ProductSearchIndex not found".

- [ ] **Step 3: Implement `SearchMatch`, `ProductSearchResult`, `ProductSearchIndex::fromRows` and `ProductSearch::search`**

The algorithm the tests do not determine on their own:

```
search(term):
  term = trim(term); tokens = SearchText::queryTokens(term); if tokens == [] return null
  normalized = SearchText::normalize(mb_substr(term, 0, 200)); n = count(tokens)
  per token i: candidates[i] = best score per product id, plus whether it was strict
    strict  = exact(token) ∪ prefix(token, len ≥ 3) ∪ (exact ∪ prefix of each SearchText::translations(token), only when exact ∪ prefix was empty)
    if distinct ids in strict < STRICT_LIMIT:
      loose = sameKey(token, len ≥ 3, key len ≥ 2) 0.75
            ∪ levenshtein over index tokens whose length is within ±2: distance 1 → 0.65 (token 4–6 letters), distance ≤ 2 → 0.5 (7+ letters)
            ∪ nearKey: keys of length ≥ 5 at levenshtein 1 from the token's key → 0.5
    joined = the same strict/loose matching of token_i . token_{i+1}; a product matched through it gets that score for both i and i+1
  per product: m = tokens matched, S = sum of best scores, strictAll = every matched token strict
  LIKE union: every product whose normalised name contains `normalized` gets m = n, S += 1.0, strict for every token
  selection: products with m == n; if none, those with m == max(m) provided max(m) >= ceil(n / 2); else none
  order by S desc, then normalised name asc; keep MAX_RESULTS; ranks = dense rank of S
  match: NONE if empty; EXACT if every token has a strict match in some returned product; else LOOSE
```

Build the `lengths` bucket in `fromRows` so the Levenshtein pass only visits tokens of a similar length. Keep every class free of Laravel facades except `Str::ascii` inside `SearchText`, so the unit tests stay pure.

- [ ] **Step 4: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Unit\ProductSearchTest.php"`
Expected: PASS (all tests). If an acceptance row fails on an expectation rather than a bug, re-derive it by hand with the spec's rules before touching either; the rules win over the table.

---

### Task 5: Loading the index from the catalogue, caching it, and the Product scopes

**Files:**
- Modify: `app/Support/Search/ProductSearchIndex.php` (add `load`, `rows`, constants)
- Modify: `app/Support/Search/ProductSearch.php` (add `forCatalogue`)
- Modify: `app/Models/Product.php` (two scopes, after `scopePhotosFirst` at ~line 134)
- Test: `tests/Feature/ProductSearchIndexTest.php`

**Interfaces:**
- Consumes: `CachePublicResponse::VERSION_KEY`, `ProductTypes::matchType(string): ?string` and `ProductTypes::type(string $slug): ?array` (`['name' => 'Face Wash', ...]`), `ProductBrand.is_default`, `ProductCategory.parent_id`, `Product::tags()`, the `search_terms` column (Task 9 adds it; until then `rows()` reads it with `$product->search_terms ?? null`, which is null on a missing attribute).
- Produces:
  - `ProductSearchIndex::CACHE_KEY = 'product-search:index'` (one fixed key; the public-cache version is stored inside the value), `ProductSearchIndex::TTL = 86400`.
  - `ProductSearchIndex::rows(): array` — one row per non-deleted product (SoftDeletes default scope), `extra` = brand name unless `is_default`, the category name and each parent's name walking `parent_id` (at most 5 levels), `ProductTypes::type(ProductTypes::matchType($name))['name']` when there is one, every tag name, and `search_terms`.
  - `ProductSearchIndex::load(): array` — reads `Cache::get(CACHE_KEY)`; when the stored `version` equals `(int) Cache::get(CachePublicResponse::VERSION_KEY, 1)` it returns the stored `index`, otherwise it rebuilds with `fromRows(rows())` and `Cache::put(CACHE_KEY, [version, index], TTL)` so every rebuild overwrites the one entry (the final review found the earlier per-version key left a file behind on every admin write on the file store); any `Throwable` from the cache falls back to an uncached build. `rows()` selects `search_terms` only when `Schema::hasColumn` says the column exists, so search keeps answering between the deploy and its migration.
  - `ProductSearch::forCatalogue(): self` — `new self(ProductSearchIndex::load())`.
  - `Product::scopeSearchMatched($query, ProductSearchResult $result)` — `whereIn('products.id', $result->ids)`.
  - `Product::scopeSearchRanked($query, ProductSearchResult $result)` — `orderByRaw(...)` with exactly this text: `CASE WHEN products.id IN (?, ?) THEN 0 WHEN products.id IN (?) THEN 1 ELSE 2 END` (one `WHEN` per rank in ascending order, placeholders joined by `, `, `ELSE` the number of ranks), bindings = the ids of rank 0, then rank 1, …; no order added when `ids` is empty.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductTag;
use App\Support\Search\ProductSearch;
use App\Support\Search\ProductSearchIndex;
use App\Support\Search\ProductSearchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchIndexTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    public function test_rows_carry_brand_category_chain_type_tags_and_search_words(): void
    {
        $parent  = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $child   = ProductCategory::create(['name' => 'Cleansers', 'slug' => 'cleansers', 'status' => Status::ACTIVE, 'parent_id' => $parent->id]);
        $brand   = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $noBrand = ProductBrand::create(['name' => 'No Brand', 'slug' => 'no-brand', 'status' => Status::ACTIVE, 'is_default' => true]);

        $cerave = $this->product('CeraVe Hydrating Cleanser 236ml', ['product_brand_id' => $brand->id, 'product_category_id' => $child->id]);
        ProductTag::create(['product_id' => $cerave->id, 'name' => 'gentle']);
        $plain = $this->product('Plain Cream', ['product_brand_id' => $noBrand->id]);

        $rows = collect(ProductSearchIndex::rows())->keyBy('id');

        $this->assertSame(['CeraVe', 'Cleansers', 'Skin Care', 'Face Wash', 'gentle'], array_values(array_filter($rows[$cerave->id]['extra'])));
        $this->assertNotContains('No Brand', $rows[$plain->id]['extra']);
    }

    public function test_the_index_is_cached_until_an_admin_write_bumps_the_version(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $first = ProductSearch::forCatalogue()->search('sampu');
        $this->assertCount(1, $first->ids);

        $new = $this->product('Pantene Shampoo 300ml');
        $this->assertCount(1, ProductSearch::forCatalogue()->search('sampu')->ids, 'still the cached index');

        CachePublicResponse::flush();

        $this->assertEqualsCanonicalizing([$first->ids[0], $new->id], ProductSearch::forCatalogue()->search('sampu')->ids);
    }

    public function test_a_soft_deleted_product_leaves_the_rows(): void
    {
        $gone = $this->product('Dove Shampoo');
        $gone->delete();

        $this->assertSame([], array_column(ProductSearchIndex::rows(), 'id'));
    }

    public function test_a_failing_cache_store_does_not_fail_the_search(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        Cache::shouldReceive('get')->andReturn(1);
        Cache::shouldReceive('remember')->andThrow(new \RuntimeException('disk full'));

        $this->assertCount(1, ProductSearch::forCatalogue()->search('sampu')->ids);
    }

    public function test_the_scopes_filter_and_rank_without_database_specific_sql(): void
    {
        $result = new ProductSearchResult('x', 'x', [5, 9, 2], [5 => 0, 9 => 0, 2 => 1], 'exact');

        $sql = Product::query()->searchMatched($result)->searchRanked($result)->photosFirst()->toSql();

        $this->assertStringContainsString('"products"."id" in (?, ?, ?)', str_replace('`', '"', $sql));
        $this->assertMatchesRegularExpression('/CASE WHEN products\.id IN \(\?, \?\) THEN 0 WHEN products\.id IN \(\?\) THEN 1 ELSE 2 END.*CASE WHEN EXISTS/s', $sql, 'rank order comes before the photo order');
        $this->assertSame([5, 9, 2, 5, 9, 2], array_slice(Product::query()->searchMatched($result)->searchRanked($result)->getBindings(), 0, 6));

        $empty = new ProductSearchResult('x', 'x', [], [], 'none');
        $this->assertStringNotContainsString('CASE', Product::query()->searchRanked($empty)->toSql());
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchIndexTest.php"`
Expected: FAIL with "Call to undefined method ProductSearchIndex::rows()" (or the scope missing).

- [ ] **Step 3: Implement `rows()`, `load()`, `forCatalogue()` and the two scopes**

`rows()` loads `ProductCategory` (`id`, `name`, `parent_id`) once into a map for the parent walk and eager-loads `brand` and `tags`. Build the `CASE` with one `products.id IN (?, …)` clause per rank, bindings in rank order.

- [ ] **Step 4: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchIndexTest.php"`
Expected: PASS (5 tests).

---

### Task 6: Live suggestions through the engine

**Files:**
- Modify: `app/Services/ProductService.php:59-87` (`list`)
- Modify: `app/Http/Requests/PaginateRequest.php:36-39` (add `limit`)
- Modify: `resources/js/components/layouts/frontend/FrontendNavBarComponent.vue:838`
- Test: `tests/Feature/ProductSearchSuggestionsTest.php`

**Interfaces:**
- Consumes: `ProductSearch::forCatalogue()->search()`, `Product::searchMatched/searchRanked/photosFirst`.
- Produces: `GET /api/frontend/product?name=…&limit=8` — when the request is for the storefront (`$storefrontOnly`) and `name` is filled and the engine returns a result, the `name` key is removed from the filters, `searchMatched()->searchRanked()->photosFirst()` is applied before the existing `orderBy`, and when `paginate` is 0 and `limit` is given the query is `limit()`ed. When the engine returns `null` (fillers only) today's `LIKE` runs unchanged. Admin and POS calls are untouched. `PaginateRequest` gains `'limit' => ['nullable', 'integer', 'min:1', 'max:50']`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function names(string $query): array
    {
        return array_column($this->getJson('/api/frontend/product?paginate=0&' . $query)->assertOk()->json('data'), 'name');
    }

    public function test_a_banglish_spelling_finds_the_product(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $this->product('Nivea Soft Cream 100ml');

        $this->assertSame(['Dove Intense Repair Shampoo 340ml'], $this->names('name=sampu'));
        CachePublicResponse::flush();
        $this->assertSame(['Dove Intense Repair Shampoo 340ml'], $this->names('name=' . urlencode('শ্যাম্পু')));
    }

    public function test_closest_first_and_the_limit(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $this->product('Dov Men Deo Spray');
        for ($i = 1; $i <= 10; $i++) {
            $this->product("Dove Beauty Bar {$i}");
        }

        $names = $this->names('name=dove');
        $this->assertCount(11, $names);
        $this->assertNotContains('Dov Men Deo Spray', $names, 'eleven exact matches: no sound-alikes');

        CachePublicResponse::flush();
        $this->assertCount(8, $this->names('name=dove&limit=8'));

        CachePublicResponse::flush();
        $this->getJson('/api/frontend/product?paginate=0&name=dove&limit=51')->assertStatus(422);
    }

    public function test_pos_only_products_stay_hidden_and_fillers_fall_back_to_like(): void
    {
        $this->product('Dove Shampoo Till Only', ['pos_only' => Ask::YES]);
        $this->product('Dove Shampoo Public');
        $this->product('Madam Rose Soap');

        $this->assertSame(['Dove Shampoo Public'], $this->names('name=shampu'));
        CachePublicResponse::flush();
        $this->assertSame(['Madam Rose Soap'], $this->names('name=dam'), 'fillers only: today\'s LIKE on the raw term');
    }

    public function test_the_admin_list_keeps_its_exact_filter(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');

        $request = \App\Http\Requests\PaginateRequest::create('/api/admin/product', 'GET', ['paginate' => 0, 'name' => 'sampu']);
        $request->setContainer(app())->validateResolved();

        $this->assertCount(0, app(\App\Services\ProductService::class)->list($request));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchSuggestionsTest.php"`
Expected: FAIL — `sampu` returns nothing.

- [ ] **Step 3: Change `ProductService::list`, `PaginateRequest`, and the nav bar**

In `list()`: before the query, `$search = $storefrontOnly && filled($requests['name'] ?? null) ? ProductSearch::forCatalogue()->search((string) $requests['name']) : null; if ($search) unset($requests['name']);` then `->when($search, fn ($q) => $q->searchMatched($search)->searchRanked($search)->photosFirst())` ahead of `->orderBy($orderColumn, $orderType)`, and `->when($search && $method === 'get' && (int) $request->get('limit') > 0, fn ($q) => $q->limit((int) $request->get('limit')))`. In the nav bar's `searchElement`, change `appService.requestHandler({ name: query })` to `appService.requestHandler({ name: query, limit: 8 })`.

- [ ] **Step 4: Run the test and the neighbours to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchSuggestionsTest.php tests\Feature\PosOnlyProductTest.php tests\Feature\PublicResponseCacheTest.php tests\Feature\AdminListAllRowsTest.php"`
Expected: PASS.

---

### Task 7: The results page through the engine

**Files:**
- Modify: `app/Services/ProductService.php:650-820` (`categoryWiseProducts`)
- Test: `tests/Feature/ProductSearchResultsTest.php`

**Interfaces:**
- Consumes: the engine and scopes from Tasks 4–5.
- Produces: `POST /api/frontend/product/category-wise-products` with `name` — `$search = ProductSearch::forCatalogue()->search($name)` when `name` is filled; when non-null, `'name'` is removed from `$customProductFilter` and both the facet query (`$productCategory`) and the paginated query get `->searchMatched($search)`; the paginated query gets `->searchRanked($search)` immediately before the existing `->when(blank(sort_by), photosFirst())`, only when `sort_by` is blank. Also exposes `private function unfilteredSearch(Request $request): bool` (true when `category`, `brand_slug`, `type`, `concern` are blank, `brand` and `variation` are blank or `'[]'`, `!($request->max_price > 0)`, and `(int) $request->post('page', 1) <= 1`) for Task 8.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchResultsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product { /* as in Task 6 */ }

    private function results(array $body): array
    {
        return $this->postJson('/api/frontend/product/category-wise-products', $body + ['paginate' => 1, 'per_page' => 30])->assertOk()->json('data');
    }

    private function names(array $body): array
    {
        return array_column($this->results($body)['products'], 'name');
    }

    public function test_bangla_banglish_and_typos_reach_the_results_page(): void
    {
        $nivea = ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $this->product('Nivea Soft Light Moisturizing Cream 100ml', ['product_brand_id' => $nivea->id]);
        $this->product('Nivea Men Dark Spot Reduction Face Wash 100g', ['product_brand_id' => $nivea->id]);
        $this->product('Garnier Men Oil Clear Face Wash 100g');
        $this->product('Parachute Advansed Coconut Hair Oil 250ml');
        $this->product('Enchanteur Perfumed Body Lotion 250ml (Charming)');

        $this->assertSame(['Nivea Soft Light Moisturizing Cream 100ml'], $this->names(['name' => 'nivia crim']));
        CachePublicResponse::flush();
        $this->assertSame(['Garnier Men Oil Clear Face Wash 100g', 'Nivea Men Dark Spot Reduction Face Wash 100g'], $this->names(['name' => 'ফেস ওয়াশ']));
        CachePublicResponse::flush();
        $this->assertSame(['Parachute Advansed Coconut Hair Oil 250ml'], $this->names(['name' => 'chuler tel']));
        CachePublicResponse::flush();
        $this->assertSame(['Enchanteur Perfumed Body Lotion 250ml (Charming)', 'Parachute Advansed Coconut Hair Oil 250ml'], $this->names(['name' => '২৫০ml']));
        CachePublicResponse::flush();
        $this->assertSame(['Nivea Men Dark Spot Reduction Face Wash 100g', 'Nivea Soft Light Moisturizing Cream 100ml'], $this->names(['name' => 'ivea']), 'today\'s mid-word hits are kept; both share a rank, so name order decides');
    }

    public function test_facets_and_count_come_from_the_matched_set(): void
    {
        $nivea = ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $dove  = ProductBrand::create(['name' => 'Dove', 'slug' => 'dove', 'status' => Status::ACTIVE]);
        $this->product('Nivea Soft Cream 100ml', ['product_brand_id' => $nivea->id]);
        $this->product('Dove Shampoo', ['product_brand_id' => $dove->id]);

        $data = $this->results(['name' => 'crim']);

        $this->assertSame(['Nivea'], array_column($data['brands'], 'name'));
        $this->assertSame(1, $data['total']);
    }

    public function test_a_chosen_sort_wins_within_the_matched_set(): void
    {
        $this->product('Nivea Soft Cream 100ml', ['selling_price' => 300, 'variation_price' => 300]);
        $this->product('Olay Day Cream 50g', ['selling_price' => 900, 'variation_price' => 900]);
        $this->product('Dove Shampoo');

        $this->assertSame(['Olay Day Cream 50g', 'Nivea Soft Cream 100ml'], $this->names(['name' => 'krim', 'sort_by' => 'price_high_to_low']));
    }

    public function test_a_photo_breaks_ties_but_never_beats_a_closer_match(): void
    {
        $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-search-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($temp . '/app/public');
        $this->app->useStoragePath($temp);
        Storage::fake('public');
        config(['media-library.image_driver' => 'gd', 'media-library.image_optimizers' => []]);

        $plain   = $this->product('Nivea Men Face Wash 100g');
        $photo   = $this->product('Nivea Soft Cream 100ml');
        $exact   = $this->product('Nivia Decoy Lotion');
        $photo->addMedia(UploadedFile::fake()->image('cream.jpg', 300, 300))->toMediaCollection('product');

        $this->assertSame(['Nivea Soft Cream 100ml', 'Nivea Men Face Wash 100g', 'Nivia Decoy Lotion'], $this->names(['name' => 'nivea']), 'equal scores: the photographed one first; two exact matches are under the limit of eight, so the sound-alike decoy follows at the next rank');
        CachePublicResponse::flush();
        $this->assertSame('Nivia Decoy Lotion', $this->names(['name' => 'nivia'])[0], 'an exact match without a photo still leads');
    }

    public function test_a_soft_deleted_product_never_shows_even_from_a_stale_index(): void
    {
        $this->product('Dove Shampoo');
        $gone = $this->product('Dove Shampoo Gone');
        $this->assertCount(2, $this->names(['name' => 'sampu']));

        $gone->delete();                       // no admin write: the cached index still lists it

        // per_page 31 is a different request body, so a response-cache miss,
        // while the index is still the cached one that names the deleted row.
        $this->assertSame(['Dove Shampoo'], $this->names(['name' => 'sampu', 'per_page' => 31]));
    }

    public function test_emoji_only_and_filler_only_terms_answer_like_today(): void
    {
        $this->product('Madam Rose Soap');

        $this->assertSame([], $this->names(['name' => '😀 !!']));
        $this->assertSame(['Madam Rose Soap'], $this->names(['name' => 'dam']));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchResultsTest.php"`
Expected: FAIL — `nivia crim` returns nothing.

- [ ] **Step 3: Change `categoryWiseProducts`**

Compute `$search` once at the top; `array_diff` `'name'` out of `$customProductFilter` when `$search` is non-null; add the scopes as the Interfaces block says. Add `unfilteredSearch()` now (unused until Task 8).

- [ ] **Step 4: Run the test and the neighbours to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchResultsTest.php tests\Feature\CollectionSeoTest.php tests\Feature\BrandPageTest.php tests\Feature\PublicResponseCacheTest.php"`
Expected: PASS.

---

### Task 8: The search log: table, service, recording, pruning

**Files:**
- Create: `database/migrations/2026_10_29_000002_create_search_logs_table.php`
- Create: `app/Models/SearchLog.php`
- Create: `app/Services/SearchLogService.php`
- Create: `app/Console/Commands/PruneSearchLog.php`
- Modify: `app/Services/ProductService.php` (`categoryWiseProducts`, after `->paginate($perPage)`)
- Modify: `routes/console.php:35` (add after `indexnow:submit`)
- Modify: `app/Support/ScheduleFallback.php:61-71` (`tasks()`)
- Test: `tests/Feature/SearchLogTest.php`

**Interfaces:**
- Consumes: `ProductSearchResult` (`term`, `normalized`, `match`), `SearchMatch`, `ProductService::unfilteredSearch()`.
- Produces:
  - Table `search_logs`: `id`; `term` string(120); `normalized` string(120) unique; `searches` unsignedInteger default 1; `results` unsignedInteger default 0; `match` string(10) default `'none'`; `last_searched_at` timestamp nullable; timestamps.
  - `SearchLog` model: `$fillable = ['term','normalized','searches','results','match','last_searched_at']`, casts `searches`/`results` integer, `last_searched_at` datetime.
  - `SearchLogService::MAX_ROWS = 2000`; `record(ProductSearchResult $result, int $results): void` — trims the term; skips when its `mb_strlen` is under 2; stores `mb_substr(trim($result->term), 0, 120)` and `mb_substr($result->normalized, 0, 120)`; upserts by `normalized` (`searches + 1`, `results`, `match`, `last_searched_at = now()`); after inserting a new row, when `SearchLog::count() > MAX_ROWS + 200` calls `prune()`; every `\Throwable` is caught and logged with `Log::warning`, never rethrown. `prune(int $keep = self::MAX_ROWS): int` — deletes all rows except the `$keep` newest by `last_searched_at` (then `id`), returns the number deleted. `list(SearchLogListRequest $request)` is added in Task 10.
  - Command `search-log:prune {--keep=2000}` → `SearchLogService::prune((int) $this->option('keep'))`, prints the count, exit 0.
  - `routes/console.php`: `Schedule::command('search-log:prune')->dailyAt('02:30')->withoutOverlapping();` `ScheduleFallback::tasks()`: `'search-log-prune' => [86400, fn () => Artisan::call('search-log:prune')]`.
  - In `categoryWiseProducts`, after `$products` is built: `if ($search && $this->unfilteredSearch($request)) { app(SearchLogService::class)->record($search, $products->total()); }`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Enums\SearchMatch;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\SearchLog;
use App\Services\SearchLogService;
use App\Support\Search\ProductSearchResult;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SearchLogTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, array $attributes = []): Product { /* as in Task 6 */ }

    private function search(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/frontend/product/category-wise-products', $body + ['paginate' => 1, 'per_page' => 30])->assertOk();
    }

    public function test_a_results_page_search_is_recorded_with_how_it_was_matched(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');

        $this->search(['name' => 'sampu']);
        $this->search(['name' => 'xqzw']);
        CachePublicResponse::flush();
        $this->search(['name' => 'Dove Intense Repair Shampoo']);

        $this->assertSame(
            ['dove intense repair shampoo' => 'exact', 'sampu' => 'loose', 'xqzw' => 'none'],
            SearchLog::query()->orderBy('normalized')->pluck('match', 'normalized')->all()
        );
        $this->assertSame(1, SearchLog::where('normalized', 'sampu')->value('results'));
    }

    public function test_repeats_increment_one_row(): void
    {
        $this->product('Dove Shampoo');
        $service = app(SearchLogService::class);
        $result  = new ProductSearchResult('Sampu ', 'sampu', [1], [1 => 0], SearchMatch::LOOSE);

        $service->record($result, 1);
        $service->record($result, 2);

        $row = SearchLog::sole();
        $this->assertSame(2, $row->searches);
        $this->assertSame(2, $row->results);
        $this->assertSame('Sampu', $row->term);
        $this->assertNotNull($row->last_searched_at);
    }

    public function test_only_unfiltered_first_pages_of_the_results_page_are_logged(): void
    {
        $this->product('Dove Shampoo');

        $this->search(['name' => 'sampu', 'page' => 2]);
        $this->search(['name' => 'sampu', 'brand' => json_encode([1])]);
        $this->search(['name' => 'sampu', 'min_price' => 0, 'max_price' => 500]);
        $this->getJson('/api/frontend/product?paginate=0&name=sampu&limit=8')->assertOk();

        $this->assertSame(0, SearchLog::count());
    }

    public function test_short_terms_are_skipped_and_long_terms_are_cut(): void
    {
        $service = app(SearchLogService::class);

        $service->record(new ProductSearchResult('a', 'a', [], [], SearchMatch::NONE), 0);
        $service->record(new ProductSearchResult(str_repeat('b', 150), str_repeat('b', 150), [], [], SearchMatch::NONE), 0);

        $this->assertSame(1, SearchLog::count());
        $this->assertSame(120, mb_strlen(SearchLog::sole()->term));
    }

    public function test_a_broken_log_table_never_fails_the_search(): void
    {
        $this->product('Dove Shampoo');
        Schema::drop('search_logs');

        $this->search(['name' => 'sampu'])->assertJsonCount(1, 'data.products');
    }

    public function test_prune_keeps_the_newest_two_thousand(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2050; $i++) {
            $rows[] = ['term' => "t{$i}", 'normalized' => "t{$i}", 'searches' => 1, 'results' => 0, 'match' => 'none',
                'last_searched_at' => now()->subMinutes(3000 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('search_logs')->insert($chunk);
        }

        $this->artisan('search-log:prune')->expectsOutputToContain('50')->assertSuccessful();

        $this->assertSame(2000, SearchLog::count());
        $this->assertFalse(SearchLog::where('normalized', 't1')->exists(), 'the oldest went');
        $this->assertTrue(SearchLog::where('normalized', 't2050')->exists());
    }

    public function test_a_new_term_past_the_inline_cap_prunes(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2201; $i++) {
            $rows[] = ['term' => "t{$i}", 'normalized' => "t{$i}", 'searches' => 1, 'results' => 0, 'match' => 'none',
                'last_searched_at' => now()->subMinutes(3000 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('search_logs')->insert($chunk);
        }

        app(SearchLogService::class)->record(new ProductSearchResult('new one', 'new one', [], [], SearchMatch::NONE), 0);

        $this->assertSame(2000, SearchLog::count());
        $this->assertTrue(SearchLog::where('normalized', 'new one')->exists());
    }

    public function test_the_prune_is_scheduled_and_in_the_fallback(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($commands->contains(fn ($c) => str_contains($c, 'search-log:prune')));
        $this->assertArrayHasKey('search-log-prune', \App\Support\ScheduleFallback::tasks());
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SearchLogTest.php"`
Expected: FAIL with "no such table: search_logs".

- [ ] **Step 3: Implement the migration, model, service, command, schedule entries and the hook**

The upsert: `SearchLog::where('normalized', $normalized)->first()` then update, else create (two statements inside the try; a unique-violation race on MySQL is caught by the same try and logged). The command's output line is `"Deleted {$n} search log rows."`.

- [ ] **Step 4: Run the test and the neighbours to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SearchLogTest.php tests\Feature\ScheduleFallbackTest.php tests\Feature\ProductSearchResultsTest.php"`
Expected: PASS.

---

### Task 9: The admin "Search words" box

**Files:**
- Create: `database/migrations/2026_10_29_000001_add_search_terms_to_products_table.php`
- Modify: `app/Http/Requests/ProductRequest.php:79` (after `tags`)
- Modify: `app/Models/Product.php:26-59` (`$fillable`)
- Modify: `app/Http/Resources/ProductAdminResource.php:44` (after `product_tags`; the list rows the edit form fills from)
- Modify: `app/Http/Resources/ProductDetailsAdminResource.php` (the admin `show` response; same field)
- Modify: `app/Support/Search/ProductSearchIndex.php` (`rows()` reads the real column)
- Modify: `resources/js/components/admin/products/ProductCreateComponent.vue:311` (after the tags block), `:544` and `:608` (form resets)
- Modify: `resources/js/components/admin/products/ProductListComponent.vue:351` (form) and `:486` (edit fill)
- Modify: `resources/js/languages/en.json` (`label.search_words`, `message.search_words_hint`)
- Test: `tests/Feature/ProductSearchTermsTest.php`

**Interfaces:**
- Produces: nullable `text` column `products.search_terms` (guarded by `Schema::hasColumn`); rule `'search_terms' => ['nullable', 'string', 'max:1000']`; `'search_terms'` in `$fillable`; `"search_terms" => $this->search_terms ?? ''` in both `ProductAdminResource` and `ProductDetailsAdminResource`; a `<textarea id="search_terms" rows="2" class="db-field-control" v-model="props.form.search_terms">` under the Tags block with label `$t('label.search_words')` and the hover hint `$t('message.search_words_hint')` in the same markup pattern as Tags, `search_terms: ""` in every form object, `this.props.form.search_terms = product.search_terms ?? ""` in `edit()`. Labels: `label.search_words: "Search words"`, `message.search_words_hint: "Other names customers type for this product: Bangla, Banglish or short names. Separate them with commas."`.

- [ ] **Step 1: Write the failing test**

Model the admin setup on `ProductSaveValidationTest` (copy its `setUp`, `product()`/`validForm` helpers and the temporary storage path; it posts `tags => '[]'` and a full valid form).

```php
public function test_search_words_save_and_come_back_in_the_admin_resource(): void
{
    $id = $this->postJson('/api/admin/product', array_replace($this->validForm, ['name' => 'Nivea Soft Cream 100ml', 'search_terms' => 'নিভিয়া সফট, nibhiya krim']))
        ->assertSuccessful()->json('data.id');

    $this->assertSame('নিভিয়া সফট, nibhiya krim', Product::find($id)->search_terms);
    $this->assertSame('নিভিয়া সফট, nibhiya krim', $this->getJson('/api/admin/product/show/' . $id)->assertOk()->json('data.search_terms'));
    $this->assertSame('নিভিয়া সফট, nibhiya krim', $this->getJson('/api/admin/product?paginate=1&per_page=10')->assertOk()->json('data.0.search_terms'), 'the list row the edit form fills from');
}

public function test_search_words_are_limited_to_a_thousand_characters(): void
{
    $this->postJson('/api/admin/product', array_replace($this->validForm, ['search_terms' => str_repeat('x', 1001)]))
        ->assertStatus(422)->assertJsonValidationErrors('search_terms');
}

public function test_a_product_saved_through_the_admin_api_is_found_at_once_by_its_search_words(): void
{
    $this->postJson('/api/frontend/product/category-wise-products', ['name' => 'nivia soft', 'paginate' => 1, 'per_page' => 30])->assertOk()->assertJsonCount(0, 'data.products');

    $this->postJson('/api/admin/product', array_replace($this->validForm, ['name' => 'Enchanteur Perfumed Body Lotion 250ml', 'search_terms' => 'নিভিয়া সফট']))->assertSuccessful();

    // Neither word is in the name: only the Search words (transliterated) can explain the hit.
    $this->assertSame(['Enchanteur Perfumed Body Lotion 250ml'], array_column(
        $this->postJson('/api/frontend/product/category-wise-products', ['name' => 'nivia soft', 'paginate' => 1, 'per_page' => 30])->assertOk()->json('data.products'), 'name'
    ));
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchTermsTest.php"`
Expected: FAIL — `search_terms` is null after saving.

- [ ] **Step 3: Implement the migration, rule, fillable, resource, index column and the Vue form**

`ProductService::store/update` already persist `$request->validated()`, so the rule plus `$fillable` is the whole backend. In `rows()` select `search_terms` explicitly now that the column exists.

- [ ] **Step 4: Run the test and the neighbours to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ProductSearchTermsTest.php tests\Feature\ProductSaveValidationTest.php tests\Feature\ProductSearchIndexTest.php"`
Expected: PASS.

---

### Task 10: The admin search-log API

**Files:**
- Create: `app/Http/Controllers/Admin/SearchLogController.php`
- Create: `app/Http/Requests/SearchLogListRequest.php`
- Create: `app/Http/Resources/SearchLogResource.php`
- Modify: `app/Services/SearchLogService.php` (add `list`, `destroy`)
- Modify: `routes/api.php:677` (after the `customer-follow-up` group)
- Test: `tests/Feature/SearchLogAdminTest.php`

**Interfaces:**
- Produces:
  - `SearchLogListRequest extends PaginateRequest` with `'guessed' => ['nullable', 'boolean']`.
  - `SearchLogService::list(SearchLogListRequest $request)` — `paginate($request->per_page ?: 10)`, `where match in [loose, none]` when `guessed` is truthy, ordered `searches desc, last_searched_at desc`. `SearchLogService::destroy(SearchLog $log): void`.
  - `SearchLogResource`: `id`, `term`, `searches`, `results`, `match`, `last_searched_at` (`AppLibrary::datetime`).
  - `SearchLogController extends AdminController implements HasMiddleware` with `new Middleware('permission:products')`; `index(SearchLogListRequest)` → `SearchLogResource::collection(...)`; `destroy(SearchLog $searchLog)` → `response(['status' => true, 'message' => 'Deleted'])`. Same try/catch → 422 pattern as `CustomerFollowUpController`.
  - Routes: `Route::prefix('search-log')->group(fn () => [Route::get('/', [SearchLogController::class, 'index']), Route::delete('/{searchLog}', [SearchLogController::class, 'destroy'])])` inside the admin group.

- [ ] **Step 1: Write the failing test**

Set up roles and the `products` permission as `CustomerFollowUpApiTest::setUp` does (`Role::findOrCreate` for the five roles, `Permission::findOrCreate('products', 'sanctum')`, forget cached permissions); make a staff user with the Manager role, one with and one without `givePermissionTo('products')`, and a customer; sign in with `Sanctum::actingAs`.

```php
public function test_only_staff_with_the_products_permission_may_read_or_delete(): void
{
    Sanctum::actingAs($this->customer);
    $this->getJson('/api/admin/search-log')->assertStatus(403);
}

public function test_staff_without_the_permission_are_refused(): void
{
    Sanctum::actingAs($this->staffWithoutPermission);
    $this->getJson('/api/admin/search-log')->assertStatus(403);
}

public function test_the_list_is_most_searched_first_and_the_guessed_filter_hides_exact_matches(): void
{
    SearchLog::create(['term' => 'sampu', 'normalized' => 'sampu', 'searches' => 5, 'results' => 1, 'match' => 'loose', 'last_searched_at' => now()]);
    SearchLog::create(['term' => 'xqzw', 'normalized' => 'xqzw', 'searches' => 2, 'results' => 0, 'match' => 'none', 'last_searched_at' => now()]);
    SearchLog::create(['term' => 'dove', 'normalized' => 'dove', 'searches' => 9, 'results' => 3, 'match' => 'exact', 'last_searched_at' => now()]);
    Sanctum::actingAs($this->manager);

    $this->assertSame(['dove', 'sampu', 'xqzw'], array_column($this->getJson('/api/admin/search-log?paginate=1&per_page=10')->assertOk()->json('data'), 'term'));
    $this->assertSame(['sampu', 'xqzw'], array_column($this->getJson('/api/admin/search-log?paginate=1&per_page=10&guessed=1')->assertOk()->json('data'), 'term'));
}

public function test_a_row_can_be_deleted(): void
{
    $row = SearchLog::create(['term' => 'sampu', 'normalized' => 'sampu', 'match' => 'loose', 'last_searched_at' => now()]);
    Sanctum::actingAs($this->manager);

    $this->deleteJson('/api/admin/search-log/' . $row->id)->assertOk();
    $this->assertSame(0, SearchLog::count());
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SearchLogAdminTest.php"`
Expected: FAIL with 404 on `/api/admin/search-log`.

- [ ] **Step 3: Implement the request, resource, service methods, controller and routes**

- [ ] **Step 4: Run the test and the admin gate tests to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SearchLogAdminTest.php tests\Feature\AdminAccessTest.php tests\Feature\RouteActionsTest.php tests\Feature\PublicResponseCacheTest.php"`
Expected: PASS (`test_every_admin_route_declares_a_permission` sees the new controller's `permission:products`).

---

### Task 11: The "Customer Searches" admin page, menu row and labels

**Files:**
- Create: `resources/js/components/admin/searchLog/SearchLogComponent.vue`
- Create: `resources/js/store/modules/searchLog.js`
- Create: `resources/js/router/modules/searchLogRoutes.js`
- Modify: `resources/js/store/adminModules.js:20,112` (import + register `searchLog`)
- Modify: `resources/js/router/index.js:24,89` (import + register `searchLogRoutes`)
- Create: `database/migrations/2026_10_29_000003_add_customer_searches_menu.php`
- Modify: `database/seeders/MenuTableSeeder.php:51` (a row after Products)
- Modify: `resources/js/languages/en.json` (keys below)
- Test: `tests/Feature/CustomerSearchesMenuTest.php`, `npm test`

**Interfaces:**
- Consumes: `GET /api/admin/search-log?paginate=1&page=&per_page=&guessed=1`, `DELETE /api/admin/search-log/{id}` (Task 10).
- Produces:
  - Store module `searchLog` (namespaced) with state `lists`, `page`, `pagination`, getters of the same names, actions `lists(payload)` (GET with `appService.requestHandler(payload)`, commits like `customerFollowUp/lists`) and `destroy({ id, search })` (DELETE then re-dispatch `lists`).
  - Route `{ path: "/admin/customer-searches", name: "admin.searchLog", meta: { isFrontend: false, auth: true, permissionUrl: "products", breadcrumb: "customer_searches" } }` lazy-loading the component.
  - Component: `db-card` with title `$t('menu.customer_searches')`, `TableLimitComponent`, a hint paragraph `$t('message.customer_searches_hint')`, a checkbox bound to `props.search.guessed` (default `1`, sends `0` when off) that reloads the list on change, a table with columns `label.search_term`, `label.times_searched`, `label.results_count`, `label.matched` (badge: `label.match_exact` / `label.match_loose` / `label.match_none`), `label.last_searched`, `label.action`; actions: an `<a target="_blank" rel="noopener">` to `ENV.API_URL + '/product?name=' + encodeURIComponent(row.term)` labelled `button.try_search`, and a delete button using `appService.destroyConfirmation()` → `searchLog/destroy` → `alertService.successFlip(null, this.$t('menu.customer_searches'))`; the same pagination footer as the follow-up page; the same `not_found.png` empty state.
  - Menu migration: anchored on the `products` row's `parent` exactly as `2026_10_24_000003_add_customer_follow_up_menu.php` anchors on `customers`; inserts `name 'Customer Searches', language 'customer_searches', url 'customer-searches', icon 'lab lab-line-search', type MenuType::BACKEND, priority 99, status 1`; no-op when there is no `products` row or the url already exists; `down()` deletes by url. Seeder: the same row after the Products row.
  - en.json: `menu.customer_searches: "Customer Searches"`, `label.search_term: "Search term"`, `label.times_searched: "Times searched"`, `label.results_count: "Results"`, `label.matched: "Matched"`, `label.match_exact: "Exact"`, `label.match_loose: "Guessed"`, `label.match_none: "Nothing"`, `label.last_searched: "Last searched"`, `label.only_guessed: "Only searches the site had to guess"`, `message.customer_searches_hint: "What customers typed in the site search. Guessed: matched by sound or spelling. Nothing: no product came back. Add the missing words to that product's Search words."`, `button.try_search: "Try it"`.

- [ ] **Step 1: Write the failing menu test**

Copy `tests/Feature/CustomerFollowUpMenuTest.php` to `tests/Feature/CustomerSearchesMenuTest.php`; seed a small `menus` table with ids 1 "Product & Stock" section (`url '#'`, `parent 0`), 2 "Products" (`url 'products'`, `parent 1`); run `database/migrations/2026_10_29_000003_add_customer_searches_menu.php`; assert one row with `url 'customer-searches'`, `parent` equal to the Products row's parent, `priority 99`, `language 'customer_searches'`; running twice adds one row; an empty `menus` table stays empty.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerSearchesMenuTest.php"` → FAIL (migration file missing).
Run: `npm test` → PASS today; it will FAIL after the migration exists until the router knows `/admin/customer-searches` (that is the JS test's job).

- [ ] **Step 3: Implement the migration, seeder row, labels, store, router and component**

- [ ] **Step 4: Run the tests and build to verify**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerSearchesMenuTest.php"` → PASS (3 tests).
Run: `npm test` → PASS (the admin menu-route test finds `/admin/customer-searches`).
Run: `npm run build` → completes without errors. If the Vite dev server is running, stop it first (it breaks image tests and competes for the build directory).

- [ ] **Step 5: Look at the page in the browser harness**

Per the storefront browser harness memory (`storefront-browser-harness.md`): mount the admin page with the mocked API, open `/admin/customer-searches`, check the table renders rows with the three badges and that the checkbox toggles the request's `guessed` parameter. No production reads.

---

### Task 12: Full verification and the deploy hand-off

**Files:**
- Create: `DEPLOY-SEARCH-2026-10-29.md` (repo root, like `DEPLOY-CUSTOMER-FOLLOW-UP-V2-2026-10-29.md`)

- [ ] **Step 1: Run everything**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit"` → every test passes (confirm `bootstrap/cache/config.php` is absent first).
Run: `npm test` → passes.
Run: `npm run build` → passes; note the new bundle name from `public/build/manifest.json`'s `resources/js/app.js` entry.

- [ ] **Step 2: Check what else ships**

Run `git status --porcelain` and `find . -newer <newest suglow-*.zip> -type f -not -path "./node_modules/*" -not -path "./vendor/*" -not -path "./.git/*"`; list the other uncommitted work (follow-up page, SKU release, header icons, …) that a whole-tree zip carries, for the hand-off. Check no new Composer package or `use` of a missing class was added (`git diff -- composer.lock | grep '"name":'` empty).

- [ ] **Step 3: Zip and verify**

Run: `powershell -NoProfile -ExecutionPolicy Bypass -File make-zip.ps1 -Name SEARCH-2026-10-29 -Extra @('DEPLOY-SEARCH-2026-10-29.md')` then `powershell -NoProfile -ExecutionPolicy Bypass -File scripts/test-release.ps1 -Archive suglow-SEARCH-2026-10-29.zip`; confirm zero backslash names, no `.env`/`storage/`, and the changed files byte-identical.

- [ ] **Step 4: Write `DEPLOY-SEARCH-2026-10-29.md` and paste the commands in chat (Bengali)**

Contents, in the format of `DEPLOY-CUSTOMER-FOLLOW-UP-V2-2026-10-29.md`: what changed for the owner (Bangla/Banglish/typo search, 8 suggestions, Search words box, Customer Searches page); the one-click line; the line-by-line block with `php artisan migrate --force` (three migrations: `search_terms`, `search_logs`, menu row) after a phpMyAdmin export; the post-deploy checks: bundle name via `curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1`, `php artisan migrate:status | grep -E 'search_terms|search_logs|customer_searches'` showing `Ran`, `curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/search-log` → 401, and three live searches to try in a browser: `nivia crim`, `ফেস ওয়াশ`, `sanskrin`, plus the admin sidebar entry Customer Searches. Server commands in untagged code blocks, never ```bash.

---

## Self-review notes

- Spec coverage: §1 (Task 6, 7, 11 unchanged wording), §2 (Tasks 1–4), §3 (Task 5), §4 (Tasks 6–7), §5 (Task 9), §6 (Tasks 8, 10, 11), §7 (Task 4 + 7), §8 (every task), §9 (Task 12). The spec's "face cream" row says the creams show; Task 4 asserts containment, since the half-the-words rule shows the face washes too — the spec row was loosened to match.
- Interfaces: `ProductSearchResult(term, normalized, ids, ranks, match)` is constructed positionally in Tasks 5 and 8; `SearchMatch` constants are the lowercase strings stored in `search_logs.match`; `unfilteredSearch()` is created in Task 7 and first used in Task 8.
- Review Focus 1–5 are pinned in Tasks 3/4, 7, 3, 5 and 7 respectively.
