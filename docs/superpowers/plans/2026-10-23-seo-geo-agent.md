# SEO, GEO and agent readiness Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give every product, brand, category, product-type and concern page on suglow.com real, factual, machine-readable content, generated on the server from product names and live data, with hand-written text always winning.

**Architecture:** A name parser and a type/concern registry feed three consumers: a daily `seo:generate` command that fills the existing `product_seos` table and two derived product columns, a request-time `ProductSeoContent` builder that gives every product page an about block, FAQ and fact table (HTML, API and JSON-LD from one array), and a `CollectionMetaResolver` that turns the derived columns into `/product-type/{slug}` and `/concern/{slug}` pages using the brand/category machinery already in `CollectionSeo`. The crawler fallback moves from `<noscript>` into the app container, and the feed generator gains a JSONL file for agents.

**Tech Stack:** Laravel 11 (PHP 8.2), PHPUnit on in-memory sqlite, Vue 3 + Vuex + vue-router SPA, Vite, Tailwind, node:test for JS.

**Spec:** `docs/superpowers/specs/2026-10-23-seo-geo-agent-design.md`

## Global Constraints

- Work in the main checkout `E:\suglow-web\miakebd`; no worktree. The owner commits this tree themselves: never run `git commit` unless they ask. Each task's "Commit" step means: run `git status --short` and confirm only that task's files changed.
- Never run an artisan command that writes against the local `.env` (it points at the production database). Only `phpunit` and `npm` run locally; generation and backfill run on the host.
- PHP tests: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"` from the project root, only while `bootstrap/cache/config.php` is absent. JS tests: `npm test` (node --test tests/js/*.test.js).
- Queries must run on sqlite and MySQL: no JSON functions; concerns are stored as `,slug-a,slug-b,` and filtered with `LIKE '%,slug,%'`.
- No new Composer package (the host lacks ext-sodium). npm packages only if already present.
- Content language is English. Generated text may state only facts from the product name or the database; type usage notes are generic to the type.
- Copy fixed by the spec: product title "{cleanName} Price in Bangladesh | Suglow" (max 65 chars, word boundary); description block separators are one blank line; block 2 starts "Q: What is {cleanName}?"; block 3 starts "Product details — " with " | " between "Key: value" pairs.
- Collection pages publish only with `CollectionMetaResolver::MIN_PRODUCTS = 3` products; below that they 404 and are absent from sitemap, llms.txt and navigation.
- Derived product columns are written with `DB::table('products')->update()` so `updated_at` (sitemap lastmod, IndexNow) is untouched.
- Cache keys are versioned; any resolver whose array gains keys bumps its version (`suglow_brand_meta:v3:`, `suglow_category_meta:v3:`).
- Resolver arrays and JSON-LD use `config('app.url')`, never `url()`/`route()`.
- New storefront SPA paths must be known to `App\Support\StorefrontPaths` or owned by an explicit web route (`StorefrontNotFoundTest::test_every_spa_route_is_known_to_the_server`).
- Tests that call `ScheduleFallback::runDue()` must pre-mark file-writing jobs in the cache (see memory); `seo:generate` writes the database only.

## Review Focus

1. A name with nothing recognisable ("earing jumka premium0") must still yield a clean title and a three-block description with no empty "Brand:" pair, no "null" and no double spaces. Pinned in Task 4.
2. Brand aliases with punctuation ("Cera Ve", "Dot and Key", "POND'S", "L'Oreal") must attach to one existing brand and never create a duplicate brand row. Pinned in Task 6.
3. An out-of-stock product and an on-sale product must get FAQ answers and JSON-LD that match the page: no stock count, the offer end date, the regular price. Pinned in Task 7.
4. A collection that drops below three products must 404, leave the sitemap and llms.txt, and the product fact table must show its type as plain text, not a dead link. Pinned in Tasks 7 and 10.
5. The 404 page and private screens must render no product or collection content in the pre-mount block, and the product page must contain no `<noscript>` any more. Pinned in Task 9.
6. Names with control characters ("\x1DSkin Care" style) or Bengali text must parse without exceptions and produce printable output. Pinned in Task 3.

---

### Task 1: Schema for generated marker and derived columns

**Files:**
- Create: `database/migrations/2026_10_23_000001_add_generated_at_to_product_seos_table.php`
- Create: `database/migrations/2026_10_23_000002_add_seo_type_and_concerns_to_products_table.php`
- Modify: `app/Models/ProductSeo.php:15-22` (fillable + casts)
- Modify: `app/Models/Product.php:26` (fillable)
- Test: `tests/Feature/SeoGenerateTest.php`

**Interfaces:**
- Produces: `product_seos.generated_at` nullable timestamp; `products.seo_type` string(60) nullable indexed; `products.seo_concerns` string(255) nullable. `ProductSeo` casts `generated_at` to `datetime`.

- [ ] **Step 1: Write the failing test**

```php
// tests/Feature/SeoGenerateTest.php (class SeoGenerateTest, uses RefreshDatabase)
public function test_the_schema_carries_the_generated_marker_and_derived_columns(): void
{
    $this->assertTrue(Schema::hasColumn('product_seos', 'generated_at'));
    $this->assertTrue(Schema::hasColumn('products', 'seo_type'));
    $this->assertTrue(Schema::hasColumn('products', 'seo_concerns'));
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `php.bat vendor\bin\phpunit tests\Feature\SeoGenerateTest.php`
Expected: FAIL, `generated_at` column missing.

- [ ] **Step 3: Write both migrations** in the style of `database/migrations/2026_10_17_000001_add_seo_fields_to_brands_and_categories.php` (anonymous class, `Schema::hasColumn` guards, `down()` drops the columns). Add `'generated_at'` to `ProductSeo::$fillable` and `'generated_at' => 'datetime'` to its casts; add `'seo_type'` and `'seo_concerns'` to `Product::$fillable`.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php.bat vendor\bin\phpunit tests\Feature\SeoGenerateTest.php`
Expected: PASS

- [ ] **Step 5: Commit check**

`git status --short` shows only the two migrations, two models and the test.

---

### Task 2: Product type and concern registry

**Files:**
- Create: `app/Support/ProductTypes.php`
- Test: `tests/Unit/ProductTypesTest.php`

**Interfaces:**
- Produces:
  - `ProductTypes::types(): array` keyed by slug; each entry `['slug','name','category','patterns','definition','usage','page']` where `patterns` is a list of regex fragments matched with `/\b(?:fragment)\b/iu`, `category` is a parent category slug hint or null, `usage` may be null, and `page` (bool) says whether the type may have its own landing page. `page` is false for `sunscreen`, `moisturizer` and `sheet-mask`, whose topic already has a category page (`/product-category/sunscreen`, `/moisturizer`, `/mask`); they still serve facts, FAQ and the generator.
  - `ProductTypes::concerns(): array`, same shape without `usage`; `page` is false for `sun-protection` (same topic as the sunscreen category).
  - `ProductTypes::matchType(string $name): ?string` (slug of the first entry whose pattern matches, in registry order).
  - `ProductTypes::matchConcerns(string $name): array` (every concern slug that matches, registry order).
  - `ProductTypes::type(string $slug): ?array`, `ProductTypes::concern(string $slug): ?array`.
  - `ProductTypes::encodeConcerns(array $slugs): ?string` returns `",a,b,"` or null; `ProductTypes::decodeConcerns(?string $stored): array`.

