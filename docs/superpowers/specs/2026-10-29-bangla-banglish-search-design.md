# Bangla, Banglish and misspelt product search — design

Date: 2026-10-29. Status: approved by the owner on 2026-10-29.

## Intent

Customers search the storefront in three ways the current search cannot
serve: in Bangla script (নিভিয়া ক্রিম), in Banglish, which is Bangla or
English spoken with Latin letters ("nivia crim", "fes wash", "sanskrin"), and
with ordinary misspellings ("sunscren", "moscharizer"). Today the header
search box and the phone sheet's live suggestions both end in
`name LIKE '%term%'` against the English product name
(`ProductService::applyFilters` for the suggestions,
`ProductService::categoryWiseProducts` for the results page), so any Bangla
letter, or one wrong Latin letter, finds nothing and the customer leaves.

Product names are English only, about 1,150 of them, mostly keyed in from the
box ("Enchanteur Perfumed Body Lotion 250ml (Charming) Made in Malaysia").
There is no Bangla name anywhere, and no record of what customers typed, so
nobody can see today which searches fail.

The owner's rules, from the design conversation:

- It works automatically from the English names. Nobody types a Bangla name
  per product.
- A product added tomorrow is found the moment it is saved, with nothing to
  run.
- Each product gets a small "Search words" box in the admin for the cases the
  automatic matching still misses.
- Searches that found nothing are logged and listed on an admin page, so the
  owner sees what customers really type and can add words.

## Goals

- A customer who types a product's name in Bangla script, in Banglish, or
  with spelling mistakes sees the real product, on the results page and in
  the phone sheet's live suggestions.
- Everything today's search finds is still found, and ranks at the top.
  Closest matches first, then looser ones.
- Nothing per product to maintain for the common case: brand names, product
  types, sizes and common Bangla product words are handled by rules and word
  lists in code.
- New and edited products are searchable at once.
- An admin "Search words" box per product, in the product form, for the
  misses.
- An admin page of customer searches, with the ones that found nothing
  first, so the word lists and search words can grow from real data.
- A search costs a few milliseconds of PHP. No new server, service or paid
  plan.
- Works the same on production MySQL and on the SQLite the test suite uses.

## Non-goals

- Searching the admin product list, the POS till or stock pages this way.
  Those are staff tools and keep their exact matching.
- Showing Bangla product names anywhere on the site.
- A "Did you mean …?" prompt. Close matches are simply shown as the results.
- A "Search words" column in the Excel product import. The box is in the
  product form only; the import can gain the column later if the owner asks.
- An admin screen for the global word lists (brand aliases, Bangla words).
  Those live in code for now; the searches page shows whether that needs to
  change.
- Searching inside descriptions.

## Anti-goals

- A precise search must never get worse: a customer who types the exact
  English name must see that product first, not a sound-alike.
- The storefront must not get slower. The engine stays well under a page's
  existing database time, and the 60-second public response cache keeps
  working unchanged.
- The search log must never break or slow a search, and must not be a way to
  fill the database: writes are bounded and the table is pruned.
- No dependency on the `intl` PHP extension or on MySQL full-text, neither of
  which the test suite or the shared host can be relied on for.

## Constraints

- Production: Hostinger shared hosting, MySQL (utf8mb4), PHP via the host;
  the test suite runs PHPUnit on in-memory SQLite, so matching lives in PHP,
  not in database features.
- Public catalogue responses are cached for anonymous visitors for 60
  seconds per URL (`cache.public`), and every admin write clears every copy
  by bumping one version number (`CachePublicResponse::flush`, called by the
  `flush.public` middleware on the admin route group).
- The results page gets its products, brand facets, variation facets and max
  price from one service method, `categoryWiseProducts`, which filters with
  the same `name LIKE` in two queries. Any new matching must feed both so the
  facets agree with the list.
- The suggestions call is `GET /api/frontend/product?name=…` with no
  pagination, so it returns every match with every relation. It triggers
  after three characters, 250 ms after the last keystroke.
- Existing vocabulary to build on: `App\Support\BrandMatcher` (brand list and
  aliases), `App\Support\ProductTypes` (product type patterns and names),
  `App\Support\ProductNameFacts` (brand, size, origin, type read from a name).
