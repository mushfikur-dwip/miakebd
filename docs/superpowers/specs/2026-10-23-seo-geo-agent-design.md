# Product, brand and category SEO, GEO and agent readiness — design

Date: 2026-10-23. Status: draft for approval.

## Intent

Make suglow.com's product, brand and category pages rank better in Google,
get quoted by answer engines (ChatGPT, Perplexity, Google AI Overviews,
Bing/Copilot), and be readable by AI shopping agents. The markup layer is
already strong (see the audit below); the weak point is that roughly 60% of
product pages, the newer ones, have no description, no brand and often no
photo, so there is nothing for anyone to rank or quote. The work therefore
has two halves: generate the missing content from product names and live
facts on the server, and improve what the code renders and publishes for
every page.

## Audit of the live site (2026-10-23)

Already in place: server-rendered title, description, canonical and hreflang
on every page; Product + Offer + shipping + return + BreadcrumbList JSON-LD on
product pages; CollectionPage + ItemList + FAQPage built from live prices and
best sellers on brand and category pages (`App\Support\CollectionSeo`);
sitemap with images; IndexNow; generated `llms.txt`; Google/Meta RSS product
feed; `robots.txt` that admits the AI crawlers.

| Gap | Measured |
| --- | --- |
| Newer product pages with only the generic auto description | 26 of 38 sampled |
| Product pages with no photo | 24 of 38 sampled |
| Products attached to a real brand page | 351 of 1,379 |
| Brand pages holding 1 or 2 products | 45 of 78 |
| Products in the shopping feed | 491 of 1,379 |
| Words an AI reader (r.jina.ai) extracts from a product page | about 170 |
| Sub-category pages under Skin Care (637 products) | 2 |

Other findings: product pages carry no FAQ unless the 2025 spreadsheet import
supplied a three-block description; the crawler-only content lives inside
`<noscript>`, which Readability-style extractors drop; a product with no
reviews renders "Rated NaN stars"; the unit for many products reads "Pics";
search terms such as "serum price in Bangladesh" have no landing page.

## Goals

1. Every active storefront product has a title, a meta description, an about
   paragraph, a question-and-answer block and a fact table, in the HTML, in
   the rendered page and in the structured data, whether or not anyone wrote
   it by hand.
2. Products carry their real brand wherever the name states one, so brand
   pages fill up and product markup links to them.
3. Landing pages exist for product types (serum, toner, face wash, body
   lotion, shampoo, lipstick, perfume ...) and skin/hair concerns (acne,
   brightening, anti-aging, dry skin, hair fall ...), with the same price
   range, best sellers and FAQ treatment brand and category pages have.
4. The content a crawler or agent reads is real HTML, not a noscript block.
5. Agents get a machine-readable catalogue (JSON feed), a fuller `llms.txt`
   and explicit robots content signals.
6. Hand-written content always wins over generated content, and generated
   content refreshes itself as prices, stock and the catalogue change.

## Non-goals

- Writing marketing prose with an LLM (approach B or C below). The generator
  states only facts from the name and the database.
- Photographs. Code cannot produce them; the owner must upload them.
- Fixing catalogue data such as brand-name typos or the "Pics" unit. They
  are listed for the owner in the hand-off, not changed by code.
- Bengali content. The storefront's content language is English.
- A new admin UI. The existing product SEO editor, brand and category SEO
  fields and the product form remain the way to override generated text.
- Reviews, points, product questions or any feature from the Shajgoj
  comparison that is not about search and answer engines.

## Anti-goals (what would make this a failure even if it works)

- Invented claims: ingredients, benefits, skin-type suitability or usage
  that the product name does not state. Answer engines quote them and the
  shop is liable for them.
- Overwriting text a person wrote, in the SEO table or in the product
  description.
- Duplicate or near-empty landing pages (a type page with two products is
  worse than none).
- Markup that disagrees with the visible page (price, stock, FAQ text).
- Anything run against the live database from a developer machine.

## Constraints