Registry order and content (specific before generic). Types:

| slug | name | category | patterns |
| --- | --- | --- | --- |
| sunscreen (page false) | Sunscreen | sunscreen | `sunscreen`, `sun ?screen`, `sunblock`, `sun block`, `spf ?\d+`, `uv protect\w*` |
| makeup-remover | Makeup Remover | make-up | `makeup remover`, `make ?up remover`, `micellar`, `cleansing water`, `remover wipes` |
| face-wash | Face Wash | skin-care | `face ?wash`, `facial cleanser`, `foaming cleanser`, `cleanser`, `cleansing foam`, `cleansing gel`, `cleansing balm`, `cleansing oil` |
| toner | Toner | skin-care | `toner`, `toning pad\w*`, `calming pad\w*` |
| serum | Serum | skin-care | `serum`, `essence`, `ampoule` |
| eye-cream | Eye Cream | skin-care | `eye cream`, `eye gel`, `under ?eye` |
| lip-balm | Lip Balm | lip-care | `lip balm`, `lip mask`, `lip scrub`, `lip oil` |
| lipstick | Lipstick | lip-care | `lipstick`, `lip tint`, `lip gloss`, `liquid lip\w*`, `lip liner`, `lip crayon` |
| shampoo | Shampoo | hair-care | `shampoo` |
| conditioner | Conditioner | hair-care | `conditioner` |
| hair-oil | Hair Oil & Treatment | hair-care | `hair oil`, `hair serum`, `hair mask`, `hair treatment`, `hair tonic` |
| hair-color | Hair Colour | hair-care | `hair colou?r`, `hair dye`, `henna` |
| sheet-mask (page false) | Face Mask | mask | `sheet mask`, `face mask`, `facial mask`, `sleeping mask`, `clay mask`, `mud mask`, `peel ?off mask`, `mask pack`, `mask` |
| scrub | Scrub | skin-care | `scrub`, `exfoliat\w*`, `peeling gel` |
| moisturizer (page false) | Moisturizer | moisturizer | `moistur\w*`, `face cream`, `night cream`, `day cream`, `gel cream`, `hydrating cream`, `cr[eè]me` |
| face-mist | Face Mist | skin-care | `face mist`, `facial mist`, `setting spray`, `fixing mist` |
| body-lotion | Body Lotion | personal-care | `body lotion`, `body cream`, `body butter`, `body milk`, `hand cream`, `hand & body` |
| body-wash | Body Wash | personal-care | `body wash`, `shower gel`, `shower cream`, `bath gel` |
| soap | Soap | personal-care | `soap`, `beauty bar`, `bathing bar` |
| deodorant | Deodorant | personal-care | `deodorant`, `deo\b`, `roll ?on`, `body spray`, `antiperspirant` |
| perfume | Perfume | fragrance | `perfume`, `eau de parfum`, `eau de toilette`, `eau de cologne`, `cologne`, `\bedp\b`, `\bedt\b`, `attar`, `fragrance mist`, `body mist` |
| foundation | Foundation | make-up | `foundation`, `bb cream`, `cc cream`, `cushion` |
| primer | Primer | make-up | `primer` |
| concealer | Concealer | make-up | `concealer`, `corrector` |
| face-powder | Face Powder | make-up | `loose powder`, `compact powder`, `pressed powder`, `setting powder`, `face powder`, `translucent powder` |
| mascara | Mascara | make-up | `mascara` |
| eyeliner | Eyeliner | make-up | `eyeliner`, `eye liner`, `kajal`, `kohl` |
| eyeshadow | Eyeshadow | make-up | `eyeshadow`, `eye shadow`, `shadow palette` |
| blush | Blush & Highlighter | make-up | `blush`, `highlighter`, `contour`, `bronzer` |
| nail-polish | Nail Polish | make-up | `nail polish`, `nail paint`, `nail enamel`, `nail colou?r` |
| oral-care | Oral Care | personal-care | `toothpaste`, `tooth paste`, `mouthwash`, `mouth wash`, `toothbrush` |
| shaving | Shaving & Grooming | men-care | `razor`, `shaving`, `after ?shave`, `beard oil`, `trimmer` |
| wipes | Wipes & Pads | accessories | `wipes`, `cotton pads?`, `cotton buds?`, `tissue`, `puff\b` |

The baby category keeps its own category page, so there is no baby type; baby lotions, shampoos and wipes fall into the rows above by their product words.

Concerns:

| slug | name | patterns |
| --- | --- | --- |
| acne | Acne & Pimples | `acne`, `pimple\w*`, `blemish\w*`, `anti[- ]?acne`, `salicylic`, `tea tree` |
| brightening | Brightening & Whitening | `brighten\w*`, `whiten\w*`, `glow\w*`, `radian\w*`, `vitamin c`, `niacinamide`, `dark spot\w*`, `pigmentation` |
| anti-aging | Anti-Aging | `anti[- ]?ag\w*`, `wrinkle\w*`, `retinol`, `collagen`, `peptide\w*`, `firming`, `lifting` |
| hydration | Hydration & Dry Skin | `hydrat\w*`, `moisturi[sz]ing`, `dry skin`, `hyaluronic`, `ceramide\w*`, `deep hydration` |
| oil-control | Oil Control | `oil[- ]?control`, `oily skin`, `mattif\w*`, `matte`, `sebum`, `pore\w*` |
| soothing | Sensitive & Soothing | `sooth\w*`, `calming`, `sensitive`, `centella`, `cica\b`, `aloe`, `redness` |
| hair-fall | Hair Fall | `hair ?fall`, `hairfall`, `anti[- ]?hair ?fall`, `hair growth`, `thinning` |
| dandruff | Dandruff | `dandruff`, `anti[- ]?dandruff`, `scalp` |
| sun-protection | Sun Protection | `spf ?\d+`, `\bpa\+`, `uv\b`, `sunscreen`, `sunblock` |

Definitions and usage notes: one sentence each, written by the builder, generic to the type (for example sunscreen usage: "Apply as the last skincare step 15 minutes before going out and reapply every two to three hours in the sun."). Types with no sensible generic note (wipes, razor, nail polish, hair colour) get `usage => null`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/ProductTypesTest.php
public function test_real_names_resolve_to_the_expected_type(): void
{
    $cases = [
        'Dot & Key Watermelon Cooling Sunscreen SPF 50 PA+++ 30 gm' => 'sunscreen',
        'Cera Ve Developed with Dermatologists Foaming Cleanser 236ml' => 'face-wash',
        'Madagascar Centella Quick Calming Pad 70 pieces' => 'toner',
        'Hyaluvita B5 Sun Repair Essence' => 'serum',
        'Lavino Brightening Moisturizer Deep Hydration 50gm' => 'moisturizer',
        'Medicube Collagen Lifting Mask Firming Collagen Face Mask 1pc 27g' => 'sheet-mask',
        'Pantene Pro-Vitamin Daily Moisture Renewal Shampoo 300ml' => 'shampoo',
        'Dove 1 Minute Super Conditioner Intensive Hair Fall Treatment 170ml' => 'conditioner',
        'Enchanteur Perfumed Body Lotion 250ml (Charming)' => 'body-lotion',
        'Royal Mirage Eau de Cologne Spray 120 ml' => 'perfume',
        'MARS Matte Muse Mousse Lipstick 14 Runway Queen 3ml' => 'lipstick',
        'Sheglam Good Grip Hydrating Primer Base Blueberry AHA' => 'primer',
        'Boroline Antiseptic Ayurvedic Cream' => null,
        'earing jumka premium0' => null,
    ];
    foreach ($cases as $name => $expected) {
        $this->assertSame($expected, ProductTypes::matchType($name), $name);
    }
}

