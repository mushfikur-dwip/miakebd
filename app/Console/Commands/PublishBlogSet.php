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
        {--dry-run : Validate the files and list what would be written, without changing anything}';

    protected $description = 'Publish the shipped Bangla skincare articles with their categories, tags and covers';

    public const AUTHOR = 'Suglow Beauty Team';

    /** Media custom property holding the sha1 of the shipped cover. */
    public const HASH = 'suglow_blog_cover_sha1';

    public static function directory(): string
    {
        return database_path('data/blog');
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            [$taxonomy, $posts] = self::load(self::directory());
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            foreach ($posts as $post) {
                $exists = BlogPost::where('slug', $post['slug'])->exists();
                $this->line(($exists ? 'exists  ' : 'new     ') . $post['slug'] . '  [' . $post['category'] . ']');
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

        BlogMetaResolver::flush();
        CachePublicResponse::flush();

        $this->info("{$created} article(s) published, {$covers} cover(s) attached. Run sitemap:generate and indexnow:submit next.");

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
