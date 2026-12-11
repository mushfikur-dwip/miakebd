<?php

namespace Tests\Feature;

use App\Console\Commands\ApplyProductContent;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductSeo;
use App\Models\ProductTag;
use App\Models\SlugRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * products:apply-content - writes checked name corrections, descriptions, SEO
 * text, tags and search words into the catalogue, and brand name fixes.
 *
 * The catalogue is edited by staff every day, so what matters most is what it
 * refuses: a name that changed since it was checked, text somebody wrote, and
 * a renamed product's old address going dead.
 */
class ApplyProductContentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A description and its fingerprint as the build script computes it
     * (tool/lib.mjs, FINGERPRINT_SAMPLE): the sha1 of the letters and digits
     * once tags and HTML entities are out. The two sides must agree, or no
     * rewrite would ever find the text it was written to replace.
     */
    private const SAMPLE_HTML = '<p><strong>Dove&nbsp;Ultar Care</strong> shampoo &amp; conditioner — 340ml, ১০০% অরিজিনাল 🔥</p><p><br></p><ul><li>Caf&eacute; &#39;soft&#39; <a href="https://x.test/a?b=1&amp;c=2">link</a></li></ul>';
    private const SAMPLE_SHA1 = '5d1bf13ece856635db4e21905b29df6c11d26c91';

    /** A description as it was typed, and the fingerprint it has once its misspelt word is corrected. */
    private const TYPED        = '<p>Dove Ultar Care shampoo makes straight hair silky and easy to comb, wash after wash.</p>';
    private const TYPED_SHA1   = '70010fd607e1795460ea1fe50c48a45a81d7d1dd';
    private const RESPELT_SHA1 = '312f2eea971d13c7bea208809ccbb1757e759a3b';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->dir = sys_get_temp_dir() . '/suglow-content-test-' . uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function product(string $name, array $extra = []): Product
    {
        $slug = \Illuminate\Support\Str::slug($name);

        return Product::create($extra + [
            'name' => $name, 'slug' => $slug, 'sku' => strtoupper(substr(md5($name), 0, 12)), 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    private function brandRow(string $name, ?string $slug = null): ProductBrand
    {
        return ProductBrand::create(['name' => $name, 'slug' => $slug ?? \Illuminate\Support\Str::slug($name), 'status' => Status::ACTIVE]);
    }

    /** Writes the content file and runs the command on it. */
    private function apply(array $products, array $brands = [], array $options = [], string $name = 'content.json'): \Illuminate\Testing\PendingCommand
    {
        $file = $this->dir . '/' . $name;
        File::put($file, json_encode(['version' => 1, 'brands' => $brands, 'products' => $products], JSON_UNESCAPED_UNICODE));

        return $this->artisan('products:apply-content', ['--file' => $file] + $options);
    }

    private function backupFile(): string
    {
        $files = File::glob($this->dir . '/backup-*.json');
        $this->assertCount(1, $files);

        return $files[0];
    }

    public function test_a_misspelt_name_is_corrected_and_the_old_address_redirects(): void
    {
        $soap = $this->product('Jonhson blossoms baby soap 75ml');

        $this->apply([[
            'id' => $soap->id, 'was' => 'Jonhson blossoms baby soap 75ml', 'name' => "Johnson's Blossoms Baby Soap 75g", 'reslug' => true,
        ]])->expectsOutputToContain('renamed, new address')->assertSuccessful();

        $soap->refresh();
        $this->assertSame("Johnson's Blossoms Baby Soap 75g", $soap->name);
        $this->assertSame('johnsons-blossoms-baby-soap-75g', $soap->slug);
        $this->assertSame('johnsons-blossoms-baby-soap-75g', SlugRedirect::target(SlugRedirect::PRODUCT, 'jonhson-blossoms-baby-soap-75ml'));

        // The page Google and old Facebook posts still point at.
        $this->get('/product/jonhson-blossoms-baby-soap-75ml')
            ->assertStatus(301)
            ->assertRedirect(url('/product/johnsons-blossoms-baby-soap-75g'));
        $this->get('/product/johnsons-blossoms-baby-soap-75g')->assertOk();
        // A slug that never was a product is still a real 404.
        $this->get('/product/never-existed')->assertNotFound();
    }

    public function test_the_product_api_follows_a_slug_a_browser_kept(): void
    {
        $toner = $this->product('rice tonner');

        $this->apply([['id' => $toner->id, 'was' => 'rice tonner', 'name' => 'Rice Toner', 'reslug' => true]])->assertSuccessful();

        $this->getJson('/api/frontend/product/show/rice-tonner?review_limit=3')
            ->assertStatus(301)
            ->assertRedirect(url('/api/frontend/product/show/rice-toner') . '?review_limit=3');
        $this->getJson('/api/frontend/product/show/rice-toner')->assertOk();
        $this->getJson('/api/frontend/product/show/never-existed')->assertNotFound();
    }

    public function test_capital_letters_alone_keep_the_address(): void
    {
        $cream = $this->product('cerave night cream');

        $this->apply([['id' => $cream->id, 'was' => 'cerave night cream', 'name' => 'CeraVe Night Cream', 'reslug' => false]])
            ->expectsOutputToContain('renamed')->assertSuccessful();

        $cream->refresh();
        $this->assertSame('CeraVe Night Cream', $cream->name);
        $this->assertSame('cerave-night-cream', $cream->slug);
        $this->assertSame(0, SlugRedirect::query()->count());
    }

    public function test_a_name_staff_changed_since_the_check_is_left_alone(): void
    {
        $serum = $this->product('Vitamin C Serum 30ml New Pack');

        $this->apply([['id' => $serum->id, 'was' => 'vitamn c serum', 'name' => 'Vitamin C Serum', 'reslug' => true]])
            ->expectsOutputToContain('name was changed since the check')->assertSuccessful();

        $this->assertSame('Vitamin C Serum 30ml New Pack', $serum->fresh()->name);
    }

    public function test_two_products_never_end_up_with_one_name(): void
    {
        $this->product('Rice Toner');
        $typo = $this->product('Rice Tonner');

        $this->apply([['id' => $typo->id, 'was' => 'Rice Tonner', 'name' => 'Rice Toner', 'reslug' => true]])
            ->expectsOutputToContain('another product already has the new name')->assertSuccessful();

        $this->assertSame('Rice Tonner', $typo->fresh()->name);
    }

    public function test_a_page_without_a_description_gets_one(): void
    {
        $mask = $this->product('Sheet Mask');

        $this->apply([['id' => $mask->id, 'description' => '<p>A soothing sheet mask for dry skin, soaked in a light essence that leaves the face soft.</p>']])
            ->expectsOutputToContain('description')->assertSuccessful();

        $this->assertStringContainsString('soothing sheet mask', $mask->fresh()->description);
    }

    public function test_a_description_somebody_wrote_is_kept_and_only_its_spelling_fixed(): void
    {
        $own  = '<p>Dove Ultar Care shampoo makes straight hair silky and easy to comb, wash after wash.</p>';
        $dove = $this->product('Dove Ultar Care Shampoo', ['description' => $own]);

        $this->apply([[
            'id' => $dove->id, 'was' => 'Dove Ultar Care Shampoo', 'name' => 'Dove Ultra Care Shampoo', 'reslug' => true,
            'words' => ['ultar' => 'Ultra'], 'description' => '<p>Text written for products that have none, which this one does not need at all.</p>',
        ]])->expectsOutputToContain('has its own description - left alone')->assertSuccessful();

        $this->assertSame('<p>Dove Ultra Care shampoo makes straight hair silky and easy to comb, wash after wash.</p>', $dove->fresh()->description);
    }

    public function test_overwrite_replaces_a_written_description(): void
    {
        $dove = $this->product('Dove Bar', ['description' => '<p>An older description that is long enough to count as written by somebody.</p>']);
        $new  = '<p>The new description, also long enough to be a real one for this beauty bar.</p>';

        $this->apply([['id' => $dove->id, 'description' => $new]], [], ['--overwrite' => true])->assertSuccessful();

        $this->assertSame($new, $dove->fresh()->description);
    }

    public function test_generated_seo_text_is_replaced_and_hand_written_seo_text_only_has_its_spelling_fixed(): void
    {
        $generated = $this->product('Fogg Czar Perfum 30ml');
        $written   = $this->product('Fogg Sultan Perfum 30ml');
        ProductSeo::create(['product_id' => $generated->id, 'title' => 'Fogg Czar Perfum 30ml Price in Bangladesh | Suglow', 'description' => 'Buy it.', 'meta_keyword' => '[]', 'generated_at' => now()]);
        ProductSeo::create(['product_id' => $written->id, 'title' => 'Fogg Sultan Perfum 30ml – Price in Bangladesh | Suglow', 'description' => 'Get Fogg Sultan Perfum at the lowest price.', 'meta_keyword' => 'fogg sultan perfum,perfume bd', 'generated_at' => null]);

        $seo = ['title' => 'Fogg Czar Perfume 30ml Price in Bangladesh | Suglow', 'description' => "Buy Fogg Czar Perfume 30ml in Bangladesh.\n\nQ: What is it?\nA perfume.", 'keywords' => ['fogg czar perfume price in bangladesh', 'ফগ পারফিউম']];
        $this->apply([
            ['id' => $generated->id, 'words' => ['perfum' => 'Perfume'], 'seo' => $seo],
            ['id' => $written->id, 'words' => ['perfum' => 'Perfume'], 'seo' => ['title' => 'Ours', 'description' => 'Ours.', 'keywords' => ['x']]],
        ])->expectsOutputToContain('has hand-written SEO text - left alone')->assertSuccessful();

        $row = $generated->fresh()->seo;
        $this->assertSame($seo['title'], $row->title);
        $this->assertSame($seo['description'], $row->description);
        $this->assertSame(['fogg czar perfume price in bangladesh', 'ফগ পারফিউম'], json_decode($row->meta_keyword, true));
        // Ours now counts as written: the daily generator must not replace it.
        $this->assertNull($row->generated_at);

        $kept = $written->fresh()->seo;
        $this->assertSame('Fogg Sultan Perfume 30ml – Price in Bangladesh | Suglow', $kept->title);
        $this->assertSame('Get Fogg Sultan Perfume at the lowest price.', $kept->description);
        // "perfume" was already right and must not become "perfumee".
        $this->assertSame('fogg sultan Perfume,perfume bd', $kept->meta_keyword);
    }

    public function test_tags_and_search_words_are_added_without_removing_any(): void
    {
        $serum = $this->product('Niacinamide Serum', ['search_terms' => 'niacin serum, brightening serum']);
        ProductTag::create(['product_id' => $serum->id, 'name' => 'Serum']);

        $row = ['id' => $serum->id, 'tags' => ['serum', 'niacinamide', 'oily skin'], 'search' => ['Brightening Serum', 'নিয়াসিনামাইড সিরাম']];
        $this->apply([$row])->assertSuccessful();
        $this->apply([$row])->expectsOutputToContain('0 product(s) and brand(s) updated.')->assertSuccessful();

        $serum->refresh();
        $this->assertSame(['Serum', 'niacinamide', 'oily skin'], $serum->tags()->orderBy('id')->pluck('name')->all());
        $this->assertSame('niacin serum, brightening serum, নিয়াসিনামাইড সিরাম', $serum->search_terms);
    }

    public function test_a_search_word_with_a_comma_in_it_is_added_once(): void
    {
        // The old spelling of a renamed product goes into its search words,
        // and 19 old names had a comma in them. The box is comma-separated,
        // so the term was split in two there and added again on every run.
        $wash = $this->product('Cetaphil Cleanser', ['search_terms' => 'cetaphil wash']);
        $row  = ['id' => $wash->id, 'search' => ['Cetaphil cleanser normal to oily, sensitive skin', 'face wash; gentle']];

        $this->apply([$row])->expectsOutputToContain('1 product(s) and brand(s) updated.')->assertSuccessful();
        $this->assertSame('cetaphil wash, Cetaphil cleanser normal to oily sensitive skin, face wash gentle', $wash->fresh()->search_terms);

        $this->apply([$row])->expectsOutputToContain('0 product(s) and brand(s) updated.')->assertSuccessful();
        $this->assertSame('cetaphil wash, Cetaphil cleanser normal to oily sensitive skin, face wash gentle', $wash->fresh()->search_terms);
    }

    public function test_a_second_run_changes_nothing_even_when_the_database_respaces_the_keywords(): void
    {
        $serum = $this->product('Glow serum 30ml');
        $row   = [
            'id' => $serum->id, 'was' => 'Glow serum 30ml', 'name' => 'Glow Serum 30ml',
            'description' => '<p>A light serum that sinks in fast and leaves the skin soft and bright all day long.</p>',
            'seo' => ['title' => 'Glow Serum 30ml Price in Bangladesh | Suglow', 'description' => 'Buy Glow Serum 30ml in Bangladesh.', 'keywords' => ['glow serum price in bangladesh', 'গ্লো সিরাম']],
            'tags' => ['serum'], 'search' => ['glow serum'],
        ];
        $this->apply([$row])->expectsOutputToContain('1 product(s) and brand(s) updated.')->assertSuccessful();

        // MySQL keeps a JSON column in its own form and hands it back with a
        // space after every comma: the text differs, the list does not. A
        // second run must still see the row as its own, not report 841
        // products as "hand-written SEO text - left alone".
        \Illuminate\Support\Facades\DB::table('product_seos')->where('product_id', $serum->id)
            ->update(['meta_keyword' => '["glow serum price in bangladesh", "গ্লো সিরাম"]']);

        $this->apply([$row])
            ->doesntExpectOutputToContain('left alone')
            ->expectsOutputToContain('0 product(s) and brand(s) updated.')
            ->assertSuccessful();
        $this->assertCount(1, File::glob($this->dir . '/backup-*.json'));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $oil = $this->product('body oill');

        $this->apply([['id' => $oil->id, 'was' => 'body oill', 'name' => 'Body Oil', 'reslug' => true, 'description' => '<p>A light body oil that sinks in fast and leaves the skin soft all day long.</p>', 'tags' => ['body oil']]], [], ['--dry-run' => true])
            ->expectsOutputToContain('Dry run - nothing changed.')->assertSuccessful();

        $oil->refresh();
        $this->assertSame('body oill', $oil->name);
        $this->assertNull($oil->description);
        $this->assertSame(0, $oil->tags()->count());
        $this->assertSame([], File::glob($this->dir . '/backup-*.json'));
    }

    public function test_a_brand_is_renamed_and_its_old_page_redirects(): void
    {
        $brand = $this->brandRow('HIMALOYA');
        $dove  = $this->brandRow('DOVE');

        $this->apply([], [
            ['id' => $brand->id, 'was' => 'HIMALOYA', 'name' => 'Himalaya'],
            ['id' => $dove->id, 'was' => 'DOVE', 'name' => 'Dove'],
        ])->expectsOutputToContain('renamed Himalaya, new address')->assertSuccessful();

        $this->assertSame(['Himalaya', 'himalaya'], [$brand->fresh()->name, $brand->fresh()->slug]);
        $this->assertSame('himalaya', SlugRedirect::target(SlugRedirect::PRODUCT_BRAND, 'himaloya'));
        // Capital letters only: the page stays where it is.
        $this->assertSame(['Dove', 'dove'], [$dove->fresh()->name, $dove->fresh()->slug]);
        $this->assertNull(SlugRedirect::target(SlugRedirect::PRODUCT_BRAND, 'dove'));
    }

    public function test_a_twin_brand_is_folded_into_the_real_one(): void
    {
        $real = $this->brandRow('SKIN1004');
        $twin = $this->brandRow('SKINIOO4');
        $pad  = $this->product('Spot Cover Patch', ['product_brand_id' => $twin->id]);

        $this->apply([], [['id' => $twin->id, 'was' => 'SKINIOO4', 'into' => $real->id]])
            ->expectsOutputToContain('folded into SKIN1004 (1 products)')->assertSuccessful();

        $this->assertSame($real->id, $pad->fresh()->product_brand_id);
        $this->assertSame(Status::INACTIVE, (int) $twin->fresh()->status);
        $this->assertSame('skin1004', SlugRedirect::target(SlugRedirect::PRODUCT_BRAND, 'skinioo4'));
    }

    public function test_a_product_filed_under_a_wrong_brand_moves_to_the_right_one(): void
    {
        $wrong = $this->brandRow('matte');
        $right = $this->brandRow('IMAGIC');
        $here  = $this->product('IMAGIC Matte Powder', ['product_brand_id' => $wrong->id]);
        $other = $this->product('Other Powder', ['product_brand_id' => $right->id]);

        $this->apply([
            ['id' => $here->id, 'brand' => ['from' => $wrong->id, 'to' => $right->id]],
            ['id' => $other->id, 'brand' => ['from' => $wrong->id, 'to' => 999999]],
        ])->assertSuccessful();

        $this->assertSame($right->id, $here->fresh()->product_brand_id);
        $this->assertSame($right->id, $other->fresh()->product_brand_id);
    }

    public function test_revert_puts_everything_back(): void
    {
        $brand = $this->brandRow('listering');
        $wash  = $this->product('listerine cool mint mouthwas', ['product_brand_id' => $brand->id]);
        ProductSeo::create(['product_id' => $wash->id, 'title' => 'Old title', 'description' => 'Old.', 'meta_keyword' => '[]', 'generated_at' => now()]);

        $this->apply([[
            'id' => $wash->id, 'was' => 'listerine cool mint mouthwas', 'name' => 'Listerine Cool Mint Mouthwash', 'reslug' => true,
            'description' => '<p>A cool mint mouthwash that freshens the breath and cleans where a brush cannot reach.</p>',
            'seo' => ['title' => 'New title', 'description' => 'New.', 'keywords' => ['listerine']], 'tags' => ['mouthwash'], 'search' => ['listrin'],
        ]], [['id' => $brand->id, 'was' => 'listering', 'name' => 'Listerine']])->assertSuccessful();

        $this->assertSame('listerine-cool-mint-mouthwash', $wash->fresh()->slug);

        $this->artisan('products:apply-content', ['--revert' => $this->backupFile()])
            ->expectsOutputToContain('2 product(s) and brand(s) put back as they were.')->assertSuccessful();

        $wash->refresh();
        $this->assertSame('listerine cool mint mouthwas', $wash->name);
        $this->assertSame('listerine-cool-mint-mouthwas', $wash->slug);
        $this->assertNull($wash->description);
        $this->assertSame('', (string) $wash->search_terms);
        $this->assertSame(0, $wash->tags()->count());
        $this->assertSame('Old title', $wash->seo->title);
        $this->assertNotNull($wash->seo->generated_at);
        $this->assertSame(['listering', 'listering'], [$brand->fresh()->name, $brand->fresh()->slug]);
        // The corrected address may be in a search engine by now: it points back.
        $this->assertSame('listerine-cool-mint-mouthwas', SlugRedirect::target(SlugRedirect::PRODUCT, 'listerine-cool-mint-mouthwash'));
        $this->get('/product/listerine-cool-mint-mouthwas')->assertOk();
    }

    public function test_one_failing_product_does_not_stop_the_rest(): void
    {
        $bad  = $this->product('Broken Gel');
        $good = $this->product('good gel');
        Product::updating(function (Product $product) use ($bad) {
            if ($product->id === $bad->id) {
                throw new \RuntimeException('disk full');
            }
        });

        $this->apply([
            ['id' => $bad->id, 'was' => 'Broken Gel', 'name' => 'Fixed Gel', 'reslug' => true, 'tags' => ['gel']],
            ['id' => $good->id, 'was' => 'good gel', 'name' => 'Good Gel', 'reslug' => false],
        ])->expectsOutputToContain('failed - disk full')->expectsOutputToContain('1 failed')->assertFailed();

        // Nothing half-done on the failed one: no tag without the rename.
        $this->assertSame('Broken Gel', $bad->fresh()->name);
        $this->assertSame(0, $bad->tags()->count());
        $this->assertSame('Good Gel', $good->fresh()->name);
    }

    public function test_a_missing_or_foreign_file_is_an_error(): void
    {
        $this->artisan('products:apply-content', ['--file' => $this->dir . '/nope.json'])
            ->expectsOutputToContain('No content file')->assertFailed();

        File::put($this->dir . '/other.json', json_encode(['hello' => 'world']));
        $this->artisan('products:apply-content', ['--file' => $this->dir . '/other.json'])
            ->expectsOutputToContain('is not a product content file')->assertFailed();
    }

    /** A product with a description and an SEO row somebody typed. */
    private function writtenProduct(string $description): Product
    {
        $dove = $this->product('Dove Care Shampoo 340ml', ['description' => $description]);
        ProductSeo::create(['product_id' => $dove->id, 'title' => 'Typed title', 'description' => 'Typed by the shop.', 'meta_keyword' => 'dove shampoo', 'generated_at' => null]);

        return $dove;
    }

    /** A researched row for it: the text, and the fingerprint of the description it was written to replace. */
    private function rewriteRow(Product $product, array $extra = []): array
    {
        return $extra + [
            'id'          => $product->id,
            'description' => '<p>Researched text about this shampoo, written after reading the pages the brand has for it.</p>',
            'replaces'    => [self::SAMPLE_SHA1],
            'seo'         => ['title' => 'Dove Care Shampoo 340ml Price in Bangladesh | Suglow', 'description' => 'Buy Dove Care Shampoo 340ml in Bangladesh.', 'keywords' => ['dove care shampoo price in bangladesh']],
        ];
    }

    public function test_the_fingerprint_is_the_one_the_build_script_computes(): void
    {
        $this->assertSame(self::SAMPLE_SHA1, ApplyProductContent::fingerprint(self::SAMPLE_HTML));
        $this->assertSame(self::TYPED_SHA1, ApplyProductContent::fingerprint(self::TYPED));
        // No letter and no digit: nothing to compare, so never a match.
        $this->assertSame('', ApplyProductContent::fingerprint('<p>🔥 — !</p>'));
        $this->assertSame('', ApplyProductContent::fingerprint(''));
    }

    public function test_a_researched_rewrite_replaces_a_description_that_is_still_the_one_that_was_read(): void
    {
        $dove = $this->writtenProduct(self::SAMPLE_HTML);
        $row  = $this->rewriteRow($dove);

        // No --overwrite: the row itself says which text it may replace.
        $this->apply([$row])->expectsOutputToContain('description rewritten')->assertSuccessful();

        $dove->refresh();
        $this->assertSame($row['description'], $dove->description);
        // The SEO text goes with the description it was written for.
        $this->assertSame($row['seo']['title'], $dove->seo->title);
        $this->assertSame($row['seo']['description'], $dove->seo->description);
        $this->assertNull($dove->seo->generated_at);
    }

    public function test_a_rewrite_leaves_alone_a_description_that_was_edited_since_it_was_read(): void
    {
        $edited = self::SAMPLE_HTML . '<p>New: now also in a 650ml family bottle.</p>';
        $dove   = $this->writtenProduct($edited);

        $this->apply([$this->rewriteRow($dove)])
            ->expectsOutputToContain('description was changed since the check - left alone')
            ->expectsOutputToContain('0 product(s) and brand(s) updated.')
            ->assertSuccessful();

        $dove->refresh();
        $this->assertSame($edited, $dove->description);
        // Its SEO text was not typed for our description: it stays too.
        $this->assertSame(['Typed title', 'Typed by the shop.'], [$dove->seo->title, $dove->seo->description]);
    }

    public function test_a_rewrite_accepts_the_old_text_with_or_without_its_spelling_fix_whatever_the_markup(): void
    {
        // The first content file corrects a misspelt word inside a description
        // somebody wrote ("Ultar" becomes "Ultra"), so the old text has two
        // forms on the server; and an editor can wrap the same words in other
        // tags without anybody having changed what the page says.
        $typed   = $this->product('Dove Ultar Care Shampoo', ['description' => self::TYPED]);
        $respelt = $this->product('Dove Ultra Care Shampoo', ['description' => '<div><p>Dove&nbsp;<strong>Ultra</strong> Care shampoo makes straight hair silky<br>and easy to comb, wash after wash.</p></div>']);
        $new     = '<p>Researched text about this shampoo, long enough to count as a real description.</p>';

        $this->apply([
            ['id' => $typed->id, 'description' => $new, 'replaces' => [self::TYPED_SHA1, self::RESPELT_SHA1]],
            ['id' => $respelt->id, 'description' => $new, 'replaces' => [self::TYPED_SHA1, self::RESPELT_SHA1]],
        ])->expectsOutputToContain('2 product(s) and brand(s) updated.')->assertSuccessful();

        $this->assertSame($new, $typed->fresh()->description);
        $this->assertSame($new, $respelt->fresh()->description);
    }

    public function test_a_second_run_of_a_rewrite_changes_nothing(): void
    {
        $dove = $this->writtenProduct(self::SAMPLE_HTML);
        $row  = $this->rewriteRow($dove, ['tags' => ['shampoo'], 'search' => ['dove shampoo']]);

        $this->apply([$row])->expectsOutputToContain('1 product(s) and brand(s) updated.')->assertSuccessful();
        $this->apply([$row])
            ->doesntExpectOutputToContain('left alone')
            ->expectsOutputToContain('0 product(s) and brand(s) updated.')
            ->assertSuccessful();

        $this->assertCount(1, File::glob($this->dir . '/backup-*.json'));
    }

    public function test_a_rewrite_dry_run_says_what_it_would_replace_and_changes_nothing(): void
    {
        $dove = $this->writtenProduct(self::SAMPLE_HTML);

        $this->apply([$this->rewriteRow($dove)], [], ['--dry-run' => true])
            ->expectsOutputToContain('description rewritten')
            ->expectsOutputToContain('Dry run - nothing changed. 1 product(s) and brand(s) would be updated.')
            ->assertSuccessful();

        $dove->refresh();
        $this->assertSame(self::SAMPLE_HTML, $dove->description);
        $this->assertSame('Typed title', $dove->seo->title);
        $this->assertSame([], File::glob($this->dir . '/backup-*.json'));
    }

    public function test_revert_puts_the_old_description_and_seo_text_back_after_a_rewrite(): void
    {
        $dove = $this->writtenProduct(self::SAMPLE_HTML);

        $this->apply([$this->rewriteRow($dove, ['tags' => ['shampoo']])])->assertSuccessful();
        $this->assertNotSame(self::SAMPLE_HTML, $dove->fresh()->description);

        $this->artisan('products:apply-content', ['--revert' => $this->backupFile()])
            ->expectsOutputToContain('1 product(s) and brand(s) put back as they were.')->assertSuccessful();

        $dove->refresh();
        $this->assertSame(self::SAMPLE_HTML, $dove->description);
        $this->assertSame(['Typed title', 'Typed by the shop.', 'dove shampoo'], [$dove->seo->title, $dove->seo->description, $dove->seo->meta_keyword]);
        $this->assertNull($dove->seo->generated_at);
        $this->assertSame(0, $dove->tags()->count());
    }

    public function test_a_name_corrected_a_second_time_is_accepted_from_either_earlier_name(): void
    {
        // The rewrite file corrects a few names again. Its row names both what
        // was typed and what the first file made of it, so it works whether or
        // not the first file has been applied; a name staff changed is neither.
        $typed  = $this->product('nivea men deep anti clean (100ml)');
        $first  = $this->product('Nivea Men Deep Anti Clean (50ml)');
        $edited = $this->product('Nivea Men Charcoal Wash New Pack');
        $was    = fn (string $size) => ["nivea men deep anti clean ({$size})", "Nivea Men Deep Anti Clean ({$size})"];

        $this->apply([
            ['id' => $typed->id, 'was' => $was('100ml'), 'name' => 'Nivea Men Deep Clean Face & Beard Wash 100ml', 'reslug' => true],
            ['id' => $first->id, 'was' => $was('50ml'), 'name' => 'Nivea Men Deep Clean Face & Beard Wash 50ml', 'reslug' => true],
            ['id' => $edited->id, 'was' => $was('75ml'), 'name' => 'Nivea Men Deep Clean Face & Beard Wash 75ml', 'reslug' => true],
        ])->expectsOutputToContain('name was changed since the check')->assertSuccessful();

        $this->assertSame('Nivea Men Deep Clean Face & Beard Wash 100ml', $typed->fresh()->name);
        $this->assertSame('Nivea Men Deep Clean Face & Beard Wash 50ml', $first->fresh()->name);
        $this->assertSame('nivea-men-deep-clean-face-beard-wash-50ml', $first->fresh()->slug);
        $this->assertSame('Nivea Men Charcoal Wash New Pack', $edited->fresh()->name);
    }

    public function test_the_backup_is_named_after_the_file_it_undoes(): void
    {
        // Two files are applied one after the other on the server. The backup
        // of the second must not be mistaken for, or written over, the first's.
        $soap = $this->product('rose soap');

        $this->apply([['id' => $soap->id, 'was' => 'rose soap', 'name' => 'Rose Soap']])->assertSuccessful();
        $this->apply([['id' => $soap->id, 'tags' => ['soap']]], [], [], 'rewrite.json')->assertSuccessful();

        // The first file's backup keeps the name the first deploy note gives.
        $this->assertCount(1, File::glob($this->dir . '/backup-2*.json'));
        $this->assertCount(1, File::glob($this->dir . '/backup-rewrite-2*.json'));
    }

    public function test_the_summary_counts_only_what_this_run_did(): void
    {
        // One console application serves every run inside a process (a test,
        // a script applying two files): the count per kind of change printed
        // at the end must start from nothing each time.
        $soap = $this->product('rose soap');
        $row  = ['id' => $soap->id, 'was' => 'rose soap', 'name' => 'Rose Soap'];

        $this->apply([$row])->expectsOutputToContain('1 product(s) and brand(s) updated.')->assertSuccessful();
        $this->apply([$row])
            ->doesntExpectOutputToContain('renamed')
            ->expectsOutputToContain('0 product(s) and brand(s) updated.')
            ->assertSuccessful();
    }

    public function test_the_admin_product_form_also_leaves_a_redirect_behind(): void
    {
        // The service the admin's edit form calls remembers the old address
        // too, so a rename by staff no longer kills the page Google ranked.
        $source = file_get_contents(app_path('Services/ProductService.php'));
        $this->assertSame(2, substr_count($source, 'SlugRedirect::remember(SlugRedirect::PRODUCT, $oldSlug, $slug)'));
    }
}