public function test_specific_types_win_over_generic_words(): void
{
    $this->assertSame('lip-balm', ProductTypes::matchType('Nivea Lip Balm Cream 4.8g'));      // not moisturizer
    $this->assertSame('sunscreen', ProductTypes::matchType('Cica Calming Sun Cream SPF50')); // not moisturizer
    $this->assertSame('face-wash', ProductTypes::matchType('Neem Face Wash Gel 100ml'));      // not moisturizer
}

public function test_concerns_collect_every_match_in_registry_order(): void
{
    $this->assertSame(['brightening', 'hydration'], ProductTypes::matchConcerns('Lavino Brightening Moisturizer Deep Hydration 50gm'));
    $this->assertSame([], ProductTypes::matchConcerns('Fresh White Tissue'));
}

public function test_concerns_round_trip_through_the_column_format(): void
{
    $this->assertSame(',acne,soothing,', ProductTypes::encodeConcerns(['acne', 'soothing']));
    $this->assertNull(ProductTypes::encodeConcerns([]));
    $this->assertSame(['acne', 'soothing'], ProductTypes::decodeConcerns(',acne,soothing,'));
    $this->assertSame([], ProductTypes::decodeConcerns(null));
}

public function test_every_entry_has_a_name_definition_and_at_least_one_pattern(): void
{
    foreach (ProductTypes::types() + ProductTypes::concerns() as $slug => $entry) { /* assert keys, non-empty name/definition/patterns, slug matches key */ }
}
```

- [ ] **Step 2: Run them to verify they fail**

Run: `php.bat vendor\bin\phpunit tests\Unit\ProductTypesTest.php`
Expected: FAIL, class not found.

- [ ] **Step 3: Implement `app/Support/ProductTypes.php`** with the two registries as `private const` arrays, compiled patterns cached in a static, and the six public methods above. Matching normalises the name with `SeoSchema::cleanName()` first.

- [ ] **Step 4: Run the tests to verify they pass**

Expected: PASS (adjust patterns, not the test names, until the real-name table passes).

- [ ] **Step 5: Commit check**

---

### Task 3: Brand matcher and product name facts

**Files:**
- Create: `app/Support/BrandMatcher.php`
- Create: `app/Support/ProductNameFacts.php`
- Test: `tests/Unit/BrandMatcherTest.php`, `tests/Unit/ProductNameFactsTest.php`

**Interfaces:**
- Consumes: `ProductTypes::matchType()`, `ProductTypes::matchConcerns()`, `SeoSchema::cleanName()`.
- Produces:
  - `BrandMatcher::KNOWN`: public const list of brand names seen in the catalogue (the 41 names now in `BackfillProductBrands::BRANDS` plus at least: Sheglam, MARS, Swiss Beauty, Imagic, Beauty Glazed, Dot & Key, Maybelline, Purito, Medicube, Beauty of Joseon, Anua, iUNIK, Hyaluvita, Royal Mirage, L'affair, Boroline, Colgate, Centella, Lavino, Fogg, Wild Stone, Axis-Y, Arencia, APLB, Care:Nel, Cappuvini, Bioderma, Chemist at Play, Gatsby, Yardley, Watsons, Cetaphil, 3W Clinic, Citra, Insight, Vaseline, Kojie San, Skin1004, Numbuzin, Torriden, Round Lab, Isntree, Mixsoon, Tocobo, Haruharu, Dr.Jart, Missha, Etude, Tony Moly, Nature Republic, Mamaearth, Plum, Minimalist, Lakme, Nykaa, Pears, Dettol, Lifebuoy, Closeup, Sensodyne, Oral-B, Gillette, Johnson's, Himalaya, Patanjali, Wow Skin Science, Bodyshop, The Body Shop, Olay, Neutrogena, Clean & Clear, Nivea Men, Garnier Men, Engage, Denver, Axe, Rexona, Secret Temptation, Bella Vita, Hemani, Sadoer, Bioaqua, Laikou, Hchana, Oh My, Enchanteur, Sunsilk, Pantene, Tresemme, Head & Shoulders, Clear, Dove.
  - `BrandMatcher::ALIASES`: public const map alias => canonical (at least: 'cera ve' => 'CeraVe', 'dot and key' => 'Dot & Key', 'dot & key' => 'Dot & Key', 'ponds' => "Pond's", 'loreal' => "L'Oreal", "i'unik" => 'iUNIK', 'i unik' => 'iUNIK', 'beauty glaze' => 'Beauty Glazed', 'johnsons' => "Johnson's", 'bodyshop' => 'The Body Shop', 'care nel' => 'Care:Nel', 'wishcare' => 'Wish Care', 'head and shoulders' => 'Head & Shoulders', 'clean and clear' => 'Clean & Clear').
  - `BrandMatcher::normalise(string $value): string` (the rule now in `BackfillProductBrands::normalise()`).
  - `BrandMatcher::candidates(array $existingNames): array` normalised key => canonical name, from existing names + KNOWN + ALIASES, sorted longest key first.
  - `BrandMatcher::match(string $productName, array $candidates): ?string` canonical name or null: a candidate matches when its normalised key appears as whole words anywhere in the normalised product name (word-joined prefix rule as the current command does, then whole-word anywhere), longest first.
  - `ProductNameFacts::parse(string $name, array $brandNames = []): array` with keys `brand` (?string canonical), `size` (?string, e.g. "250ml", "50 gm" normalised to "50gm", "70 pieces"), `origin` (?string country from "made in X"), `variant` (?string: parenthesised text that is not a size), `audience` (?string: "for oily skin", "for men", "for babies" as written), `type` (?string slug), `concerns` (string[]), `clean_name` (string: name without the "made in X" tail, trailing "0"/"-" garbage and doubled spaces).

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/BrandMatcherTest.php
public function test_aliases_and_punctuation_resolve_to_one_canonical_brand(): void
{
    $candidates = BrandMatcher::candidates(['CeraVe', 'Dot & Key', "Pond's"]);
    $this->assertSame('CeraVe', BrandMatcher::match('Cera Ve Developed with Dermatologists Foaming Cleanser', $candidates));
    $this->assertSame('Dot & Key', BrandMatcher::match('Dot and Key Watermelon Cooling Gel Face Wash', $candidates));
    $this->assertSame("Pond's", BrandMatcher::match("POND'S Super Light Gel 25ml", $candidates));
    $this->assertSame('Beauty of Joseon', BrandMatcher::match('beauty of joseon relief sun aqua fresh rice', BrandMatcher::candidates([])));
    $this->assertNull(BrandMatcher::match('earing jumka premium0', $candidates));
}
public function test_longest_brand_wins(): void   // 'Nivea Men' over 'Nivea'; 'Garnier Men' over 'Garnier'

// tests/Unit/ProductNameFactsTest.php
public function test_size_origin_variant_audience_and_type_are_read_from_the_name(): void
{
    $facts = ProductNameFacts::parse('Enchanteur Perfumed Body Lotion 250ml (Charming) Made in Malaysia', ['Enchanteur']);
    $this->assertSame('Enchanteur', $facts['brand']);
    $this->assertSame('250ml', $facts['size']);
    $this->assertSame('Malaysia', $facts['origin']);
    $this->assertSame('Charming', $facts['variant']);
    $this->assertSame('body-lotion', $facts['type']);
    $this->assertSame('Enchanteur Perfumed Body Lotion 250ml (Charming)', $facts['clean_name']);
}
public function test_audience_is_only_what_the_name_states(): void   // 'for normal to oily skin' kept; absent => null
public function test_sizes_in_many_spellings_normalise(): void       // '50 gm' => '50gm', '70 pieces' => '70 pieces', '2x50ml' => '2x50ml', '0.3kg' => '0.3kg'
public function test_control_characters_and_bengali_do_not_break_parsing(): void
{
    $facts = ProductNameFacts::parse("\x1DSkin Care ক্রিম 50g");
    $this->assertSame('50g', $facts['size']);
    $this->assertStringNotContainsString("\x1D", $facts['clean_name']);
}
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement `BrandMatcher` and `ProductNameFacts`.** Size regex: `/(\d+(?:[.,]\d+)?)\s?(ml|g|gm|kg|mg|l|pcs|pc|pieces|pairs?|sheets?)\b/iu` plus the `2x50ml` form; origin: `/made\s+in\s+([A-Za-z ]+?)(?=[\s,.)]|$)/iu` with title-cased country; audience: `/\bfor\s+((?:normal|oily|dry|combination|sensitive|acne[- ]prone|all)(?:\s+(?:to|and|&)\s+\w+)?\s+skin|men|women|babies|baby|kids|unisex)\b/iu`.

- [ ] **Step 4: Run the tests to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 4: Generated SEO text for one product

**Files:**
- Create: `app/Support/ProductSeoText.php`
- Modify: `app/Support/CollectionSeo.php:33-35` (make `SOURCES`, `OUTLETS`, `CITIES` public)
- Test: `tests/Feature/ProductSeoTextTest.php`

**Interfaces:**
- Consumes: `ProductNameFacts::parse()`, `ProductTypes::type()`, `SeoSchema::pricing()`, `SeoSchema::cleanName()`, `SeoSchema::brandName()`, `SeoSchema::limit()`, `SeoSchema::gtinFor()`, `CollectionSeo::SOURCES`.
- Produces: `ProductSeoText::compose(Product $product, array $facts): array{title: string, description: string, keywords: string[]}` where `$facts` is `ProductNameFacts::parse()` output and `$product` has `brand`, `category`, `variations` loaded.

Exact text rules:
- title: `SeoSchema::limit("{clean_name} Price in Bangladesh | Suglow", 65)`; when the limit cuts the suffix, use `SeoSchema::limit(clean_name, 50) . " Price in Bangladesh | Suglow"`.
- block 1 (about): sentence 1 "Buy {clean_name} in Bangladesh at ৳{price}." (price omitted when 0); sentence 2 "It is a 100% authentic {brand or ''} {type name lowercase or category lowercase}{, {size}}{, made in {origin}}." with the article dropped when nothing follows; sentence 3 "Order online with cash on delivery anywhere in Bangladesh or buy it at Suglow's two outlets in Rangpur." Collapse double spaces; max 320 characters.
- block 2: "Q: What is {clean_name}?" newline, then "{clean_name} is {type definition or 'a ' + category lowercase + ' product'}{ from {brand}}{ in a {size} pack}{, made in {origin}}{, {audience}}. Suglow imports it directly from {SOURCES} and sells it in Bangladesh at ৳{price}."
- block 3: "Product details — " + " | ".join of present pairs in this order: Brand, Type, Size, Origin, Category, Barcode (GTIN only).
- keywords: unique, lowercase: brand, type name, clean_name, "{type name} price in bangladesh", "{clean_name} price in bangladesh", category name, "suglow".

- [ ] **Step 1: Write the failing tests** (products built like `ProductSeoTest::product()`, brand "Enchanteur", category "Skin Care", price 1290)

```php
public function test_a_full_name_yields_three_factual_blocks(): void
{
    $text = ProductSeoText::compose($product, ProductNameFacts::parse($product->name, ['Enchanteur']));
    $blocks = preg_split('/\R\s*\R/', $text['description']);
    $this->assertCount(3, $blocks);
    $this->assertSame('Enchanteur Perfumed Body Lotion 250ml (Charming) Price in Bangladesh | Suglow', $text['title']);
    $this->assertStringStartsWith('Buy Enchanteur Perfumed Body Lotion 250ml (Charming) in Bangladesh at ৳1,290.', $blocks[0]);
    $this->assertStringContainsString('made in Malaysia', $blocks[0]);
    $this->assertStringStartsWith('Q: What is Enchanteur Perfumed Body Lotion 250ml (Charming)?', $blocks[1]);
    $this->assertSame('Product details — Brand: Enchanteur | Type: Body Lotion | Size: 250ml | Origin: Malaysia | Category: Skin Care', $blocks[2]);
    $this->assertContains('body lotion price in bangladesh', $text['keywords']);
}
public function test_a_bare_name_still_yields_clean_text(): void   // 'earing jumka premium0': no 'Brand:' pair, no 'null', no double space, title ends '| Suglow', block 3 has only Category
public function test_titles_never_exceed_65_characters(): void      // 126-char Pantene name
public function test_a_valid_gtin_sku_is_listed_and_an_internal_barcode_is_not(): void
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement `ProductSeoText::compose()`** as pure string assembly over the inputs; no queries.

