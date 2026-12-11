<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The fashion department: the category whose address is "fashion" and every
 * category under it.
 *
 * WHY THIS EXISTS: Suglow is a cosmetics shop, and everything the site writes
 * by itself - page titles, questions and answers, product texts - says so:
 * "100% authentic", "imported directly from South Korea, Japan...". None of
 * that is true of a saree or a pair of bangles. This registry is the ONE
 * place that says which categories and products are fashion, so the /fashion
 * page, the category and product texts, the sitemap, llms.txt and the feed
 * all ask the same question and get the same answer.
 *
 * Nothing is hard-coded but the root's address. The owner adds, renames and
 * removes categories under it in Admin > Settings > Product Categories and
 * the department follows. Without an active "fashion" category the department
 * does not exist and /fashion is a 404.
 */
class Fashion
{
    /** The root category's slug. ProductCategoryService keeps it through a rename. */
    public const ROOT_SLUG = 'fashion';

    /** The department's own page; /product-category/fashion redirects to it. */
    public const PATH = '/fashion';

    private const CACHE_KEY     = 'suglow_fashion_tree:v1';
    private const CACHE_MINUTES = 30;

    /** The tree, held on the container for the request: a feed asks once per product. */
    private const HELD = 'suglow.fashion.tree';

    /**
     * The department as plain arrays: its root, the id of every category in
     * it (root included, switched-off ones too - a product filed under one is
     * still fashion), each category's parent, and the active departments
     * (the root's own children: Women's Fashion, Men's Fashion ...).
     *
     * @return array{root: ?array{id: int, name: string, slug: string}, ids: array<int,int>, parents: array<int,int>, departments: array<int,array{id: int, name: string, slug: string}>}
     */
    public static function tree(): array
    {
        if (app()->bound(self::HELD)) {
            return app(self::HELD);
        }

        try {
            $tree = Cache::remember(self::CACHE_KEY, now()->addMinutes(self::CACHE_MINUTES), fn () => self::read());
        } catch (\Throwable $e) {
            Log::warning('Fashion tree failed: ' . $e->getMessage());

            $tree = self::none();
        }

        app()->instance(self::HELD, $tree);

        return $tree;
    }

    /** Called whenever a category is saved or removed (ProductCategory::booted). */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        app()->forgetInstance(self::HELD);
        FashionPage::forget();
    }

    public static function exists(): bool
    {
        return self::tree()['root'] !== null;
    }

    /** Is this category the department's root, or anywhere under it? */
    public static function has(mixed $categoryId): bool
    {
        return $categoryId !== null && in_array((int) $categoryId, self::tree()['ids'], true);
    }

    public static function isRootSlug(?string $slug): bool
    {
        return is_string($slug) && strcasecmp($slug, self::ROOT_SLUG) === 0;
    }

    /** The department page's address, from config - never from the request's host. */
    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/') . self::PATH;
    }

    /**
     * The department a category sits in - Women's Fashion for Saree, and for
     * Women's Fashion itself - or null outside the department and for the root.
     *
     * @return array{id: int, name: string, slug: string}|null
     */
    public static function departmentOf(mixed $categoryId): ?array
    {
        $tree = self::tree();

        if ($categoryId === null || $tree['root'] === null) {
            return null;
        }

        $id = (int) $categoryId;

        // Twelve levels is far deeper than any menu; the bound only stops a
        // loop if two rows were ever made each other's parent.
        for ($hops = 0; $hops < 12 && isset($tree['parents'][$id]); $hops++) {
            if ($tree['parents'][$id] === $tree['root']['id']) {
                foreach ($tree['departments'] as $department) {
                    if ($department['id'] === $id) {
                        return $department;
                    }
                }

                return null;
            }

            $id = $tree['parents'][$id];
        }

        return null;
    }

    /**
     * "women", "men" or "kids" when the department's name says so: the one
     * word a generated product text may use about who the item is for.
     */
    public static function audienceOf(mixed $categoryId): ?string
    {
        $department = self::departmentOf($categoryId);

        if ($department === null) {
            return null;
        }

        $name = mb_strtolower($department['name']);

        // "women" is tested first: the word contains "men".
        if (preg_match('/\b(women|woman|ladies|girls?)\b/u', $name)) {
            return 'women';
        }
        if (preg_match('/\b(men|man|gents|boys?)\b/u', $name)) {
            return 'men';
        }
        if (preg_match('/\b(kids?|child|children|baby|babies)\b/u', $name)) {
            return 'kids';
        }

        return null;
    }

    /**
     * A department's name as a button says it: "Women" for "Women's Fashion",
     * "Kids" for "Kids Wear". A name without such an ending is left alone.
     */
    public static function shortLabel(string $name): string
    {
        $short = trim((string) preg_replace('/(?:[\'’]s)?\s+(?:fashion|wear|collection|clothing)$/iu', '', trim($name)));

        return $short !== '' ? $short : trim($name);
    }

    /** No try/catch around the root lookup: a failure must reach tree(), which then caches nothing. */
    private static function read(): array
    {
        $root = ProductCategory::query()->where('slug', self::ROOT_SLUG)->first();

        if ($root === null || (int) $root->status !== Status::ACTIVE) {
            return self::none();
        }

        try {
            $rows = $root->descendants()->get();
        } catch (\Throwable $e) {
            // The recursive query is not usable here: the departments alone.
            $rows = ProductCategory::query()->where('parent_id', $root->id)->get();
        }

        $ids         = [(int) $root->id];
        $parents     = [];
        $departments = [];

        foreach ($rows->sortBy('id') as $row) {
            $ids[]                   = (int) $row->id;
            $parents[(int) $row->id] = (int) $row->parent_id;

            if ((int) $row->parent_id === (int) $root->id && (int) $row->status === Status::ACTIVE && filled($row->slug)) {
                $name = CategoryMetaResolver::displayName($row->name);

                if ($name !== '') {
                    $departments[] = ['id' => (int) $row->id, 'name' => $name, 'slug' => (string) $row->slug];
                }
            }
        }

        return [
            'root'        => [
                'id'   => (int) $root->id,
                'name' => CategoryMetaResolver::displayName($root->name) ?: 'Fashion',
                'slug' => (string) $root->slug,
            ],
            'ids'         => array_values(array_unique($ids)),
            'parents'     => $parents,
            'departments' => $departments,
        ];
    }

    private static function none(): array
    {
        return ['root' => null, 'ids' => [], 'parents' => [], 'departments' => []];
    }
}
