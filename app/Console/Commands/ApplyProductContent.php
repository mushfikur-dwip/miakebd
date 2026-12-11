<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductSeo;
use App\Models\ProductTag;
use App\Models\SlugRedirect;
use App\Support\BrandMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\ProductMetaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Applies a checked batch of catalogue corrections and product page text.
 *
 * In November 2026 about 1,100 products had a misspelt or half-typed name
 * ("Dove softtening dydration ... 1l"), brand names were stored as "HIMALOYA"
 * and "listering", and roughly 1,150 product pages had no description at all,
 * so Google had nothing to rank. Every name was checked by hand, every
 * description was written after reading the product's own pages on the web,
 * and the result reaches the server as one JSON file
 * (storage/app/product-content/content.json). This command writes it in.
 * A second file of the same kind (rewrite.json, handed over with --file=)
 * followed: researched text for the products that already had a description.
 *
 * What it refuses to do, because the catalogue is edited every day:
 *  - rename a product whose name is no longer the one that was checked;
 *  - replace a description or SEO text somebody wrote by hand - unless the
 *    row was researched to replace exactly that description and it is still
 *    the one that was read (its "replaces" fingerprints), or --overwrite;
 *  - leave a renamed product's old address dead: the old one answers 301
 *    (App\Support\MovedProduct).
 *
 * Everything it changes is first written to a backup file beside the content
 * file; --revert=<that file> puts it all back. Safe to run twice: the second
 * run finds nothing left to do.
 */
class ApplyProductContent extends Command
{
    protected $signature = 'products:apply-content
        {--file= : The content file (default storage/app/product-content/content.json)}
        {--dry-run : List what would change without changing anything}
        {--overwrite : Also replace descriptions and SEO text somebody wrote by hand}
        {--revert= : Undo an earlier run from the backup file it wrote}';

    protected $description = 'Apply checked name corrections, descriptions, SEO text and tags to products';

    /** @var array<string,int> */
    private array $counts = [];

    public function handle(): int
    {
        // One instance can serve several runs in a process (two files, a test).
        $this->counts = [];

        if (filled($this->option('revert'))) {
            return $this->revert((string) $this->option('revert'));
        }

        $file = $this->option('file') ?: storage_path('app/product-content/content.json');
        if (!is_file($file)) {
            $this->error("No content file at {$file}. Unzip the content zip into storage/app first.");

            return self::FAILURE;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['products'] ?? null)) {
            $this->error("{$file} is not a product content file.");

            return self::FAILURE;
        }

        $dry       = (bool) $this->option('dry-run');
        $overwrite = (bool) $this->option('overwrite');
        $backup    = ['version' => 1, 'made_at' => now()->toIso8601String(), 'brands' => [], 'products' => []];
        $slugs     = [];
        $brandSlugs = [];
        $failed    = 0;

        foreach (($data['brands'] ?? []) as $row) {
            try {
                [$message, $entry, $touched] = $dry
                    ? $this->brand((array) $row, true)
                    : DB::transaction(fn () => $this->brand((array) $row, false));
            } catch (\Throwable $e) {
                $failed++;
                [$message, $entry, $touched] = ['failed - ' . Str::limit($e->getMessage(), 160), null, []];
            }
            if ($entry !== null) {
                $backup['brands'][] = $entry;
            }
            $brandSlugs = array_merge($brandSlugs, $touched);
            if ($message !== null) {
                $this->line('brand ' . ($row['id'] ?? '?') . '  ' . $message);
            }
        }

        $total = count($data['products']);
        foreach ($data['products'] as $i => $row) {
            try {
                [$message, $entry, $touched] = $dry
                    ? $this->product((array) $row, true, $overwrite)
                    : DB::transaction(fn () => $this->product((array) $row, false, $overwrite));
            } catch (\Throwable $e) {
                $failed++;
                [$message, $entry, $touched] = ['failed - ' . Str::limit($e->getMessage(), 160), null, []];
            }
            if ($entry !== null) {
                $backup['products'][] = $entry;
            }
            $slugs = array_merge($slugs, $touched);
            if ($message !== null) {
                $this->line(sprintf('[%d/%d] %s  %s', $i + 1, $total, $row['id'] ?? '?', $message));
            }
        }

