<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Support\BlogMetaResolver;
use App\Support\HtmlSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Publishes the Bangla skincare article set shipped in database/data/blog
 * (README.md there describes the files and the writing rules).
 *
 * Categories and concern tags are created when their slug is missing and
 * left alone when it exists, so a name an admin changed stays changed. An
 * article whose slug already exists is never rewritten - staff edits in
 * Admin -> Blog win - but a cover it lacks is attached. Running it twice
 * therefore changes nothing the second time.
 *
 * The old placeholder category "test" (no posts) is switched off so it stops
 * showing in the public blog nav. It is deactivated, not deleted.
 */
class PublishBlogSet extends Command
{
    protected $signature = 'blog:publish-set
        {--dry-run : Validate the files and list what would be written, without changing anything}
        {--revert= : Undo the spelling corrections of an earlier run from the backup file it wrote}';

    protected $description = 'Publish the shipped Bangla skincare articles with their categories, tags and covers';

    public const AUTHOR = 'Suglow Beauty Team';

    /** Media custom property holding the sha1 of the shipped cover. */
    public const HASH = 'suglow_blog_cover_sha1';

    /** The text fields a spelling correction may touch. */
    public const CORRECTED = ['title', 'excerpt', 'content', 'meta_title', 'meta_description'];

    /** The reference list is other people's titles: never respelt. */
    private const REFERENCES = '/<h2[^>]*>\s*তথ্যসূত্র\s*<\/h2>/u';

    public static function directory(): string
    {
        return database_path('data/blog');
    }