- The local `.env` points at the production database; no artisan command
  that writes may run here. Generation runs on the host over SSH and is
  scheduled there.
- PHPUnit uses in-memory sqlite; every query must be portable (no MySQL-only
  JSON functions).
- The host lacks the sodium extension, so no new Composer package.
- New storefront URLs must be registered in `App\Support\StorefrontPaths`
  and the Vue router (a test enforces it).
- Caches: resolver caches are versioned keys and must be forgotten when the
  generator or backfill writes.
- Deploy ships as a verified zip with migrations run by hand.

## Approaches considered for the content half

**A. Rule-written on the server (chosen).** An artisan command parses each
bare product's name (brand, size, variant, origin, product type) and combines
it with live facts (price, category, stock, delivery, cash on delivery,
outlets) to write the SEO row. Factual, consistent, free, repeatable,
testable; formulaic prose.

**B. AI-written through a spreadsheet.** Export bare products, write copy with
the installed cosmetics SEO skill, import with `seo:import`. Richer prose,
but ~800 products is many batches, each claim needs checking, and new
products go bare again until someone repeats it.

**C. AI-written on the server via the Claude API.** Best text; needs an API
key on the host, per-run cost, and a review queue before publishing.

A was picked on 2026-10-23. B and C can later layer prose on top, because
written text already outranks generated text everywhere in the code.

## The design

### 1. Product name facts (`App\Support\ProductNameFacts`)

A pure parser, `parse(string $name): array`, returning: `brand` (matched
against the brand registry below, longest match first, aliases honoured),
`size` (number + unit: ml, g, gm, kg, pcs, pieces, pairs; "2x50ml" kept as
written), `origin` ("Made in Malaysia" and similar), `variant` (text in
parentheses or after a dash that is not a size), `type` and `concerns`
(from the registry in section 2), and `cleanName` (the name with the
"Made in X" tail and doubled spaces removed). Deterministic; covered by a
table test of real catalogue names.

### 2. Product type and concern registry (`App\Support\ProductTypes`)

One source for the generator, the landing pages, the fact table and the
navigation. Each entry: slug, display name, parent category hint, keyword
patterns (word-boundary, case-insensitive, ordered so specific entries win:
"lip balm" before "balm", "sunscreen" before "cream", "face wash" before
"wash"), a one-line definition ("a leave-on treatment applied after toner"),
and an optional generic usage note. Usage notes are general product-category
guidance only (apply sunscreen before sun exposure and reapply), never a
claim about a specific product. Concerns are a second list with the same
shape (acne, brightening, anti-aging, hydration/dry skin, oil control, dark
spots, sensitive skin, hair fall, dandruff). The initial lists cover the
types visible in the catalogue; the builder may extend them.

Storage: two nullable, indexed columns on `products`: `seo_type` (string
slug) and `seo_concerns` (comma-delimited slugs with leading and trailing
commas, so a LIKE on ",acne," is portable across MySQL and sqlite). Both
are derived data written by the generator and may be rerun at any time.

### 3. The generator (`php artisan seo:generate`)

Eligible products: active, not POS-only, with a slug. For each one it writes
`products.seo_type` and `products.seo_concerns`, and, when the product has
no SEO row or its row is generated, a `product_seos` row with:

- `title`: "{cleanName} Price in Bangladesh | Suglow", trimmed to 65
  characters on a word boundary.
- `description`, in the existing three-block convention so every current
  reader (`ProductMetaResolver::firstBlock`, `ProductSeoBlocks.vue`,
  `SeoSchema::paragraphs`) keeps working:
  1. About paragraph, 2-3 sentences, first sentence fit for a meta
     description: price, brand, type, size, origin, category, authenticity,
     delivery. Only facts present in the name or the database appear.
  2. "Q: What is {cleanName}?" and a one-paragraph answer from the type
     definition, brand, size, origin and any audience the name states
     ("for oily skin").
  3. "Product details — Brand: X | Type: Y | Size: Z | Origin: ... |
     Category: ... | Barcode: ..." with only the keys that have values.