- Admin pages follow a fixed pattern: controller under `App\Http\Controllers\Admin`
  with a `permission:` middleware, routes in the `admin` group (which already
  carries `auth:sanctum`, `staff`, `flush.public`), a menu row added by a
  migration plus the `MenuTableSeeder`, a Vue component, a router module and
  a store module. `AdminAccessTest::test_every_admin_route_declares_a_permission`
  fails for any admin route without one.
- Repository conventions: specs in `docs/superpowers/specs`, plans in
  `docs/superpowers/plans`; scratch files never in the project folder; tests
  must not seed the Site, Company or Currency seeders; one failing request per
  test.

## Approaches considered

1. **Matching engine in PHP with a cached word index** (chosen). Every
   product's words go into a small index kept in the cache and rebuilt when
   products change. Each word carries a sound key tuned for Banglish; Bangla
   script is transliterated first. A typed word matches exactly, by prefix,
   by sound key, or within one or two letters, and products are ordered
   closest first. Strongest matching, same code for both endpoints, works on
   both databases. Costs a few milliseconds per search and a rebuild of under
   a second after an admin write.
2. **Precomputed search-text column in the products table.** On save, each
   product gets a column holding its words and their sound keys, and the
   typed words are turned into sound keys and matched with the existing SQL
   LIKE. Simpler, no cache, pagination straight from SQL. Weaker: only
   sound-alike spellings match, a dropped or swapped letter does not, no
   closest-first order, and the existing rows need a backfill at deploy.
3. **A hosted search service (Meilisearch, Typesense, Algolia).** Best typo
   tolerance out of the box, but needs its own server, which the shared host
   cannot run, or a paid cloud plan, and Bangla to English would still need
   our word lists. Dropped.
4. **MySQL full-text with the ngram parser.** Cannot forgive typos, cannot
   run in the SQLite test suite, and Bangla needs a parser the host may not
   have. Dropped.

The owner chose approach 1, including the failed-searches log and admin page.

## How it works

### 1. What the customer sees

- The header box, the phone search sheet and the results page look the same
  as today. Typing "nivia crim" and pressing search lands on
  `/product?name=nivia crim` and shows the Nivea creams, closest first. The
  heading and the "N products found" line are unchanged.
- The phone sheet's live suggestions show the eight closest products for
  what has been typed so far, instead of every exact substring match.
- A search that matches nothing shows the existing empty state. No new
  wording anywhere on the storefront.

### 2. The matching engine

A new set of classes under `App\Support` (the builder names them; suggested:
`ProductSearch` for the engine, `ProductSearchIndex` for the index,
`BanglaTransliterator`, `BanglishSoundKey`, `SearchWords` for the word lists).
No new Composer package.

**Normalising text.** Both the product words and the typed query go through
the same steps: Unicode lower-case; Bangla digits ০–৯ to 0–9; Bangla
punctuation (।) and all other punctuation to spaces, except that an
apostrophe inside a word is deleted ("Pond's" → "ponds", "L'Oreal" →
"loreal"); "&" becomes a space; letters and digits are split apart ("250ml" →
"250", "ml"; "spf50" → "spf", "50"); split on whitespace; tokens of Bangla
script are transliterated (below); then filler words are dropped.

**Bangla script to Latin.** A letter-by-letter table, no dictionary.
Consonants: ক k, খ kh, গ g, ঘ gh, ঙ ng, চ ch, ছ chh, জ j, ঝ jh, ঞ n, ট t,
ঠ th, ড d, ঢ dh, ণ n, ত t, থ th, দ d, ধ dh, ন n, প p, ফ ph, ব b, ভ bh, ম m,
য j, র r, ল l, শ sh, ষ sh, স s, হ h, ড় r, ঢ় rh, য় y, ৎ t, ং ng, ঃ h, ঁ
(dropped). Independent vowels: অ o, আ a, ই/ঈ i, উ/ঊ u, ঋ ri, এ e, ঐ oi,
ও o, ঔ ou. Vowel signs: া a, ি/ী i, ু/ূ u, ৃ ri, ে e, ৈ oi, ো o, ৌ ou.
Hasanta (্) is dropped, so a conjunct becomes its consonants run together
(ক্র → kr; ্য → y; ্ব → silent, dropped). The inherent vowel is never
written. The letters য়, ড় and ঢ় arrive from phones either as one code point
or as the base letter plus the nukta sign (়); both spellings map to the same
Latin letters, without the `intl` extension. Accuracy of vowels does not
matter because the sound key drops them; what matters is that নিভিয়া and
"nivia" reach the same key.