- [ ] **Step 4: Run the tests to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 5: The `seo:generate` command, admin/import precedence and the schedule

**Files:**
- Create: `app/Console/Commands/GenerateProductSeo.php`
- Modify: `app/Services/ProductSeoService.php:45-50` (write `generated_at => null`)
- Modify: `app/Console/Commands/ImportSeoMetadata.php:131-135` (`$attributes['generated_at'] = null`, excluded from the unchanged comparison)
- Modify: `routes/console.php:18` (add the schedule line after `seo:llms`)
- Modify: `app/Support/ScheduleFallback.php:64-69` (add the task)
- Modify: `app/Support/ProductMetaResolver.php:113` (`forget()` also forgets `suglow_product_content:{slug}`, used from Task 7 on)
- Test: `tests/Feature/SeoGenerateTest.php` (extend)

**Interfaces:**
- Consumes: Tasks 2-4; `BrandMatcher::candidates()` fed with active storefront brand names.
- Produces: artisan `seo:generate {--dry-run} {--limit=} {--force}`; description "Write generated SEO text, type and concerns for products nobody wrote SEO for". Exit 0. Prints a table: Eligible, Created, Refreshed, Unchanged, Written (kept), Typed, With concerns. `--dry-run` prints three sample titles and descriptions and writes nothing.

