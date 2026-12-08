# Rangpur and Korean-skincare answer pages — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give suglow.com the pages, schema and llms.txt lines that answer "Korean cosmetics in Bangladesh / Rangpur" and "cosmetics shop in Rangpur" directly, built from live data.

**Architecture:** A brand-origin registry feeds the existing `seo:generate` pipeline (new derived column `products.seo_origin`), which feeds a new `ORIGIN` kind of `CollectionMetaResolver` page (`/korean-skincare`). A code registry of the two Rangpur outlets feeds `SiteSchema`, a new `/stores` page (server pre-mount block + JSON API + Vue screen) and `llms.txt`. Everything reuses `CollectionSeo` for intro/FAQ text and the shell's pre-mount block for crawlers.

**Tech Stack:** Laravel 11 (PHP 8.2), PHPUnit on in-memory sqlite, Vue 3 + Vuex + vue-router, Vite, node:test.

**Spec:** `docs/superpowers/specs/2026-10-30-rangpur-korean-answer-pages-design.md`

## Global Constraints

- Main checkout `E:\suglow-web\miakebd`, no worktree, never `git commit` (the owner commits).
- No writing artisan command locally (`.env` is production). PHP tests: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"`, only while `bootstrap/cache/config.php` is absent. Another session's Vite dev server is running (`public/hot`): the full suite needs `LARAVEL_STORAGE_PATH` pointed at a temp storage tree.
- sqlite + MySQL portable SQL; `seo_origin` is a plain indexed `string(2)`.
- No new Composer or npm package.
- New SPA paths get explicit web routes declared before the fallback.
- Derived columns are written with `DB::table()->update()`; caches are versioned keys forgotten by `seo:generate`.
- Copy fixed by the spec: page titles, H1s and FAQ questions listed in spec §3–§5.

## Review Focus

1. A Korean-brand product whose name also says "Made in Malaysia" must keep Malaysia (the name wins over the brand). Pinned in Task 1.
2. With fewer than three Korean products the page, its sitemap line, its footer link and its llms.txt section must all be absent, and `/japanese-skincare` must 404 independently. Pinned in Task 3 and Task 6.
3. The homepage FAQ answers must read identically in the JSON-LD and the visible block, including the brand phrase, when the catalogue has no Korean brand at all (no empty "such as"). Pinned in Task 4.
4. `/stores` must render fully with an empty catalogue (no Korean brands, no categories) and never list a brand with zero storefront products. Pinned in Task 5.
5. The `origin` listing filter must list nothing (not everything) for a slug that is not a slug, and must count as a filter for the search log. Pinned in Task 3.

---

### Task 1: Brand origin registry

**Files:**
- Create: `app/Support/BrandOrigins.php`
- Test: `tests/Unit/BrandOriginsTest.php`

**Interfaces (produces):**
- `BrandOrigins::ofBrand(?string $name): ?string` → country code or null.
- `BrandOrigins::codeFor(?string $label): ?string` ("Korea", "South Korea" → "KR").
- `BrandOrigins::label(string $code): ?string` ("KR" → "South Korea").
- `BrandOrigins::enrich(array $facts, ?string $brandRowName): array` — fills `origin` from `$facts['brand']` or the brand row when null.
- `BrandOrigins::codeOf(array $facts): ?string` — the code for the (possibly enriched) origin label.
- `BrandOrigins::pages(): array<string,array{code,name,country,adjective,title_tail}>` keyed by URL slug (`korean-skincare`, `japanese-skincare`).

- [ ] Test: `ofBrand('COSRX')`, `('Cosrx')`, `('beauty of joseon')`, `('Dr. althea')`, `('SKIN1004')` → `KR`; `('Skin Aqua')` → `JP`; `('Nivea')` → `DE`; `('No Brand')`, `(null)` → null; `codeFor('Korea')` and `('South Korea')` → `KR`; `enrich(['brand' => 'Cosrx', 'origin' => null], null)['origin']` → `South Korea`; `enrich(['brand' => 'Cosrx', 'origin' => 'Malaysia'], null)['origin']` stays `Malaysia`; `enrich(['brand' => null, 'origin' => null], 'Anua')['origin']` → `South Korea`; `array_keys(pages())` → `['korean-skincare', 'japanese-skincare']`.
- [ ] Run: `phpunit tests\Unit\BrandOriginsTest.php` → fails (class missing).
- [ ] Implement the registry (lists in the spec; normalise through `BrandMatcher::normalise` and resolve `BrandMatcher::ALIASES` first).
- [ ] Run again → passes.

### Task 2: `products.seo_origin` and the generator