**Translating Bangla product words.** A short list in code of Bangla words
customers use for what the English names say, each given in Bangla script
and its common Banglish spellings, mapped to one or more English words. Seed
list: সাবান/shaban/sabun → soap; তেল/tel → oil; চুল/chul → hair; মুখ/mukh →
face; ঠোঁট/thot → lip; চোখ/chokh → eye; দাঁত/dat → tooth; শরীর/shorir →
body; ত্বক/twok/tok → skin; ছেলে/chele → men; বাচ্চা/baccha, শিশু/shishu →
baby; সুগন্ধি/sugondhi → perfume; ফর্সা/forsha → fair, whitening,
brightening; ব্রণ/bron → acne, pimple; দাগ/dag → spot; রোদ/rod → sun;
খুশকি/khushki → dandruff; শুষ্ক/shushko → dry; তৈলাক্ত/toilakto → oily;
গোসল/gosol → bath, shower. The possessive endings "-er" and "-r" are stripped
only when what remains is a word on this list ("chuler tel" → "hair oil",
"mukher krim" → "face" + "krim"), never from English words ("toner" stays).
A typed word is taken for a listed spelling when the two share a sound key
and differ by at most two letters (one, for words under five letters): the
sound key alone would confuse chul (hair) with chele (men), and chokh (eye)
with shushko (dry). A translated word is matched as if the customer had
typed the English word.

**Filler words.** Dropped from the query before matching: er, r, ta, ti, ar,
and, the, for, of, price, dam, koto, kinbo, kinte, chai, lagbe, ki, kon.
If dropping fillers leaves nothing, the search falls back to today's LIKE on
the raw term.

**The sound key.** Applied to a Latin token after transliteration. In order:

1. Spelling to sound: "tion" and "sion" → "shon"; "ph" → "f"; "sh" and "ch"
   → "s"; "th" → "t"; "dh" → "d"; "bh" → "b"; "kh" → "k"; "gh" → "g"; "jh"
   → "j"; "ck" → "k"; "q" → "k"; "x" → "ks"; "z" → "j"; "v" → "b"; "g"
   before e or i → "j"; "c" before e, i or y → "s", other "c" → "k".
2. First letter: a vowel, "y" or "w" becomes "a"; anything else is kept.
3. The rest: drop a, e, i, o, u, y, w and h; collapse repeated letters.

So shampoo, sampu, shampu, champu and শ্যাম্পু all become "smp"; cream,
crim, krim and ক্রিম become "krm"; face and fes become "fs"; wash, wos and
ওয়াশ become "as"; sunscreen, sanskrin and সানস্ক্রিন become "snskrn";
lotion and loson become "lsn"; nivea, nivia and নিভিয়া become "nb"; vaseline
and ভ্যাসলিন become "bsln"; conditioner and কন্ডিশনার become "kndsnr".

**How one typed word matches an index word.** The best of:

| tier | rule | score |
|------|------|-------|
| exact | same normalised token | 1.0 |
| prefix | the typed word (3+ letters) starts an index word | 0.9 |
| translated | a translation of the typed word matches exactly or by prefix | 0.9 |
| sound key | same sound key; typed word 3+ letters, key 2+ letters | 0.75 |
| close | Levenshtein distance 1 for a typed word of 4–6 letters, up to 2 for 7+ | 0.65 / 0.5 |
| near key | sound keys of 5+ letters at distance 1 | 0.5 |

A token that contains a digit ("250", "250ml", "spf50") matches exactly or by prefix only, never by sound or spelling distance. The index also holds every pair of
adjacent words joined ("facewash", "cerave", "drjart", "250ml"), and the
query also tries adjacent typed words joined, so "feswash", "cera ve" and
"sun screen" work.