    public function handle(): int
    {
        if (filled($this->option('revert'))) {
            return $this->revert((string) $this->option('revert'));
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            [$taxonomy, $posts] = self::load(self::directory());
            $corrections = self::corrections(self::directory());
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            foreach ($posts as $post) {
                $exists = BlogPost::where('slug', $post['slug'])->exists();
                $this->line(($exists ? 'exists  ' : 'new     ') . $post['slug'] . '  [' . $post['category'] . ']');
            }
            foreach ($this->correct(array_column($posts, 'slug'), $corrections, true) as $entry) {
                $this->line('spelling ' . $entry['slug'] . '  ' . implode(', ', array_keys($entry['before'])));
            }
            $this->info('Dry run - ' . count($posts) . ' article file(s) are valid. Nothing changed.');

            return self::SUCCESS;
        }

        $categoryIds = [];
        foreach ($taxonomy['categories'] as $row) {
            $category = BlogCategory::firstOrCreate(['slug' => $row['slug']], [
                'name'             => $row['name'],
                'description'      => $row['description'] ?? null,
                'meta_title'       => $row['meta_title'] ?? null,
                'meta_description' => $row['meta_description'] ?? null,
                'meta_keywords'    => $row['meta_keywords'] ?? null,
                'priority'         => (int) ($row['priority'] ?? 0),
                'status'           => Status::ACTIVE,
            ]);
            $categoryIds[$row['slug']] = $category->id;
        }

        $tagIds = [];
        foreach ($taxonomy['tags'] as $row) {
            $tag = BlogTag::firstOrCreate(['slug' => $row['slug']], [
                'name'     => $row['name'],
                'priority' => (int) ($row['priority'] ?? 0),
                'status'   => Status::ACTIVE,
            ]);
            $tagIds[$row['slug']] = $tag->id;
        }

        $placeholder = BlogCategory::where('slug', 'test')->where('status', Status::ACTIVE)->first();
        if ($placeholder && !$placeholder->posts()->exists()) {
            $placeholder->update(['status' => Status::INACTIVE]);
            $this->line('switched off the empty placeholder category "test"');
        }

        $created = 0;
        $covers  = 0;
        $rows    = [];
        // The featured article is published last so it heads the feed; the
        // others keep the file order, a few minutes apart, so "latest" is
        // stable instead of a tie broken by id.
        $ordered = collect($posts)->sortBy(fn ($post) => $post['featured'] ? 1 : 0)->values();
        $start   = now()->subMinutes(5 * $ordered->count());

        foreach ($ordered as $index => $data) {
            $post = BlogPost::where('slug', $data['slug'])->first();
            $result = 'already published';

            if ($post === null) {
                $post = DB::transaction(function () use ($data, $categoryIds, $tagIds, $start, $index) {
                    $post = BlogPost::create([
                        'blog_category_id' => $categoryIds[$data['category']],
                        'title'            => $data['title'],
                        'slug'             => $data['slug'],
                        'excerpt'          => $data['excerpt'],
                        'content'          => $data['content'],
                        'author_name'      => self::AUTHOR,
                        'is_featured'      => $data['featured'],
                        'published_at'     => $start->copy()->addMinutes(5 * ($index + 1)),
                        'meta_title'       => $data['meta_title'],
                        'meta_description' => $data['meta_description'],
                        'meta_keywords'    => $data['meta_keywords'],
                        'status'           => Status::ACTIVE,
                    ]);
                    $post->tags()->sync(array_map(fn ($slug) => $tagIds[$slug], $data['tags']));

                    return $post;
                });
                $created++;
                $result = 'published';
            }

            if ($data['cover'] !== null && !$post->hasMedia('blog-post-cover')) {
                $post->addMedia($data['cover'])
                    ->preservingOriginal()
                    ->usingFileName($data['slug'] . '.jpg')
                    ->withCustomProperties([self::HASH => sha1_file($data['cover'])])
                    ->toMediaCollection('blog-post-cover');
                $covers++;
                $result .= ' + cover';
            }

            $rows[] = [$data['slug'], $data['category'], $result];
        }

        $this->table(['article', 'category', 'result'], $rows);

        // Spelling found after the articles went live (corrections.json). An
        // article that exists is never rewritten from its file, so the words
        // themselves are corrected in place - in whatever the article says
        // today, staff edits included.
        $corrected = $this->correct(array_column($posts, 'slug'), $corrections, false);
        foreach ($corrected as $entry) {
            $this->line('spelling corrected in ' . $entry['slug'] . ' (' . implode(', ', array_keys($entry['before'])) . ')');
        }
        if ($corrected !== []) {
            $path = storage_path('app/blog-corrections/backup-' . date('Ymd-His') . '.json');
            File::ensureDirectoryExists(dirname($path));
            File::put($path, json_encode($corrected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("Backup of what was replaced: {$path}");
        }

        BlogMetaResolver::flush();
        CachePublicResponse::flush();

        $this->info("{$created} article(s) published, {$covers} cover(s) attached, " . count($corrected)
            . ' article(s) with spelling corrected. Run sitemap:generate and indexnow:submit next.');

        return self::SUCCESS;
    }

    /**
     * The spelling corrections shipped beside the articles:
     *   terms    - [wrong, right] pairs for every article of the set (one
     *              spelling per ingredient: ট্রেটিনোইন, not three forms of it);
     *   keep     - phrases that name both spellings on purpose;
     *   articles - slug => [wrong, right] pairs for that article alone.
     * No file means nothing to correct.
     *
     * @return array{terms: list<array{0: string, 1: string}>, keep: list<string>, articles: array<string, list<array{0: string, 1: string}>>}
     */
    public static function corrections(string $dir): array
    {
        $file = $dir . '/corrections.json';
        $data = is_file($file) ? self::json($file) : [];
        $pair = fn ($row) => is_array($row) && count($row) === 2 && is_string($row[0]) && is_string($row[1]) && $row[0] !== '';

        foreach (array_merge($data['terms'] ?? [], ...array_values($data['articles'] ?? [])) as $row) {
            if (!$pair($row)) {
                throw new \RuntimeException('corrections.json: every correction is a ["wrong", "right"] pair.');
            }
        }

        return [
            'terms'    => array_values($data['terms'] ?? []),
            'keep'     => array_values(array_filter((array) ($data['keep'] ?? []), 'is_string')),
            'articles' => (array) ($data['articles'] ?? []),
        ];
    }

    /**
     * One text with the corrections applied. Phrases in `keep` are held out
     * and put back; an article body is corrected only above its reference
     * list.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  list<string>  $keep
     */
    public static function corrected(string $text, array $pairs, array $keep = [], bool $body = false): string
    {
        $tail = '';
        if ($body && preg_match(self::REFERENCES, $text, $match, PREG_OFFSET_CAPTURE)) {
            $tail = substr($text, $match[0][1]);
            $text = substr($text, 0, $match[0][1]);
        }

        $held = [];
        foreach ($keep as $index => $phrase) {
            $held["\x00{$index}\x00"] = $phrase;
        }

        $text = str_replace(array_values($held), array_keys($held), $text);
        foreach ($pairs as [$wrong, $right]) {
            $text = str_replace($wrong, $right, $text);
        }

        return str_replace(array_keys($held), array_values($held), $text) . $tail;
    }

    /**
     * Apply the corrections to the set's published articles.
     *
     * @param  list<string>  $slugs
     * @return list<array{slug: string, before: array<string, string>}> what was replaced, per article
     */
    private function correct(array $slugs, array $corrections, bool $dryRun): array
    {
        if ($corrections['terms'] === [] && $corrections['articles'] === []) {
            return [];
        }

        $changed = [];

        foreach (BlogPost::query()->whereIn('slug', $slugs)->orderBy('slug')->get() as $post) {
            $pairs  = array_merge($corrections['articles'][$post->slug] ?? [], $corrections['terms']);
            $before = [];

            foreach (self::CORRECTED as $field) {
                $current = (string) $post->{$field};
                $fixed   = self::corrected($current, $pairs, $corrections['keep'], $field === 'content');

                if ($fixed !== $current) {
                    $before[$field] = $current;
                    $post->{$field} = $fixed;
                }
            }

            if ($before === []) {
                continue;
            }
            if (!$dryRun) {
                $post->save();
            }
            $changed[] = ['slug' => $post->slug, 'before' => $before];
        }

        return $changed;
    }

    /** Put back what an earlier run replaced, from the backup file it wrote. */
    private function revert(string $file): int
    {
        try {
            $entries = self::json($file);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $restored = 0;
        foreach ($entries as $entry) {
            $post = BlogPost::where('slug', $entry['slug'] ?? '')->first();
            if ($post === null) {
                continue;
            }
            foreach (array_intersect_key((array) ($entry['before'] ?? []), array_flip(self::CORRECTED)) as $field => $value) {
                $post->{$field} = $value;
            }
            $post->save();
            $restored++;
        }

        BlogMetaResolver::flush();
        CachePublicResponse::flush();
        $this->info("{$restored} article(s) put back as they were.");

        return self::SUCCESS;
    }

    /**
     * Reads and validates every file before anything is written, so a typo in
     * one article stops the run instead of publishing half the set.
     *
     * @return array{0: array{categories: list<array>, tags: list<array>}, 1: list<array>}
     */
    public static function load(string $dir): array
    {
        $taxonomy = self::json($dir . '/taxonomy.json');
        $categories = array_column($taxonomy['categories'] ?? [], 'slug');
        $tags = array_column($taxonomy['tags'] ?? [], 'slug');

        if ($categories === [] || $tags === []) {
            throw new \RuntimeException('taxonomy.json needs categories and tags.');
        }

        $posts = [];
        $files = glob($dir . '/posts/*.json') ?: [];
        sort($files);

        foreach ($files as $file) {
            $data = self::json($file);
            $slug = basename($file, '.json');

            foreach (['slug', 'title', 'category', 'tags', 'excerpt', 'meta_title', 'meta_description', 'meta_keywords'] as $key) {
                if (blank($data[$key] ?? null)) {
                    throw new \RuntimeException("{$slug}: \"{$key}\" is missing.");
                }
            }
            if ($data['slug'] !== $slug || !preg_match('/^[a-z0-9-]+$/', $slug)) {
                throw new \RuntimeException("{$slug}: the slug must match the file name and use a-z, 0-9 and dashes.");
            }
            if (!in_array($data['category'], $categories, true)) {
                throw new \RuntimeException("{$slug}: unknown category \"{$data['category']}\".");
            }
            foreach ((array) $data['tags'] as $tag) {
                if (!in_array($tag, $tags, true)) {
                    throw new \RuntimeException("{$slug}: unknown tag \"{$tag}\".");
                }
            }
            if (mb_strlen($data['title']) > 190 || mb_strlen($data['excerpt']) > 500
                || mb_strlen($data['meta_title']) > 190 || mb_strlen($data['meta_description']) > 500) {
                throw new \RuntimeException("{$slug}: a field is longer than the database allows.");
            }

            $htmlFile = $dir . '/posts/' . $slug . '.html';
            if (!is_file($htmlFile)) {
                throw new \RuntimeException("{$slug}: {$slug}.html is missing.");
            }
            $content = (string) HtmlSanitizer::clean(file_get_contents($htmlFile));
            if (trim(strip_tags($content)) === '') {
                throw new \RuntimeException("{$slug}: the article body is empty.");
            }

            $cover = $dir . '/covers/' . $slug . '.jpg';

            $posts[] = [
                'slug'             => $slug,
                'title'            => trim($data['title']),
                'category'         => $data['category'],
                'tags'             => array_values(array_unique((array) $data['tags'])),
                'featured'         => (bool) ($data['featured'] ?? false),
                'excerpt'          => trim($data['excerpt']),
                'meta_title'       => trim($data['meta_title']),
                'meta_description' => trim($data['meta_description']),
                'meta_keywords'    => trim($data['meta_keywords']),
                'content'          => $content,
                'cover'            => is_file($cover) ? $cover : null,
            ];
        }

        if ($posts === []) {
            throw new \RuntimeException('No article files in ' . $dir . '/posts.');
        }

        return [$taxonomy, $posts];
    }

    private static function json(string $file): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException(basename($file) . ' is missing.');
        }

        try {
            return json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(basename($file) . ' is not valid JSON: ' . $e->getMessage());
        }
    }
}