Behaviour: eligible = `Product::where('status', Status::ACTIVE)->storefront()->whereNotNull('slug')->where('slug', '<>', '')->with(['seo','brand','category','variations'])->orderBy('id')`, `chunkById(200)`, `--limit` caps the total. Per product: facts via `ProductNameFacts::parse($product->name, $brandNames)`; write `seo_type`/`seo_concerns` through `DB::table('products')` only when they differ; SEO row: none → `ProductSeo::create([...] + ['generated_at' => now()])`; exists with `generated_at` null → counted Written, untouched; exists with `generated_at` set → update when title/description/meta_keyword differ or `--force`, else Unchanged. `meta_keyword` is `json_encode($keywords, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)`. After the loop: `ProductMetaResolver::forget($slug)` for every touched product, `BrandMetaResolver::forget(null)`, `CategoryMetaResolver::forget()` for every category slug touched, `CachePublicResponse::flush()`. Not in `--dry-run`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_products_without_seo_get_generated_rows_and_derived_columns(): void
{
    $product = $this->product('Dot & Key Watermelon Cooling Sunscreen SPF 50 PA+++ 30 gm');
    $this->artisan('seo:generate')->assertSuccessful();
    $seo = $product->fresh()->seo;
    $this->assertNotNull($seo->generated_at);
    $this->assertStringStartsWith('Dot & Key Watermelon Cooling Sunscreen SPF 50 PA+++ 30 gm Price', $seo->title);
    $this->assertSame('sunscreen', $product->fresh()->seo_type);
    $this->assertSame(',sun-protection,', $product->fresh()->seo_concerns);
    $this->assertSame($product->updated_at->toDateTimeString(), $product->fresh()->updated_at->toDateTimeString());
}
public function test_written_rows_are_never_touched(): void            // ProductSeo with generated_at null keeps its title after a run
public function test_generated_rows_refresh_only_when_the_text_changes(): void // run, change selling_price, run: description shows new price; run again: Unchanged count 1
public function test_dry_run_writes_nothing(): void
public function test_limit_caps_the_run(): void
public function test_an_admin_save_clears_the_generated_marker(): void // call ProductSeoService::update with a ProductSeoRequest built from an array; generated_at becomes null
public function test_the_spreadsheet_import_clears_the_generated_marker(): void // existing import test style (see tests for seo:import if present, else drive ImportSeoMetadata with a temp xlsx via Maatwebsite Excel::store)
public function test_generation_is_scheduled_daily_and_as_a_fallback(): void
{
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command);
    $this->assertTrue($events->contains(fn ($c) => str_contains((string) $c, 'seo:generate')));
    $this->assertArrayHasKey('seo-generate', \App\Support\ScheduleFallback::tasks());
}
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement the command, the two precedence edits, the schedule line `Schedule::command('seo:generate')->dailyAt('02:20')->withoutOverlapping();` and the fallback task `'seo-generate' => [86400, fn () => Artisan::call('seo:generate')]`.**

- [ ] **Step 4: Run the tests, then `tests\Feature\ScheduleFallbackTest.php` and `tests\Feature\ProductSeoTest.php`, to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 6: Brand backfill on the shared matcher

**Files:**
- Modify: `app/Console/Commands/BackfillProductBrands.php` (replace `BRANDS`, `normalise()`, `matchBrand()` with `BrandMatcher`; add cache forgetting; print unmatched sample)
- Test: `tests/Feature/BrandBackfillTest.php`

**Interfaces:**
- Consumes: `BrandMatcher::candidates()`, `BrandMatcher::match()`, `BrandMatcher::KNOWN`, `BrandMatcher::ALIASES`.
- Produces: `brands:backfill {--dry-run}` unchanged in name; after a real run it calls `BrandMetaResolver::forget(null)`, `ProductMetaResolver::forget($slug)` per updated product and `CachePublicResponse::flush()`; the dry run also prints up to 30 unmatched product names under "No brand found in the name".

- [ ] **Step 1: Write the failing tests**

```php
public function test_aliases_attach_to_the_existing_brand_without_creating_a_duplicate(): void
{
    $cerave = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
    $product = $this->product('Cera Ve Foaming Cleanser 236ml', ['product_brand_id' => $this->placeholder->id]);
    $this->artisan('brands:backfill')->assertSuccessful();
    $this->assertSame($cerave->id, $product->fresh()->product_brand_id);
    $this->assertSame(1, ProductBrand::where('name', 'like', '%cera%')->count());
}
public function test_known_brands_are_created_from_the_list_only(): void   // 'Dot and Key Watermelon ...' creates 'Dot & Key' once; 'earing jumka premium0' creates nothing
public function test_products_with_a_real_brand_are_untouched(): void
public function test_dry_run_writes_nothing_and_lists_unmatched_names(): void
public function test_longest_match_wins(): void   // 'Nivea Men Dark Spot Reduction Face Wash' => 'Nivea Men' not 'Nivea'
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Refactor the command onto `BrandMatcher`** (select `slug` too so caches can be forgotten).

- [ ] **Step 4: Run the tests and `tests\Feature\ProductBrandDefaultTest.php` to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 7: Product page content for every product

**Files:**
- Create: `app/Support/ProductSeoContent.php`
- Modify: `app/Support/SeoSchema.php` (`product()`: `brand` node gains `@id`; add `additionalProperty`, `countryOfOrigin`; `productPage()`: append the FAQ node; make `shippingRate(): float` public from the private helper)
- Modify: `app/Http/Controllers/Frontend/RootController.php:353-415` (`productFacts()` returns `about`, `faqs`, `facts` from the builder; `paragraphs` = `about`)
- Modify: `app/Http/Resources/SimpleProductDetailsResource.php:37-41` (`about`, `faqs`, `facts`; `details` fallback)
- Modify: `app/Support/ProductMetaResolver.php:113` (`forget()` clears `suglow_product_content:{slug}`)
- Test: `tests/Feature/ProductSeoContentTest.php`

**Interfaces:**
- Consumes: `ProductNameFacts::parse()`, `ProductTypes::type()`, `SeoSchema::pricing()`, `SeoSchema::isInStock()`, `SeoSchema::paragraphs()`, `SeoSchema::hasRealDescription()`, `SeoSchema::fallbackDescription()`, `BrandMetaResolver::url()`, `CollectionSeo::SOURCES`, `CollectionSeo::CITIES`, `SiteSchema::PHONE_TEXT`, `CollectionSeo::faqNode()`. From Task 10 later: `CollectionMetaResolver::url()` and `forSlug()` for type/concern links (until Task 10 lands, `facts` carries type and concerns as plain text).
- Produces: `ProductSeoContent::build(Product $product): array{about: string[], faqs: array<int,array{question:string,answer:string}>, facts: array<int,array{key:string,value:string,url:?string}>}`, cached 30 minutes under `suglow_product_content:{slug}`; `ProductSeoContent::forget(string $slug)`.

FAQ wording (name = `SeoSchema::cleanName($product->name)`; price via `CollectionSeo::money()`):
1. Written block-2 question first when the SEO description has one (parse as `ProductSeoBlocks.vue` does today: block 2, "Q:" stripped).
2. "What is the price of {name} in Bangladesh?" → "{name} costs {price} at Suglow." + when on sale " That is the offer price; the regular price is {regular} and the offer ends on {d M Y}." + " Prices on suglow.com are always the current ones."
3. "Is {name} at Suglow original?" → "Yes. Suglow sells only 100% authentic products, imported directly from {SOURCES}, with its own warehouse in Kuala Lumpur."
4. "Can I buy {name} with cash on delivery?" → "Yes. Order on suglow.com and pay in cash when it arrives. Delivery costs {rate} anywhere in Bangladesh, including {CITIES}, and takes 1 to 3 days."
5. "Is {name} in stock?" → in stock: "Yes, it is in stock now and ships within a day." / out: "It is out of stock right now. Check suglow.com again or call {PHONE_TEXT} to ask when it is back."
6. size and/or origin known: "What size is {name} and where is it made?" → "{name} comes as {size} and is made in {origin}." (drop the missing half, and shorten the question to the known half).
7. type with a usage note: "How do I use a {type name lowercase}?" → the note.

Facts, in order, only when present: Brand (url brand page), Category (url `/product-category/{slug}`), Type (url when published, else null), Concerns (one row per concern), Size, Origin, Barcode (GTIN), Price ("{price}" or "{price}, regular {regular}"), Availability ("In stock"/"Out of stock"), Delivery charge ("{rate} nationwide"), Returns ("7 days, free returns").

JSON-LD: `additionalProperty` = `[{"@type":"PropertyValue","name":"Size","value":...}, ... Origin, Type]` for present ones; `countryOfOrigin` = `{"@type":"Country","name":origin}`; brand `{"@type":"Brand","@id": BrandMetaResolver::url(slug)."#brand","name":...}` when the brand has a slug; `productPage()` graph appends `CollectionSeo::faqNode($url, $faqs)`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_every_product_gets_price_original_delivery_and_stock_questions(): void
{
    $product = $this->product('Gift Hamper');   // a name no type pattern matches, so no usage question
    $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();
    $faq = $this->node($html, 'FAQPage');
    $questions = array_column($faq['mainEntity'], 'name');
    $this->assertSame(['What is the price of Gift Hamper in Bangladesh?', 'Is Gift Hamper at Suglow original?', 'Can I buy Gift Hamper with cash on delivery?', 'Is Gift Hamper in stock?'], $questions);
    $this->assertStringContainsString('Gift Hamper costs ৳1,220 at Suglow.', $faq['mainEntity'][0]['acceptedAnswer']['text']);
    $this->assertStringContainsString('Is Gift Hamper in stock?', $this->prerender($html));
}
public function test_an_offer_and_an_out_of_stock_product_are_described_truthfully(): void  // offer end date + regular price in answer; out of stock answer has no digits
public function test_a_written_question_comes_first_and_the_type_usage_note_last(): void
public function test_facts_link_brand_and_category_and_list_size_and_origin(): void   // seo_type 'body-lotion' => Type fact plain text (no collection pages yet)
public function test_the_product_graph_joins_the_brand_page(): void   // brand @id ends '/brand/carenel#brand'; additionalProperty has Size; countryOfOrigin Malaysia
public function test_the_api_carries_about_faqs_and_facts_and_details_falls_back(): void // GET /api/frontend/product/show/{slug}: about[0] is the generated/fallback paragraph; details is '<p>…</p>' when description empty
```