The first three tiers are the strict tiers; sound key, close and near key
are the loose tiers. For each typed word the loose tiers are consulted only
when the strict tiers match fewer than eight products for that word. A word
with plenty of exact matches ("men", "oil", "cream") never drags in
sound-alikes ("Mini", aloe products), so a precise search stays precise and
its "N products found" count stays honest; a word the catalogue does not
know ("nivia", "crim", "sanskrin") is matched loosely. Eight because that
fills the suggestion sheet: if exact matches already fill it, nothing is
guessed. The owner adding "krim" as a search word to one product therefore
does not hide the other creams from a customer typing "krim": one exact
match is fewer than eight, so the sound-alikes still join it.

**How a product scores.** For each typed word, the product's best match score
across its index words; a product's score is the sum. Products are shown when
they match every typed word; if none do, those matching the most typed words
are shown, as long as that is at least half of them ("face cream" with no
"face" anywhere still shows the creams). Every product today's LIKE finds,
the raw term as a substring of the name, mid-word included ("ivea", "ml"),
is always in the set as well, with a bonus of 1.0 on its score, so every
result today's search shows is still shown and comes first. Order: score
descending, then the storefront's existing photos-first rule
(`Product::scopePhotosFirst`), then name; so an exact match without a photo
still leads, and among equally close matches the ones with a photo come
first, as on every other listing. At most 500 products come back from the
engine for one search.

### 3. The word index

- Built from every product that is not soft-deleted. Per product: the words
  of its name, its brand's name (not the placeholder brand row marked
  `is_default`, which names no real brand), its category's name and parent
  category names, the product type name `ProductTypes::matchType` reads from
  the name (so "Cleansing Foam" also carries "face wash"), its tags, and its
  "Search words". Each word is stored normalised with its sound key; adjacent
  pairs are stored joined. Status, POS-only, price and stock are not part of
  the index; the SQL that already applies them keeps doing so.