- `meta_keyword`: brand, type, cleanName, "{type} price in bangladesh",
  category, "suglow", as a JSON list (the column's format).
- `generated_at = now()`.

A new nullable `generated_at` timestamp on `product_seos` marks generated
rows. `ProductSeoService` (admin editor) and `seo:import` set it to null on
every write, so a human edit is never regenerated. Flags: `--dry-run`
(report counts and a sample), `--limit=N`, `--force` (regenerate generated
rows even if unchanged; the default refreshes generated rows only when the
text differs). After writing it forgets the product, brand, category and
collection resolver caches it touched. Scheduled daily at 02:20 in
`routes/console.php` and as a `ScheduleFallback` task so new products are
covered without anyone remembering.

Generated prose goes nowhere near `products.description`. The product API's
`details` field falls back to the about paragraph when the product has no
description, so the "Product Details" tab is never empty.

### 4. Brand assignment (`php artisan brands:backfill`, extended)

Candidates are the active non-placeholder rows in `product_brands` plus a
built-in list of brands seen in the catalogue, with an alias map (CeraVe /
Cera Ve, Dot & Key / Dot and Key, Pond's / Ponds, L'Oreal / Loreal, iUNIK /
I'Unik, Beauty of Joseon, Some By Mi, Head & Shoulders ...). A product is
attached when its name contains a candidate as whole words, longest match
first; products already on a real brand are untouched. New brand rows are
created only from the built-in list, never from arbitrary words. `--dry-run`
prints what would be attached and created; the real run forgets the brand
and product caches and prints the same table. The command is run once on
deploy and again whenever the list grows; it is not scheduled.

### 5. Product page content for every product (`App\Support\ProductSeoContent`)

Built at request time from live data, cached with the product meta:

- `about`: the written description's paragraphs, else the generated about
  paragraph, else today's fallback sentence.
- `faqs`: price (with regular price and offer end when on sale), original
  (the shop's site-wide sourcing claim, as `CollectionSeo` already states
  it), cash on delivery and delivery time with the configured rate, stock
  ("in stock now" or "out of stock", without a count, so the answer does
  not go stale in caches), size and origin when parsed, and the type's
  generic usage note when a type is known. The written block-2 question is
  kept first when present. Five to seven questions.
- `facts`: brand (linked to its brand page), category (linked), type and
  concerns (linked only when their landing page is published, otherwise
  plain text), size, origin, barcode/GTIN, price, availability, delivery
  charge, return window.

Published three ways, from the one array: the pre-mount HTML (section 6),
the product API (`SimpleProductDetailsResource` gains `about`, `faqs`,
`facts`; `ProductSeoBlocks.vue` renders them instead of parsing the
description itself), and the JSON-LD (`FAQPage` node in the product graph;
`Product.additionalProperty` for size, origin and type; `countryOfOrigin`
when origin is known; `brand` as `{ "@id": "/brand/{slug}#brand" }` plus the
name, so the product graph joins the brand page graph).

### 6. Crawler content as real HTML

The content now inside `<noscript>` moves into `<div id="app">` as ordinary
markup, styled with the Tailwind classes already loaded, so a crawler or
extractor that ignores noscript reads it and a visitor sees the page's text
during the second before the bundle runs. Vue 3's `mount()` empties the
container before rendering, so nothing double-renders. The noscript wrapper
is dropped. The first-paint harness in `%TEMP%/suglow-fcp` is run before
and after on a product, brand and category page to confirm first paint does
not regress and layout shift stays under 0.1.

### 7. Type and concern landing pages

- URLs: `/product-type/{slug}` and `/concern/{slug}`, resolved by one
  `CollectionMetaResolver` (kind, slug) that mirrors `BrandMetaResolver`:
  count, sample products, price range, best sellers, brands, parent
  category, FAQ via `CollectionSeo::content()` with new per-kind wording
  ("Which serums does Suglow sell?", "Which brands make a serum at
  Suglow?"). Pages with fewer than three products answer 404 and are left
  out of the sitemap, llms.txt and navigation; the threshold is one
  constant.
- Server: routes in `routes/web.php`, `RootController::collection()`,
  JSON-LD (CollectionPage, ItemList, BreadcrumbList, FAQPage), pre-mount
  HTML, `StorefrontPaths`.
- Listing API: the storefront product list accepts `type` and `concern`
  and filters on the two columns. `/api/frontend/collection-seo/{kind}/{slug}`
  accepts the two new kinds.
- SPA: routes and a listing component that reuses the category listing with
  the new filter; `CollectionSeoComponent` under the grid as on brand pages.
- Links: category pages list the types inside them ("Shop Skin Care by
  type"); brand pages list the types the brand sells; product fact tables
  link type and concerns; the footer gets a "Shop by type" column of the
  twelve biggest types; `category-links.blade.php` gains the same for
  crawlers.
- Sitemap and `llms.txt` gain "Product types" and "Concerns" sections with
  counts and price ranges; IndexNow picks the URLs up from the sitemap.

### 8. Agent-facing files

- `public/feeds/products.json`, written by `feeds:products` beside the RSS
  feed from the same helpers: one object per product with id, title,
  description (all blocks), link, image links, brand, GTIN, price, sale
  price and dates, availability, type, concerns, category path, seller name
  and URL, return window, delivery charge and time, `enable_search: true`,
  `enable_checkout: false`. Field names follow the OpenAI agentic-commerce
  product feed specification; the builder verifies them against the
  published spec at build time and documents any deviation in the file's
  header object. Linked from `llms.txt`.
- `llms.txt`: adds the type and concern sections, the JSON feed, and, for
  each brand, its admin-written intro when one exists.
- `robots.txt`: `Content-Signal: search=yes, ai-input=yes, ai-train=yes` in
  the `*` group and each named AI group, matching the existing opt-in
  comment.

### 9. Small fixes carried along

- "Rated NaN stars": the star component receives 0 when the review count is
  0 (`ProductDetailsComponent.vue` line 107).
- `SeoSchema::product()` brand node gets the `@id` link (section 5).
- Thin brand pages stay indexed; the backfill is expected to fill most of
  them. Revisit after the first live run.

### 10. Data changes and deploy sequence

Migrations: `product_seos.generated_at` (nullable timestamp);
`products.seo_type` (string 60, nullable, index) and `products.seo_concerns`
(string 255, nullable). Both additive.

On the host, after the usual zip steps and `php artisan migrate --force`:
`brands:backfill --dry-run`, review, `brands:backfill`; `seo:generate
--dry-run`, review, `seo:generate`; then `seo:llms`, `sitemap:generate`,
`feeds:products`, `indexnow:submit --all`, `optimize:clear`. The hand-off
lists the catalogue issues the dry runs expose (unmatched brand names, the
"Pics" unit, products without photos) for the owner.

### 11. Tests

PHPUnit (sqlite): name-facts table test over real catalogue names; type and
concern matching precedence; generator writes, skips written rows, respects
`--dry-run`, refreshes only changed generated rows, forgets caches; admin
save and import clear `generated_at`; backfill matching, aliases, longest
match, dry run, never creates a brand outside the list; product content
(about fallback order, FAQ set, facts, API fields, JSON-LD FAQPage and
additionalProperty, brand @id); pre-mount HTML present and noscript absent
on product, brand, category and 404 pages; collection pages (200 with three
or more products, 404 below, schema, sitemap, llms, StorefrontPaths, listing
filter); JSON feed shape and exclusions; robots Content-Signal lines. Node
tests: `ProductSeoBlocks` rendering from API fields, rating 0 when no
reviews, new SPA routes present.

## Left to the builder

The exact keyword lists and alias map; the wording of generated sentences
within the rules above; CSS of the pre-mount block; the listing component's
name and file layout; the JSON feed field verification; which twelve types
the footer shows (by live count); how the generator batches its queries.
