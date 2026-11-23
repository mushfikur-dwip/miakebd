<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\ProductCategory;
use App\Support\Fashion;
use Illuminate\Console\Command;

/**
 * Creates the fashion department's own categories when they are missing:
 * Fashion, and under it Women's Fashion, Men's Fashion, Bags and Jewellery -
 * the picture buttons of /fashion, in that order.
 *
 * Run once after the release that brought /fashion. The page is driven by
 * the category tree (App\Support\Fashion), so without the "fashion" category
 * there is no department and /fashion answers 404; with it, every category
 * the owner adds under Women's or Men's Fashion in the admin shows up there
 * by itself.
 *
 * Safe to run again: it only creates what is not there, and never renames,
 * moves or switches on anything the owner has changed since.
 */
class SetupFashion extends Command
{
    protected $signature = 'fashion:setup {--dry-run : Show what would be created without creating it}';

    protected $description = "Create the fashion department's categories (Fashion > Women's Fashion, Men's Fashion, Bags, Jewellery) when they are missing";

    /** The departments a new shop starts with. The owner can add more under Fashion. */
    public const DEPARTMENTS = [
        ['name' => "Women's Fashion", 'slug' => 'womens-fashion'],
        ['name' => "Men's Fashion", 'slug' => 'mens-fashion'],
        // The owner's third button (2026-11-15): bags have a department of
        // their own beside Women and Men.
        ['name' => 'Bags', 'slug' => 'bags'],
        // Owner, 2026-11-23: a Jewellery department beside them, holding the
        // churi, jhumka, earrings, rings, nose pins, payel and the hair clips
        // and bands (products:jewellery moves the existing ones in).
        ['name' => 'Jewellery', 'slug' => 'jewellery'],
    ];

    public function handle(): int
    {
        $dryRun  = (bool) $this->option('dry-run');
        $created = 0;

        $root = ProductCategory::query()->where('slug', Fashion::ROOT_SLUG)->first();

        if ($root === null) {
            $this->line(($dryRun ? 'Would create' : 'Creating') . ' category: Fashion (/fashion)');
            $created++;

            if (!$dryRun) {
                $root = ProductCategory::create([
                    'name'        => 'Fashion',
                    'slug'        => Fashion::ROOT_SLUG,
                    'status'      => Status::ACTIVE,
                    'parent_id'   => null,
                    'is_featured' => false,
                ]);
            }
        } else {
            $this->line('Fashion category already exists (id ' . $root->id . ').');

            if ((int) $root->status !== Status::ACTIVE) {
                $this->warn('It is switched off, so /fashion is closed. Switch it on in Admin > Settings > Product Categories.');
            }
        }

        foreach (self::DEPARTMENTS as $department) {
            $existing = ProductCategory::query()->where('slug', $department['slug'])->first();

            if ($existing !== null) {
                $this->line("{$department['name']} already exists (id {$existing->id}).");

                continue;
            }

            // A department the owner already made under another address
            // ("Women", "Ladies Fashion") is theirs: do not add a second one.
            if ($root !== null && $this->hasDepartmentLike($root, $department['name'])) {
                $this->line("A category like {$department['name']} already sits under Fashion; left as it is.");

                continue;
            }

            $this->line(($dryRun ? 'Would create' : 'Creating') . " category: Fashion > {$department['name']}");
            $created++;

            if (!$dryRun && $root !== null) {
                ProductCategory::create([
                    'name'        => $department['name'],
                    'slug'        => $department['slug'],
                    'status'      => Status::ACTIVE,
                    'parent_id'   => $root->id,
                    'is_featured' => false,
                ]);
            }
        }

        if (!$dryRun && $created > 0) {
            Fashion::forget();
            CachePublicResponse::flush();
        }

        $this->info($dryRun
            ? "Dry run: {$created} " . ($created === 1 ? 'category' : 'categories') . ' would be created.'
            : "Done: {$created} " . ($created === 1 ? 'category' : 'categories') . ' created.');
        $this->line("Add your own categories under Women's Fashion, Men's Fashion, Bags or Jewellery in Admin > Settings > Product Categories; each one shows on /fashion by itself.");

        return self::SUCCESS;
    }

    /** "Women's Fashion" is covered by any child of Fashion whose name starts with the same word. */
    private function hasDepartmentLike(ProductCategory $root, string $name): bool
    {
        $word = mb_strtolower(Fashion::shortLabel($name));

        return ProductCategory::query()
            ->where('parent_id', $root->id)
            ->get(['id', 'name'])
            ->contains(fn (ProductCategory $child) => (bool) preg_match('/^' . preg_quote($word, '/') . '\b/u', mb_strtolower(trim((string) $child->name))));
    }
}