- Stored in the application cache (file store on production, array in tests)
  under one fixed key, with the public response cache's version number kept
  inside the stored value and a 24-hour expiry. Any admin write already bumps
  that number, so the next search after a product is created, edited, tagged,
  re-categorised or imported finds the stored version stale and rebuilds the
  index: one query over the catalogue and a pass of tokenising, well under a
  second. Each rebuild overwrites the same cache entry, so the file store
  never accumulates dead copies. No command to run, no queue, no observer.
  Two requests rebuilding at once is harmless. Until the `search_terms`
  column exists (the deploy's migration), the index is built without it, so
  search keeps answering in the gap.
- Size: roughly 10,000 words for 1,150 products, a few hundred kilobytes
  serialised. Reading it costs a few milliseconds per search.

### 4. Where it plugs in

- `ProductService::list` when called for the storefront (`$storefrontOnly`)
  with a `name`: the engine turns the term into an ordered id list; the query
  uses `whereIn('id', …)` ordered closest-first instead of `name LIKE`. A new
  optional `limit` (1–50) caps the rows; the phone sheet sends `limit=8`.
  Admin and POS calls of the same method are untouched.
- `ProductService::categoryWiseProducts` with a `name`: the same id list
  replaces the `products.name LIKE` in both the facet query and the paginated
  product query, so brands, variations, max price and the list agree. When no
  `sort_by` is sent the order is closest-first, then photos-first, then name
  (a CASE expression over the ids, which both databases run, ahead of the
  existing `photosFirst()` and name order); when the shopper picks a sort,
  that sort wins within the matched set, as today. The search is logged on
  page 1 only, and only when no other filter is on (no brand, variation,
  price or category), so a facet narrowing the list to nothing never records
  the term as a miss.
- Caching is unchanged: the response for a given term is still shared for 60
  seconds, so the second shopper to type "nivia crim" never reaches PHP.

### 5. The admin "Search words" box

- New nullable text column `products.search_terms`, up to 1,000 characters,
  free text separated by commas or new lines, Bangla allowed. Validated as a
  string in `ProductRequest`; saved with the product; returned in the admin
  product resource.
- In the product create/edit form, directly under Tags: label "Search words",
  hint "Other names customers type for this product: Bangla, Banglish or
  short names. Separate them with commas." Words typed in Bangla script are
  transliterated like a customer's query, so "নিভিয়া সফট" in the box works
  for a customer typing either নিভিয়া সফট or "nivia soft".
- Saving goes through the admin route group, which bumps the cache version,
  so the words are live on the next search.

### 6. The customer searches log and page

- With sound-alike matching almost no search returns nothing, so "found
  nothing" is the wrong signal. What the owner needs to see is where the
  engine had to guess. Each logged search therefore records how it was
  answered: `exact` when every typed word had a strict match (exact, prefix
  or translated), `loose` when at least one word was matched only by sound
  key or spelling distance, `none` when no product came back.
- New table `search_logs`: `term` (what was typed, trimmed, 120 chars),
  `normalized` (the engine's normalised form, unique), `searches` (how many
  times), `results` (the count the last search returned), `match` (`exact`,
  `loose` or `none`, from the last search), `last_searched_at`, timestamps.
  One row per distinct normalised term, upserted.
- Written only by the results page (`categoryWiseProducts`, page 1, no other
  filter on), never by the live suggestions, and only for terms of 2 to 120
  characters, inside a try/catch so a failed write never fails the search.
  Because of the response cache, repeats within a minute are not counted; the
  numbers are a guide, not an exact count.
- Pruned to the 2,000 most recently searched terms by a daily command on the
  existing scheduler (`ScheduleFallback` covers the days the cron misses),
  with an inline cap on insert so the table cannot outgrow that between runs.
- Admin page "Customer Searches", in the sidebar next to Products, under the
  `products` permission (the Customer Follow-up page reused `customers` the
  same way). Columns: search term, times searched, results, how it was
  matched (Exact / Guessed / Nothing), last searched. A switch "Only searches
  the site had to guess", on by default, showing `loose` and `none` rows.
  Sorted by times searched, then most recent. Row actions: open the search on
  the storefront in a new tab; delete the row. API: `GET /api/admin/search-log`
  (paginated, `guessed=1`), `DELETE /api/admin/search-log/{searchLog}`. Menu
  row by migration plus `MenuTableSeeder`, as the follow-up page did.

### 7. Acceptance examples

The builder turns these into tests against a fixture catalogue with these
products (plus a few decoys): "Nivea Soft Light Moisturizing Cream 100ml",
"Nivea Men Dark Spot Reduction Face Wash 100g", "Garnier Men Oil Clear Face
Wash 100g", "CeraVe Hydrating Cleanser 236ml", "Pond's Bright Beauty Face
Wash 100g", "Lakme Sun Expert SPF 50 Sunscreen Lotion 50ml", "Dove Intense
Repair Shampoo 340ml", "Tresemme Keratin Smooth Conditioner 340ml", "Parachute
Advansed Coconut Hair Oil 250ml", "Vaseline Intensive Care Body Lotion 400ml",
"Dettol Original Soap 125g", "Enchanteur Perfumed Body Lotion 250ml
(Charming)", "The Ordinary Niacinamide 10% + Zinc 1% Serum 30ml", "Lakme
Absolute Matte Lipstick", "Dr.Jart Cicapair Tiger Grass Cream", "Olay Total
Effects Day Cream 50g".

| typed | must find | note |
|-------|-----------|------|
| nivia crim | Nivea Soft Cream first | Banglish brand and type |
| নিভিয়া ক্রিম | Nivea Soft Cream first | Bangla script |
| sampu / shampu / champu | Dove Shampoo | three Banglish spellings |
| শ্যাম্পু | Dove Shampoo | |
| fes wash / feswash | the four face washes, CeraVe's cleanser included because it carries the Face Wash type word | split and joined |
| ফেস ওয়াশ | the four face washes | |
| sanskrin / sunscren / sun screen | Lakme Sunscreen | sound key, typo, split |
| সানস্ক্রিন | Lakme Sunscreen | |
| cera ve / cerave / serave | CeraVe Cleanser | |
| pons face wash | Pond's Face Wash first | apostrophe, missing letter |
| chuler tel | Parachute Hair Oil | Bangla words translated |
| চুলের তেল | Parachute Hair Oil | |
| shaban / সাবান | Dettol Soap | translated |
| vaselin / baslin / ভ্যাসলিন | Vaseline Body Lotion | v/b |
| kondisonar / কন্ডিশনার | Tresemme Conditioner | |
| moscharizer | Nivea Soft Cream, Olay Day Cream | near sound key, type word |
| lipstik / লিপস্টিক | Lakme Lipstick | |
| siram | The Ordinary Serum | |
| dr jart / drjart | Dr.Jart Cream | |
| nivea men face wash dam | Nivea Men Face Wash first | filler "dam" dropped |
| face cream | includes Nivea Soft Cream, Olay Day Cream, Dr.Jart Cream | half-the-words fallback; the face washes qualify on "face" too |
| ২৫০ml / 250 ml | the 250ml products | Bangla digits, split |
| Nivea Soft Light Moisturizing Cream | that product first | exact stays first, even without a photo |
| men | only the "Men" products, never a "Mini" decoy | eight or more exact matches: no sound-alikes (fixture: eight Men products, one Mini decoy) |
| ivea | Nivea products | today's mid-word LIKE hit kept |
| xqzw | nothing | no false matches |
| dam | today's behaviour (LIKE "dam") | fillers only |

### 8. Tests

- Engine: transliteration table (both nukta spellings), sound key rules,
  translation and filler handling, tier scores and ordering, the
  fewer-than-eight rule for loose tiers, the half-the-words fallback, the
  LIKE union and its bonus, the photos-first tiebreak, the 500 cap, the
  acceptance table above.
- Index: built from name, brand, categories, type, tags and search words;
  rebuilt after the cache version bumps (a product created through the admin
  API is found by the next storefront search); not rebuilt otherwise.
- Endpoints: the suggestions call honours `limit`, orders closest-first, and
  still excludes POS-only products; the results page returns products,
  facets and max price from the same matched set, honours `sort_by`, and
  pages correctly; admin and POS product lists are unchanged; the public
  response cache still hits for a repeated term.
- Search words: validation, saving, appearing in the admin resource and the
  index, Bangla text in the box.
- Log: written from the results page only, page 1 only, no other filter on,
  upserted, `match` recorded as exact / loose / none, bounded lengths, never
  fails the request; prune command keeps 2,000; inline cap.
- Admin page: route coverage in `AdminAccessTest`, permission gating,
  listing with the guessed filter, delete; menu row migration test modelled
  on the follow-up page's; the admin menu route test
  (`tests/js/adminMenuRoutes.test.js`) knows the new page.
- The existing suite stays green, in particular `PosOnlyProductTest`,
  `PublicResponseCacheTest`, `AdminListAllRowsTest` and `RouteActionsTest`.

### 9. Deploy

Two migrations (the `search_terms` column, the `search_logs` table), one menu
migration, `composer dump-autoload`, the usual zip built with `make-zip.ps1`,
and after deploy a search for "nivia crim" and "ফেস ওয়াশ" on the live site
and a look at the new admin page. The deploy hand-off follows the project's
usual format.

## Left to the builder

- Class names and file layout under `App\Support`; whether the index is one
  cache entry or a few.
- The exact data structure of the index and how the 500-id cap is applied.
- Whether the closest-first SQL order uses a CASE expression or sorts the
  matched page in PHP, as long as both databases run it and the paginator
  fields the resource reads stay intact.
- The admin page's visual details, following the existing admin tables.
- Where in the sidebar section the menu row sits (priority), and its icon.
- Growing the translation and filler lists beyond the seed while writing the
  tests, as long as every entry is covered by a test.

## Decisions made by the designer, for the owner to check

- Results are ordered by closeness first; the photos-first rule from the
  other listings only breaks ties between equally close products. An exact
  match without a photo leads the search results.
- Sound-alike and typo matching for a typed word only when fewer than eight
  products match it exactly. "men" or "oil" never pick up look-alikes;
  unknown spellings are matched loosely.
- The log records whether the engine had to guess, and the admin page shows
  guessed and empty searches first, because almost nothing returns zero once
  sound-alikes match.
- Live suggestions show the eight closest products, not every match.
- No new wording on the storefront; close matches are simply the results.
- Only the results page is logged, not every keystroke in the phone sheet,
  and only unfiltered first pages.
- The log keeps the 2,000 most recent distinct terms and is pruned daily.
- The admin page uses the existing `products` permission rather than a new
  one.
- The "Search words" box is free text up to 1,000 characters, not a tag
  widget.
- The word lists live in code; an admin screen for them is left for later,
  if the searches page shows the need.
- The work builds on the current working tree, which carries other
  uncommitted changes in some of the same files; nothing is committed by the
  builder, as the owner commits the whole tree.