Add helpers `node(string $html, string $type): array` and `prerender(string $html): string` (reads the `<noscript>` block until Task 9 changes it, then `<div id="app">`).

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement the builder and the four edits.** `details` fallback: `filled($this->description) ? $this->description : '<p>' . e($about[0] ?? '') . '</p>'`.

- [ ] **Step 4: Run the tests plus `ProductSeoTest`, `SiteSchemaTest`, `LandingEventsTest`, `BootApiTest` to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 8: Product page renders the new content; rating fix

**Files:**
- Modify: `resources/js/components/frontend/product/ProductSeoBlocks.vue` (props `name`, `about`, `faqs`, `facts`; no description parsing)
- Modify: `resources/js/components/frontend/product/ProductDetailsComponent.vue:104-110` (computed `ratingValue`), `:278` (new props)
- Modify: `resources/js/languages/{en,bn,ar}.json` (`label.product_details`, `label.frequently_asked_questions`, `label.about_product` if absent)
- Test: `tests/js/productSeoBlocks.test.js`, `tests/js/productBuyNow.test.js` (add rating case)

**Interfaces:**
- Consumes: API fields `about: string[]`, `faqs: {question, answer}[]`, `facts: {key, value, url|null}[]` from Task 7.
- Produces: `ProductSeoBlocks` renders, in order: `<h2>About {name}</h2>` + one `<p>` per about paragraph; a `<dl>` of facts where a fact with a site-relative `url` renders a `<router-link>` (absolute URLs under the site origin are made relative; others are plain `<a>`); `<h2>Frequently asked questions</h2>` + one `<details>` per FAQ (first open), reusing the `cseo-*` classes from `CollectionSeoComponent.vue`. Renders nothing when all three are empty. `ProductDetailsComponent.computed.ratingValue` returns `rating_star / rating_star_count` or 0 when the count is 0, and the star component binds `:rating="ratingValue"`.

- [ ] **Step 1: Write the failing tests** (SSR style of `tests/js/heroSlider.test.js`)

```js
test('about, facts and questions render from the API fields', async () => { /* html has 'About Body lotion', '<dt', 'Brand', 'href="/brand/enchanteur"', '<details', 'Is Body lotion in stock?' */ });
test('nothing renders when the product has no content', async () => { /* html has no <section */ });
test('rating is 0 when there are no reviews', () => { assert.equal(component.computed.ratingValue.call({ product: { rating_star: 0, rating_star_count: 0 } }), 0); assert.equal(component.computed.ratingValue.call({ product: { rating_star: 9, rating_star_count: 2 } }), 4.5); });
```

- [ ] **Step 2: Run `npm test` to verify they fail**

- [ ] **Step 3: Implement the component and the computed; wire the props at line 278.**

- [ ] **Step 4: Run `npm test` to verify everything passes (119 + new)**

- [ ] **Step 5: Commit check**

---

### Task 9: Crawler content as pre-mount HTML

**Files:**
- Modify: `resources/views/master.blade.php:505-736` (the `<noscript>` block becomes `<div id="app"><div id="prerender" class="max-w-3xl mx-auto px-6 py-8 leading-relaxed text-text">…</div></div>`; headings get `text-2xl font-bold mt-6 mb-3` (h1), `text-xl font-semibold mt-6 mb-2` (h2), `font-semibold mt-4` (h3); lists `list-disc pl-6`; remove the "works best with JavaScript" paragraph; the product branch renders `about`, the facts `<dl>` and the FAQ `<h2>`/`<h3>`/`<p>` from Task 7)
- Modify: tests that read the block: `tests/Feature/ProductSeoTest.php:noscript()`, `BrandPageTest.php:60`, `CollectionSeoTest.php`, `SiteSchemaTest.php`, `ContentPageSeoTest.php`, `MetaPixelTest.php`, `BlogVideoSeoTest.php`, `ProductSeoContentTest.php` → one helper `prerender(string $html): string` that returns the text between `<div id="prerender"` and `<div id="app-end"`. The layout emits an empty `<div id="app-end"></div>` right after `#app` so the helper needs no nested-div parsing.
- Test: `tests/Feature/PrerenderTest.php`