**Files:**
- Create: `database/migrations/2026_10_30_000001_add_seo_origin_to_products_table.php`
- Modify: `app/Models/Product.php` (fillable), `app/Console/Commands/GenerateProductSeo.php`, `app/Support/ProductSeoContent.php` (`nameFacts()` enriches)
- Test: `tests/Feature/SeoGenerateTest.php`, `tests/Feature/ProductSeoContentTest.php`

- [ ] Tests: generator writes `seo_origin = 'KR'` for "COSRX Snail Mucin Essence 100ml" (brand row Cosrx), `'MY'` for "... Made in Malaysia" under brand Cosrx, null for an unbranded unknown name; `updated_at` untouched; a COSRX product's fact table has `Origin: South Korea` and its JSON-LD `countryOfOrigin` is South Korea; a name-stated "Made in Korea" still reads `Korea` (existing test).
- [ ] Run → fail. Implement: migration like `2026_10_23_000002`; generator enriches facts (`BrandOrigins::enrich($facts, $product->brand?->name)`) before text generation and includes `seo_origin` in the derived-column compare/update; `ProductSeoContent::nameFacts()` enriches the same way.
- [ ] Run `SeoGenerateTest`, `ProductSeoContentTest`, `ProductSeoTextTest` → pass.

### Task 3: Origin collection pages

**Files:**
- Modify: `app/Support/CollectionMetaResolver.php` (kind `ORIGIN = 'origin'`), `app/Support/CollectionSeo.php` (`ORIGIN` kind, `sources` fact), `routes/web.php`, `app/Http/Controllers/Frontend/RootController.php` (`collectionOrigin`), `app/Services/ProductService.php` (`origin` filter + `unfilteredSearch`), `app/Http/Controllers/Frontend/CollectionSeoController.php`, `routes/api.php` (where lists), `resources/js/router/modules/frontendRoutes.js`, `resources/js/components/frontend/product/ProductComponent.vue`
- Test: `tests/Feature/OriginPageTest.php`

**Interfaces:**
- `CollectionMetaResolver::ORIGIN`; `registry(ORIGIN)` = `BrandOrigins::pages()`; `url(ORIGIN, $slug)` = `{site}/{slug}`; `forSlug`, `all`, `structuredData`, `forgetAll` cover it.
- Listing API: `origin` request key (slug); `GET /api/frontend/collection-seo/origin/{slug}`; `GET /api/frontend/collection/origin`.
- Vue: routes `/korean-skincare` and `/japanese-skincare` → `ProductComponent` with `meta.originSlug`; `seoType` returns `"origin"`.

- [ ] Tests: three products with `seo_origin KR` → `GET /korean-skincare` 200, `<title>Korean Skincare Price in Bangladesh | Authentic K-Beauty — Suglow</title>`, canonical, `<h1>Korean Skincare Price in Bangladesh</h1>`, the three product links, FAQ "Where can I buy Korean Skincare in Rangpur?" and the authenticity answer containing "imported directly from South Korea"; CollectionPage/ItemList/BreadcrumbList/FAQPage nodes; two products → 404; `/japanese-skincare` 404 while only KR products exist; `postJson category-wise-products {origin: 'korean-skincare'}` returns 3, `{origin: 'korean-skincare', type: 'serum'}` narrows, `{origin: 'not a slug!'}` returns 0; `GET /api/frontend/collection/origin` lists the page; `GET /api/frontend/collection-seo/origin/korean-skincare` has `name` and `faqs`.
- [ ] Run → fail. Implement.
- [ ] Run `OriginPageTest`, `CollectionPageTest`, `CollectionSeoTest`, `StorefrontNotFoundTest`, `tests/js/collectionNavigation.test.js` → pass.

### Task 4: Stores registry, site schema and homepage

**Files:**
- Create: `app/Support/Stores.php`
- Modify: `app/Support/SiteSchema.php`, `resources/views/master.blade.php` (homepage head copy + pre-mount block)
- Test: `tests/Feature/SiteSchemaTest.php`

**Interfaces:**
- `Stores::all(): array<string,array{id,name,short,street,locality,region,postal_code,country,latitude,longitude,maps_url,landmark,anchor}>`; `Stores::koreanBrands(int $limit = 8): array<int,array{name,url,count}>` (cached, from `seo_origin = 'KR'`); `Stores::koreanBrandPhrase(): string` ("brands such as COSRX, Anua and Beauty of Joseon" or "" when none).
- `SiteSchema::storeNode(array $store, string $siteUrl, string $brandImage): array` (public, reused by the stores page).