        $changed = count($backup['brands']) + count($backup['products']);

        if (!$dry && $changed > 0) {
            // Named after the file it undoes (content.json keeps the plain
            // name its deploy note gives): two files are applied one after
            // the other, and --revert must be handed the right backup.
            $stem = Str::slug(pathinfo($file, PATHINFO_FILENAME));
            $path = dirname($file) . '/backup-' . (in_array($stem, ['', 'content'], true) ? '' : $stem . '-') . date('Ymd-His') . '.json';
            File::put($path, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->forgetCaches($slugs, $brandSlugs);
            $this->line("Backup of what was replaced: {$path}");
        }

        ksort($this->counts);
        foreach ($this->counts as $label => $n) {
            $this->line(sprintf('  %-34s %d', $label, $n));
        }
        $this->info(($dry ? 'Dry run - nothing changed. ' : '') . $changed . ' product(s) and brand(s) ' . ($dry ? 'would be ' : '') . 'updated.');

        if ($failed > 0) {
            $this->error("{$failed} failed - see the lines marked \"failed\" above. Running the command again retries them.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: ?string, 1: ?array<string,mixed>, 2: string[]} the line to print, what to remember for a revert, the slugs whose pages changed
     */
    private function product(array $row, bool $dry, bool $overwrite): array
    {
        $id      = (int) ($row['id'] ?? 0);
        $product = Product::query()->with(['seo', 'tags'])->find($id);

        if ($product === null) {
            $this->count('no such product');

            return ['no such product - skipped', null, []];
        }

        $done       = [];
        $notes      = [];
        $before     = [];
        $attributes = [];
        $slugs      = [(string) $product->slug];

        // 1. The name, and the address when a word in it changed.
        $name = trim((string) ($row['name'] ?? ''));
        if ($name !== '' && $product->name !== $name) {
            // "was" is the name that was checked. A name corrected a second
            // time lists two: what was typed, and what the first file made
            // of it, so the row works whether or not that file has been run.
            if (isset($row['was']) && !in_array($product->name, array_map('strval', (array) $row['was']), true)) {
                $notes[] = 'name was changed since the check - name left alone';
            } elseif (Product::query()->where('name', $name)->whereKeyNot($id)->exists()) {
                $notes[] = 'another product already has the new name - name left alone';
            } else {
                $before['name']     = $product->name;
                $attributes['name'] = $name;
                if (!empty($row['reslug'])) {
                    $slug = self::uniqueSlug($name, $id);
                    if ($slug !== (string) $product->slug) {
                        $before['slug']     = $product->slug;
                        $attributes['slug'] = $slug;
                        $slugs[]            = $slug;
                    }
                }
                $done[] = isset($attributes['slug']) ? 'renamed, new address' : 'renamed';
            }
        }

        // 2. The description: ours when the page has none; a spelling fix
        //    inside the one somebody wrote. A row that was researched to
        //    replace a written description says which one ("replaces", the
        //    fingerprints of the text that was read), and replaces it only
        //    while that text is still on the page.
        $words    = is_array($row['words'] ?? null) ? $row['words'] : [];
        $current  = (string) $product->description;
        $written  = self::isWritten($current, (string) $product->name);
        $new      = (string) ($row['description'] ?? '');
        $replaces = array_values(array_filter(array_map('strval', (array) ($row['replaces'] ?? [])), 'strlen'));
        $asRead   = $written && $replaces !== [] && in_array(self::fingerprint($current), $replaces, true);

        if ($new !== '' && $current !== $new) {
            if (!$written || $overwrite) {
                $before['description']     = $product->description;
                $attributes['description'] = $new;
                $done[]                    = 'description';
            } elseif ($asRead) {
                $before['description']     = $product->description;
                $attributes['description'] = $new;
                $done[]                    = 'description rewritten';
            } elseif ($replaces !== []) {
                $notes[] = 'description was changed since the check - left alone';
            } else {
                $notes[] = 'has its own description - left alone';
            }
        }
        if (!array_key_exists('description', $attributes) && $written && $words !== []) {
            $fixed = self::fixWords($current, $words);
            if ($fixed !== $current) {
                $before['description']     = $product->description;
                $attributes['description'] = $fixed;
                $done[]                    = 'description spelling';
            }
        }

        // 3. Search words (the admin's "Search words" box): ours are added.
        if (is_array($row['search'] ?? null) && $row['search'] !== [] && self::hasSearchTerms()) {
            $merged = self::mergeTerms((string) $product->search_terms, $row['search']);
            if ($merged !== (string) $product->search_terms) {
                $before['search_terms']     = $product->search_terms;
                $attributes['search_terms'] = $merged;
                $done[]                     = 'search words';
            }
        }

        // 4. A product filed under a mistyped brand ("centella") moves to the real one.
        $from = (int) ($row['brand']['from'] ?? 0);
        $to   = (int) ($row['brand']['to'] ?? 0);
        if ($from > 0 && $to > 0 && (int) $product->product_brand_id === $from && ProductBrand::query()->whereKey($to)->exists()) {
            $before['product_brand_id']     = $product->product_brand_id;
            $attributes['product_brand_id'] = $to;
            $done[]                         = 'brand';
        }

        if ($attributes !== [] && !$dry) {
            // An Eloquent update on purpose: updated_at moves, so the sitemap
            // and IndexNow tell search engines the page changed.
            $product->update($attributes);
            if (isset($attributes['slug'])) {
                SlugRedirect::remember(SlugRedirect::PRODUCT, (string) $before['slug'], (string) $attributes['slug']);
            }
        }

        // 5. SEO text: ours replaces a generated row; a hand-written row only
        //    gets its spelling fixed - unless it belongs to a description
        //    this row has just been allowed to rewrite.
        $seo  = $product->seo;
        $want = null;
        if (is_array($row['seo'] ?? null) && filled($row['seo']['title'] ?? null) && filled($row['seo']['description'] ?? null)) {
            $want = [
                'title'        => (string) $row['seo']['title'],
                'description'  => (string) $row['seo']['description'],
                'meta_keyword' => json_encode(array_values((array) ($row['seo']['keywords'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
        }

        if ($want !== null) {
            if ($seo === null) {
                $before['seo'] = null;
                if (!$dry) {
                    ProductSeo::create(['product_id' => $id] + $want + ['generated_at' => null]);
                }
                $done[] = 'SEO text';
            } elseif (self::sameSeo($seo, $want)) {
                // Already ours (an earlier run): nothing to do.
            } elseif ($seo->generated_at !== null || $overwrite || $asRead) {
                $before['seo'] = self::seoState($seo);
                if (!$dry) {
                    $seo->update($want + ['generated_at' => null]);
                }
                $done[] = 'SEO text';
            } else {
                $notes[] = 'has hand-written SEO text - left alone';
                $want    = null;
            }
        }
        if ($want === null && $seo !== null && $seo->generated_at === null && $words !== []) {
            $fixed = [
                'title'        => self::fixWords((string) $seo->title, $words),
                'description'  => self::fixWords((string) $seo->description, $words),
                'meta_keyword' => self::fixWords((string) $seo->meta_keyword, $words),
            ];
            if ($fixed != $seo->only(array_keys($fixed))) {
                $before['seo'] = self::seoState($seo);
                if (!$dry) {
                    $seo->update($fixed);
                }
                $done[] = 'SEO spelling';
            }
        }

        // 6. Tags: ours are added; nobody's are removed.
        $have = $product->tags->map(fn ($tag) => mb_strtolower(trim((string) $tag->name)))->all();
        $add  = [];
        foreach ((array) ($row['tags'] ?? []) as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '' && !in_array(mb_strtolower($tag), $have, true)) {
                $add[]  = $tag;
                $have[] = mb_strtolower($tag);
            }
        }
        if ($add !== []) {
            if (!$dry) {
                foreach ($add as $tag) {
                    ProductTag::create(['product_id' => $id, 'name' => $tag]);
                }
            }
            $before['tags_added'] = $add;
            $done[]               = 'tags';
        }

        foreach ($done as $label) {
            $this->count($label);
        }
        foreach ($notes as $note) {
            $this->count('left alone: ' . Str::before($note, ' - '));
        }

        if ($done === [] && $notes === []) {
            return [null, null, []];
        }

        $message = Str::limit((string) ($attributes['name'] ?? $product->name), 60) . '  '
            . ($done !== [] ? implode(', ', $done) : 'nothing changed')
            . ($notes !== [] ? '  (' . implode('; ', $notes) . ')' : '');

        return [$message, $before !== [] ? ['id' => $id] + $before : null, $before !== [] ? $slugs : []];
    }

    /**
     * A brand: a corrected name ("HIMALOYA" -> "Himalaya"), or a twin folded
     * into the real brand ("SKINIOO4" into "SKIN1004").
     *
     * @return array{0: ?string, 1: ?array<string,mixed>, 2: string[]}
     */
    private function brand(array $row, bool $dry): array
    {
        $brand = ProductBrand::query()->find((int) ($row['id'] ?? 0));
        if ($brand === null) {
            return ['no such brand - skipped', null, []];
        }

        $name = trim((string) ($row['name'] ?? ''));
        if (isset($row['was']) && $brand->name !== (string) $row['was']) {
            return [$name !== '' && $brand->name === $name ? null : Str::limit((string) $brand->name, 40) . '  name was changed since the check - left alone', null, []];
        }

        if (!empty($row['into'])) {
            $target = ProductBrand::query()->find((int) $row['into']);
            if ($target === null || $target->id === $brand->id) {
                return [$brand->name . '  the brand to fold it into is missing - skipped', null, []];
            }
            if ((int) $brand->status !== Status::ACTIVE && !Product::withTrashed()->where('product_brand_id', $brand->id)->exists()) {
                return [null, null, []]; // an earlier run did this
            }

            $ids       = Product::withTrashed()->where('product_brand_id', $brand->id)->pluck('id')->all();
            $oldStatus = $brand->status;
            if (!$dry) {
                // Not an Eloquent save: the products themselves did not change.
                DB::table('products')->whereIn('id', $ids)->update(['product_brand_id' => $target->id]);
                if (filled($brand->slug) && filled($target->slug)) {
                    SlugRedirect::remember(SlugRedirect::PRODUCT_BRAND, (string) $brand->slug, (string) $target->slug);
                }
                $brand->update(['status' => Status::INACTIVE]);
            }
            $this->count('brands folded into another');

            return [
                "{$brand->name}  folded into {$target->name} (" . count($ids) . ' products)',
                ['id' => $brand->id, 'folded_into' => $target->id, 'product_ids' => $ids, 'status' => $oldStatus, 'slug' => $brand->slug],
                [(string) $brand->slug, (string) $target->slug],
            ];
        }

        if ($name === '' || $brand->name === $name) {
            return [null, null, []];
        }
        if (ProductBrand::query()->where('name', $name)->whereKeyNot($brand->id)->exists()) {
            return [$brand->name . "  another brand is already called {$name} - left alone", null, []];
        }

        // The page stays at its address unless the name's words changed,
        // exactly as the admin's brand form does it (ProductBrandService).
        $oldName = (string) $brand->name;
        $oldSlug = (string) $brand->slug;
        $slug    = $oldSlug;
        if ($oldSlug === '' || Str::slug($name) !== Str::slug($oldName)) {
            $slug = self::uniqueBrandSlug($name, $brand->id);
        }

        if (!$dry) {
            if ($oldSlug !== '' && $oldSlug !== $slug) {
                SlugRedirect::remember(SlugRedirect::PRODUCT_BRAND, $oldSlug, $slug);
            }
            $brand->update(['name' => $name, 'slug' => $slug]);
        }
        $this->count($slug !== $oldSlug ? 'brands renamed, new address' : 'brands renamed');

        return [
            "{$oldName}  renamed {$name}" . ($slug !== $oldSlug ? ', new address' : ''),
            ['id' => $brand->id, 'name' => $oldName, 'slug' => $oldSlug],
            [$oldSlug, $slug],
        ];
    }

    private function revert(string $file): int
    {
        if (!is_file($file)) {
            $this->error("No backup file at {$file}.");

            return self::FAILURE;
        }
        $backup = json_decode((string) file_get_contents($file), true);
        if (!is_array($backup) || !is_array($backup['products'] ?? null)) {
            $this->error("{$file} is not a backup written by this command.");

            return self::FAILURE;
        }

        $dry        = (bool) $this->option('dry-run');
        $slugs      = [];
        $brandSlugs = [];
        $restored   = 0;

        foreach (array_reverse($backup['products']) as $entry) {
            $product = Product::query()->find((int) ($entry['id'] ?? 0));
            if ($product === null) {
                continue;
            }
            $restored++;
            if ($dry) {
                continue;
            }
            DB::transaction(function () use ($product, $entry, &$slugs) {
                $attributes = array_intersect_key($entry, array_flip(['name', 'slug', 'description', 'search_terms', 'product_brand_id']));
                $slugs[]    = (string) $product->slug;
                if (isset($attributes['slug']) && (string) $product->slug !== (string) $attributes['slug']) {
                    // The address goes back; the corrected one, which may be
                    // in a search engine by now, points at it.
                    SlugRedirect::remember(SlugRedirect::PRODUCT, (string) $product->slug, (string) $attributes['slug']);
                    $slugs[] = (string) $attributes['slug'];
                }
                if ($attributes !== []) {
                    $product->update($attributes);
                }
                if (array_key_exists('seo', $entry)) {
                    if ($entry['seo'] === null) {
                        ProductSeo::query()->where('product_id', $product->id)->delete();
                    } else {
                        ProductSeo::query()->updateOrCreate(['product_id' => $product->id], $entry['seo']);
                    }
                }
                if (!empty($entry['tags_added'])) {
                    ProductTag::query()->where('product_id', $product->id)->whereIn('name', (array) $entry['tags_added'])->delete();
                }
            });
        }

        foreach (array_reverse($backup['brands'] ?? []) as $entry) {
            $brand = ProductBrand::query()->find((int) ($entry['id'] ?? 0));
            if ($brand === null) {
                continue;
            }
            $restored++;
            if ($dry) {
                continue;
            }
            DB::transaction(function () use ($brand, $entry, &$brandSlugs) {
                $brandSlugs[] = (string) $brand->slug;
                if (isset($entry['folded_into'])) {
                    DB::table('products')->whereIn('id', (array) ($entry['product_ids'] ?? []))->update(['product_brand_id' => $brand->id]);
                    SlugRedirect::query()->where('type', SlugRedirect::PRODUCT_BRAND)->where('from_slug', (string) $brand->slug)->delete();
                    $brand->update(['status' => $entry['status'] ?? Status::ACTIVE]);

                    return;
                }
                if (filled($entry['slug'] ?? null) && (string) $brand->slug !== (string) $entry['slug']) {
                    SlugRedirect::remember(SlugRedirect::PRODUCT_BRAND, (string) $brand->slug, (string) $entry['slug']);
                    $brandSlugs[] = (string) $entry['slug'];
                }
                $brand->update(['name' => $entry['name'], 'slug' => $entry['slug']]);
            });
        }

        if (!$dry && $restored > 0) {
            $this->forgetCaches($slugs, $brandSlugs);
        }
        $this->info(($dry ? 'Dry run - nothing changed. ' : '') . $restored . ' product(s) and brand(s) ' . ($dry ? 'would be ' : '') . 'put back as they were.');

        return self::SUCCESS;
    }

    /** Product pages, brand pages, the listing API and the search index all cache what they show. */
    private function forgetCaches(array $slugs, array $brandSlugs): void
    {
        foreach (array_unique(array_filter($slugs)) as $slug) {
            ProductMetaResolver::forget((string) $slug);
        }
        foreach (array_unique(array_filter($brandSlugs)) as $slug) {
            BrandMetaResolver::forget((string) $slug);
        }
        CollectionMetaResolver::forgetAll();
        CachePublicResponse::flush();
    }

    private function count(string $label): void
    {
        $this->counts[$label] = ($this->counts[$label] ?? 0) + 1;
    }

    /**
     * Is this row already what we want to write? The keywords are compared as
     * a list, not as text: MySQL keeps a JSON column in its own form and hands
     * it back with a space after every comma, so the text never matches what
     * was written, and a second run would call every one of our own rows
     * "hand-written SEO text - left alone".
     *
     * @param array{title: string, description: string, meta_keyword: string} $want
     */
    private static function sameSeo(ProductSeo $seo, array $want): bool
    {
        if ((string) $seo->title !== $want['title'] || (string) $seo->description !== $want['description']) {
            return false;
        }

        $have = json_decode((string) $seo->meta_keyword, true);

        return (string) $seo->meta_keyword === $want['meta_keyword']
            || (is_array($have) && $have === json_decode($want['meta_keyword'], true));
    }

    /** @return array<string,mixed> */
    private static function seoState(ProductSeo $seo): array
    {
        return [
            'title'        => $seo->title,
            'description'  => $seo->description,
            'meta_keyword' => $seo->meta_keyword,
            'generated_at' => $seo->generated_at?->toDateTimeString(),
        ];
    }

    /**
     * What a description says, whatever its markup: the sha1 of its letters
     * and digits once tags and HTML entities are taken out. The content
     * files are built from the descriptions as they were read on 2026-11-13,
     * and the build script hashes them the same way (tool/lib.mjs in the
     * content work folder), so the two can be compared here. An empty string
     * when nothing is left to compare: that never matches.
     */
    public static function fingerprint(string $html): string
    {
        $text = $html;
        foreach (['/<[^>]*>/u' => ' ', '/&#?[A-Za-z0-9]+;/u' => ' ', '/[^\p{L}\p{N}]+/u' => ''] as $pattern => $with) {
            $text = preg_replace($pattern, $with, $text);
            if ($text === null) {
                return '';
            }
        }

        return $text === '' ? '' : sha1($text);
    }

    /** Somebody wrote this description: it says something, and more than the name. */
    public static function isWritten(string $html, string $name): bool
    {
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $plain));

        return mb_strlen($plain) >= 40 && mb_strtolower($plain) !== mb_strtolower(trim($name));
    }

    /**
     * Whole words only, any letter case: "Perfum" becomes "Perfume" without
     * turning "Perfume" into "Perfumee".
     *
     * @param array<string,string> $words
     */
    public static function fixWords(string $text, array $words): string
    {
        foreach ($words as $from => $to) {
            $from = (string) $from;
            if ($from === '') {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($from, '/') . '(?![\p{L}\p{N}])/iu';
            $text    = preg_replace_callback($pattern, fn () => (string) $to, $text) ?? $text;
        }

        return $text;
    }

    /**
     * The search words already there, then ours that are not, as the admin
     * box stores them: comma separated, at most 1000 characters.
     *
     * @param array<int,string> $add
     */
    public static function mergeTerms(string $current, array $add): string
    {
        $terms = array_values(array_filter(array_map('trim', preg_split('/[,;\r\n]+/u', $current) ?: []), 'strlen'));
        $seen  = array_map('mb_strtolower', $terms);

        foreach ($add as $term) {
            // A comma inside a term ("Normal to Oily, Sensitive Skin") would
            // split it in two in the box, and the whole term would then look
            // new, and be added again, on every later run.
            $term = trim((string) preg_replace('/[\s,;]+/u', ' ', (string) $term));
            if ($term === '' || in_array(mb_strtolower($term), $seen, true)) {
                continue;
            }
            if (mb_strlen(implode(', ', array_merge($terms, [$term]))) > 1000) {
                break;
            }
            $terms[] = $term;
            $seen[]  = mb_strtolower($term);
        }

        return implode(', ', $terms);
    }

    /** As the admin's product form names a slug: the name's, with -1, -2... when taken. */
    private static function uniqueSlug(string $name, int $ignoreId): string
    {
        $base    = Str::slug($name) ?: 'product-' . $ignoreId;
        $slug    = $base;
        $counter = 1;

        while (Product::withTrashed()->where('slug', $slug)->where('id', '!=', $ignoreId)->exists()) {
            $slug = $base . '-' . $counter++;
        }

        return $slug;
    }

    private static function uniqueBrandSlug(string $name, int $ignoreId): string
    {
        $base = Str::slug($name) ?: 'brand';
        $slug = $base;
        $n    = 2;

        while (ProductBrand::query()->where('slug', $slug)->whereKeyNot($ignoreId)->exists()) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    private static function hasSearchTerms(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('products', 'search_terms');
    }
}