**Interfaces:**
- Produces: every storefront page's crawler content inside `#app`; no `<noscript>` left in `master.blade.php`; a `<div id="app-end"></div>` marker after `#app` for tests.

- [ ] **Step 1: Write the failing tests**

```php
public function test_product_brand_category_pages_carry_their_content_inside_the_app_container(): void   // for each: assertStringNotContainsString('<noscript>', $html); prerender contains the h1 text
public function test_the_404_page_and_private_screens_render_only_their_own_text(): void // /no-such-page: 'Page not found' in prerender, no '<h2>About'; /account/order-history: prerender has no <h1> at all
public function test_the_homepage_prerender_lists_categories_and_brands(): void
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Move the markup and update the helpers in the seven test files.**

- [ ] **Step 4: Run the full feature suite to verify it passes**

Run: `php.bat vendor\bin\phpunit tests\Feature`
Expected: OK.

- [ ] **Step 5: Commit check**

---

### Task 10: Type and concern pages on the server

**Files:**
- Create: `app/Support/CollectionMetaResolver.php`
- Modify: `app/Support/CollectionSeo.php` (constants `TYPE = 'type'`, `CONCERN = 'concern'`; `content()` accepts `types` in `$facts` and returns `types_heading`, `types`)
- Modify: `app/Support/BrandMetaResolver.php` (`'types' => CollectionMetaResolver::typesOf($brand->id)` in the content facts; `CACHE_KEY` → `v3`)
- Modify: `app/Support/CategoryMetaResolver.php` (`'types' => CollectionMetaResolver::typesIn($categoryIds)`; cache key → `v3`)
- Modify: `routes/web.php:97-101` (two routes after `brand.show`)
- Modify: `app/Http/Controllers/Frontend/RootController.php` (`collection(string $kind, string $slug)`)
- Modify: `app/Http/Controllers/Frontend/CollectionSeoController.php` (two kinds; `types`, `types_heading` in the payload; new `index(string $kind)`)
- Modify: `routes/api.php:1053-1054` (constraint `brand|category|type|concern`; `GET /collection/{kind}` → `index`, `cache.public:300,shared`, `kind` constrained to `type|concern`)
- Modify: `app/Support/StorefrontPaths.php:26` (`INDEXED_BY_SLUG` += `product-type`, `concern`)
- Modify: `resources/views/master.blade.php` (prerender branch `@elseif (!empty($collection['name']))` mirroring the category branch, breadcrumb Home › All products › name)
- Modify: `app/Console/Commands/GenerateProductSeo.php` (call `CollectionMetaResolver::forgetAll()` after writing)
- Modify: `app/Support/ProductSeoContent.php` (Type/Concern facts link to `CollectionMetaResolver::url()` when `forSlug()` is not null)
- Test: `tests/Feature/CollectionPageTest.php`

**Interfaces:**
- Produces:
  - `CollectionMetaResolver::TYPE`, `::CONCERN`, `::MIN_PRODUCTS = 3`.
  - `CollectionMetaResolver::url(string $kind, string $slug): string` → `{app.url}/product-type/{slug}` or `/concern/{slug}`.
  - `CollectionMetaResolver::forSlug(string $kind, string $slug): ?array` with keys `kind, name, slug, title, description, keywords, image (null), url, count, price_range, products (48 samples: name,url,price), parents ([] for concern; the category hint for type when that category exists: [{name,url}]), content, robots`; null when the registry lacks the slug, when the entry's `page` flag is false, or when count < 3. Cached `suglow_collection_meta:v1:{kind}:{slug}` 30 min.
  - `CollectionMetaResolver::all(string $kind): array` published entries `[name, slug, url, count, price_range]` sorted by count desc; cached `suglow_collection_all:v1:{kind}`.
  - `CollectionMetaResolver::typesIn(array $categoryIds): array` and `typesOf(int $brandId): array` → `[name, url, count]` for published types among those products.
  - `CollectionMetaResolver::structuredData(array $meta): array` (CollectionPage, BreadcrumbList, ItemList, FAQPage like `CategoryMetaResolver::structuredData()`).
  - `CollectionMetaResolver::forgetAll(): void`.
  - Title: "{name} Price in Bangladesh | Buy Online — Suglow" (65); description via `CollectionSeo::description()`; content via `CollectionSeo::content()` with `kind` TYPE/CONCERN treated like CATEGORY, `related` = brands of those products (reuse `CategoryMetaResolver::brandsOf()` made public), `own_text` = the registry definition, `admin_text` = null.
  - Routes `collection.type` (`/product-type/{slug}`) and `collection.concern` (`/concern/{slug}`), slug `[A-Za-z0-9\-_.]+`, middleware `installed`.
  - API `GET /api/frontend/collection-seo/type/{slug}`, `/concern/{slug}`; `GET /api/frontend/collection/{kind}` → `{data: [{name, path, count}]}`.

- [ ] **Step 1: Write the failing tests** (three products with `seo_type => 'serum'`, one with `seo_concerns => ',acne,'`)

```php
public function test_a_type_with_three_products_has_a_page_with_schema_and_questions(): void // 200; title 'Serum Price in Bangladesh | Buy Online — Suglow'; graph types CollectionPage, ItemList, FAQPage; prerender lists the 3 product links
public function test_a_type_or_concern_below_three_products_is_not_found(): void  // /concern/acne 404; /product-type/toner 404; unknown slug 404
public function test_a_type_whose_topic_is_a_category_never_gets_a_page(): void   // three products with seo_type 'sunscreen': /product-type/sunscreen 404, absent from all('type'); the Type fact on those products is plain text
public function test_the_collection_seo_api_serves_type_pages_and_the_nav_api_lists_only_published_ones(): void
public function test_category_and_brand_pages_list_their_types(): void   // CollectionSeoController payload for category has types[0].name 'Serum'
public function test_the_spa_paths_are_known_to_the_server(): void      // StorefrontPaths::classify('product-type/serum') === INDEX
public function test_product_facts_link_a_published_type_and_not_an_unpublished_one(): void
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement the resolver, the routes, the controller actions, the prerender branch and the two resolver edits.**

- [ ] **Step 4: Run the tests plus `CollectionSeoTest`, `BrandPageTest`, `CategorySlugTest`, `StorefrontNotFoundTest`, `ProductSeoContentTest` to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 11: SPA listing, routes and navigation

**Files:**
- Modify: `resources/js/router/modules/frontendRoutes.js:100-110` (routes `frontend.productType` `/product-type/:typeSlug` and `frontend.concern` `/concern/:concernSlug`, component `ProductComponent`, same meta as `frontend.brand`)
- Modify: `resources/js/components/frontend/product/ProductComponent.vue:276-336, 379-400` (`productSearchForm.type`, `.concern`; `seoType` returns `'type'`/`'concern'`; `seoSlug` returns the param; heading shows the collection name from the SEO payload on those routes)
- Modify: `resources/js/components/frontend/product/CollectionSeoComponent.vue` (renders `seo.types` chips under `seo.types_heading`, same markup as related; exposes the loaded `name` via an emitted `loaded` event)
- Modify: `app/Services/ProductService.php:624-700` (`categoryWiseProducts`: `type` → `where('products.seo_type', $slug)`; `concern` → `where('products.seo_concerns', 'like', '%,' . $slug . ',%')`; slugs validated with `/^[a-z0-9-]{1,60}$/`)
- Modify: `resources/js/components/layouts/frontend/FrontendFooterComponent.vue:34-46, 225-250` (column "Shop by type" from `GET frontend/collection/type`, max 12)
- Modify: `resources/views/partials/category-links.blade.php` (second list "Shop by type" from `CollectionMetaResolver::all('type')`)
- Modify: `resources/js/languages/{en,bn,ar}.json` (`label.shop_by_type`)
- Test: `tests/Feature/CollectionPageTest.php` (listing filter), `tests/js/collectionNavigation.test.js`