- [ ] Tests: homepage Store node `#store-prime` has `geo` latitude 25.7466 / longitude 89.2265, `hasMap`, `address.postalCode 5400`, no `openingHoursSpecification`; Organization has `knowsAbout` containing "Korean skincare", `areaServed` containing a City named Rangpur, `location` with both store ids; FAQ "Where can I buy authentic Korean cosmetics in Rangpur?" and "Why do shoppers choose Suglow for authentic cosmetics in Bangladesh?" present and their answers appear in the visible block; with a KR brand in the catalogue the answer names it; `<title>` is the new homepage title; the block links `/korean-skincare` and `/stores`.
- [ ] Run → fail. Implement.
- [ ] Run `SiteSchemaTest`, `HomepageIntroSettingTest`, `PageDescriptionCountriesTest` → pass.

### Task 5: `/stores` page

**Files:**
- Create: `app/Support/StoresPage.php`, `app/Http/Controllers/Frontend/StoresController.php`, `resources/js/components/frontend/stores/StoresComponent.vue`
- Modify: `routes/web.php`, `routes/api.php`, `app/Http/Controllers/Frontend/RootController.php` (`stores()`), `resources/views/master.blade.php` (`$storesPage` branch), `resources/js/router/modules/frontendRoutes.js`, `resources/js/components/layouts/frontend/FrontendFooterComponent.vue`, `resources/js/languages/{en,bn,ar}.json`
- Test: `tests/Feature/StoresPageTest.php`, `tests/js/storesPage.test.js`

**Interfaces:**
- `StoresPage::build(): array{title,description,url,heading,intro: string[],stores: array,brands: array,categories: array,faqs: array}` cached 30 min (`suglow_stores_page:v1`), forgotten in `CollectionMetaResolver::forgetAll()`.
- `StoresPage::structuredData(array $page): array` — WebPage, BreadcrumbList, ItemList of the Store nodes, FAQPage.
- `GET /api/frontend/stores` → `['data' => StoresPage::build()]` with site-relative brand paths.

- [ ] Tests: `GET /stores` 200, title, canonical, H1 "Suglow stores in Rangpur", both street addresses, phone link, both `maps_url`s, FAQ "Which is the best place to buy Korean cosmetics in Rangpur?" whose answer names the KR brand from the fixture, Store nodes with the homepage `@id`s, FAQPage; with an empty catalogue still 200 with no brand list; `GET /api/frontend/stores` returns stores and faqs; sitemap has `/stores`; JS: the component renders two store cards and the FAQ from a fake API answer.
- [ ] Run → fail. Implement.
- [ ] Run `StoresPageTest`, `StorefrontNotFoundTest`, `npm test` → pass.

### Task 6: llms.txt, sitemap, IndexNow, footer

**Files:**
- Modify: `app/Console/Commands/GenerateLlmsTxt.php`, `app/Console/Commands/GenerateSitemap.php`, `app/Support/IndexNow.php`, `resources/js/components/layouts/frontend/FrontendFooterComponent.vue`
- Test: `tests/Feature/LlmsTxtTest.php`, `tests/Feature/SitemapTest.php`

- [ ] Tests: llms.txt has "## Korean skincare (K-beauty)" with the brand line and the page link when three KR products exist, "## Stores in Rangpur" with `/stores` always, "## Why Suglow", and the questions "Where is the best place to buy Korean cosmetics in Rangpur?" and "Is Suglow a trusted shop for authentic cosmetics in Bangladesh?"; the existing policy-section assertions still hold; sitemap lists `/korean-skincare` only when published and `/stores` always; `IndexNow::urls(null)` contains both.
- [ ] Run → fail. Implement (origin pages join the type/concern loops; footer "Shop by type" appends the origin pages first).
- [ ] Run `LlmsTxtTest`, `SitemapTest`, `IndexNow` tests → pass.

### Task 7: Verification and hand-off

- [ ] `npm test`; full PHPUnit with `LARAVEL_STORAGE_PATH` temp tree; `npm run build` after the suite.
- [ ] `make-zip.ps1 -Name RANGPUR-KOREAN-2026-10-30 -Extra @('DEPLOY-RANGPUR-KOREAN-2026-10-30.md')`, `scripts/test-release.ps1`, central-directory check.
- [ ] Hand-off (Bengali): migration + `seo:generate` + `seo:llms` + `sitemap:generate` + `indexnow:submit --all`; note that the zip also carries the undeployed POS-BRANCH work (its migration); post-deploy checks (`/korean-skincare`, `/stores`, `/llms.txt`); the off-site checklist (Google Business Profile ×2, reviews, Facebook About, Bing Places); the owner inputs still wanted (hours).