**Interfaces:**
- Consumes: Task 10 APIs.
- Produces: SPA routes; `POST /api/frontend/product/category-wise-products` honours `type` and `concern`; footer and crawler link lists.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_listing_filters_by_type_and_by_concern(): void   // post with type 'serum' returns 3; with concern 'acne' returns 1; with both unknown returns 0
```
```js
test('the router knows the type and concern pages and ProductComponent reads their slugs', ...);   // routes by name; seoType/seoSlug computed with $route.params.typeSlug
test('the footer renders a Shop by type column from the collection API', ...);                      // SSR like brandNavigation.test.js with axios stubbed
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement.**

- [ ] **Step 4: Run `npm test` and `php.bat vendor\bin\phpunit tests\Feature\CollectionPageTest.php tests\Feature\StorefrontNotFoundTest.php` to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 12: Sitemap, llms.txt and IndexNow know the collections

**Files:**
- Modify: `app/Console/Commands/GenerateSitemap.php:75-82` (after brands: type then concern URLs, `weekly`, `0.8`)
- Modify: `app/Console/Commands/GenerateLlmsTxt.php` (sections "## Product types" and "## Skin and hair concerns" after Brands with "{count} products, {range}"; brand lines append " — {admin intro first sentence}" when `BrandMetaResolver` exposes `admin_intro`; Key pages adds "- [Product feed for AI agents]({site}/feeds/products.jsonl) — JSONL, one product per line, updated hourly")
- Modify: `app/Support/BrandMetaResolver.php` (`'admin_intro' => first paragraph of seo_content or null`)
- Modify: `app/Support/IndexNow.php:61-96` (full runs include `CollectionMetaResolver::all()` URLs for both kinds)
- Test: `tests/Feature/SitemapTest.php`, `tests/Feature/LlmsTxtTest.php`, `tests/Feature/IndexNowTest.php` (one test each)

- [ ] **Step 1: Write the failing tests** (`/product-type/serum` present with three products, absent with two; llms.txt has "## Product types" and the serum line; IndexNow full run contains the URL)

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement.**

- [ ] **Step 4: Run the three test files to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 13: Agent feed and robots content signals

**Files:**
- Modify: `app/Console/Commands/GenerateProductFeed.php` (write `products.jsonl` beside the RSS file in the same pass; `--path` keeps naming the XML, the JSONL sits next to it)
- Modify: `public/robots.txt` (a `Content-Signal: search=yes, ai-input=yes, ai-train=yes` line directly after every `User-agent:` line, and a comment block above the first group explaining the three signals in the site's own words)
- Test: `tests/Feature/AgentFeedTest.php`, `tests/Feature/RobotsContentSignalTest.php`

**Interfaces:**
- Produces: `public/feeds/products.jsonl`, one JSON object per line for every product that has at least one real image and a real brand (others are counted and printed as "no brand" / "no image"), fields: `item_id` (same value as the RSS `g:id`), `title`, `description` (all description blocks joined by two newlines, max 5000), `url`, `brand`, `seller_name` "Suglow", `seller_url` `{app.url}`, `image_url`, `additional_image_urls` (array), `availability` `in_stock`/`out_of_stock`, `price` "{regular with 2 decimals} BDT", `sale_price` only when on sale, `gtin` when valid, `condition` "new", `product_category` (the RSS `g:product_type` path), `size` when parsed, `is_eligible_search` true, `is_eligible_checkout` false, `shipping_price` "{rate} BDT", `accepts_returns` true, `return_deadline_in_days` 7, `review_count` and `star_rating` (two decimals) when the count is above 0.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_jsonl_feed_lists_branded_products_in_the_agent_format(): void  // run feeds:products --path=<tmp>/products.xml; read products.jsonl; one line; keys above; price '1220.00 BDT'; is_eligible_checkout false; product without brand absent
public function test_every_robots_group_carries_the_content_signal(): void            // for each 'User-agent:' line the next non-empty line is 'Content-Signal: search=yes, ai-input=yes, ai-train=yes'
```

- [ ] **Step 2: Run them to verify they fail**

- [ ] **Step 3: Implement.** Check the existing feed test (grep `feeds:products` in tests) for the fixture style and reuse it.

- [ ] **Step 4: Run the tests plus the existing feed test to verify they pass**

- [ ] **Step 5: Commit check**

---

### Task 14: Whole-tree verification, build, release and hand-off

**Files:**
- Create: `DEPLOY-SEO-GEO-2026-10-23.md`
- Produce: `suglow-SEO-GEO-2026-10-23.zip`

- [ ] **Step 1: Run every test**

Run: `npm test` then `php.bat vendor\bin\phpunit` (full suite, config uncached, no Vite dev server running).
Expected: all pass; record the counts.

- [ ] **Step 2: Build**

Run: `npm run build`. Expected: exit 0; note the new `app-*.js` name.

- [ ] **Step 3: Measure first paint and layout shift**

Read `%TEMP%/suglow-fcp/ab.mjs` to learn its interface. Record the live product, brand and category page numbers now (the "before"). The "after" is measured on the live site in the post-deploy checks; the hand-off states that a CLS above 0.1 on any of the three pages means reverting Task 9 (`master.blade.php` only) and redeploying.

- [ ] **Step 4: Zip and verify**

Run: `powershell -NoProfile -ExecutionPolicy Bypass -File make-zip.ps1 -Name SEO-GEO-2026-10-23 -AppOnly -Extra DEPLOY-SEO-GEO-2026-10-23.md`, then `scripts/test-release.ps1 -Archive suglow-SEO-GEO-2026-10-23.zip` and the central-directory check script in `%TEMP%/suglow-zipcheck.mjs`. Expected: both pass, zero backslash paths, every shipped file identical to the tree. Check `git status --short` first and list in the note anything another session left uncommitted.

- [ ] **Step 5: Write the hand-off note** with: what ships; the one-click line and the line-by-line block (unzip, dump-autoload, optimize:clear, `migrate --force` after a phpMyAdmin export, route:cache, view:cache, up); then the content run: `php artisan brands:backfill --dry-run`, review, `php artisan brands:backfill`, `php artisan seo:generate --dry-run`, review, `php artisan seo:generate`, `php artisan seo:llms`, `php artisan sitemap:generate`, `php artisan feeds:products`, `php artisan indexnow:submit --all`; post-deploy checks (live bundle name, admin route 401, `/product-type/serum` 200, `/feeds/products.jsonl` first line, `/llms.txt` has "## Product types", `/robots.txt` has `Content-Signal`, CLS measurement, a product page with "Frequently asked questions"); and the owner's list (unmatched brand names from the dry run, the "Pics" unit, products without photos). Paste the command blocks in the chat reply as well.
