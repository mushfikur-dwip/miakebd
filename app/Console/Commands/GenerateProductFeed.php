<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Models\Product;
use App\Services\MetaConversionsService;
use App\Support\ProductSeoContent;
use App\Support\SeoSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * The product catalogue feed: public/feeds/products.xml.
 *
 * One file, two readers. Meta Commerce Manager reads it as the catalogue that
 * Advantage+ catalogue ads draw from - "viewed this serum" becomes an ad for
 * that serum at today's price - and Google Merchant Center reads it for the
 * free product listings in Google's Shopping tab. Both accept Google's RSS 2.0
 * product format, so it is written once in that.
 *
 * `g:id` is the same value the pixel and the Conversions API send as
 * content_ids (META_CONTENT_ID), which is the whole point: an event only
 * becomes a product ad when its id is found in here.
 *
 * Every figure comes from the helpers the product page's structured data uses
 * - price, sale price, stock, GTIN - so the feed, the page and the markup
 * cannot disagree. Both platforms disapprove items where they do.
 *
 * Left out on purpose, because both platforms would reject them with a
 * warning: POS-only products, and products whose only picture is the
 * placeholder. The count of each is printed so they can be fixed at source.
 *
 * Scheduled hourly (routes/console.php). Written to a temporary file and moved
 * into place, so a platform fetching mid-write never gets half a feed.
 */
class GenerateProductFeed extends Command
{
    protected $signature = 'feeds:products {--path= : Where to write it (default public/feeds/products.xml)}';

    protected $description = 'Write the product catalogue feed for Meta Commerce Manager and Google Merchant Center';

    /** @var array<int,?string> category id => path, so each category is walked once. */
    private array $types = [];

    public function handle(MetaConversionsService $meta): int
    {
        $path = $this->option('path') ?: public_path('feeds/products.xml');
        File::ensureDirectoryExists(dirname($path));
        $temporary = $path . '.tmp';

        // The same catalogue for AI shopping agents: products.jsonl beside the
        // RSS file, one product per line in the OpenAI product feed format
        // (developers.openai.com/commerce/specs/feed). Written from the same
        // loop and helpers, so the two feeds cannot disagree.
        $jsonPath      = preg_replace('/\.xml$/i', '', $path) . '.jsonl';
        $jsonTemporary = $jsonPath . '.tmp';
        $json          = fopen($jsonTemporary, 'w');
        $jsonWritten   = 0;
        $noBrand       = 0;

        $siteUrl = rtrim((string) config('app.url'), '/');

        $xml = new \XMLWriter();
        $xml->openUri($temporary);
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
        $xml->startElement('channel');
        $xml->writeElement('title', 'Suglow');
        $xml->writeElement('link', $siteUrl);
        $xml->writeElement('description', 'Authentic cosmetics and skincare, delivered across Bangladesh.');

        $written     = 0;
        $noImage     = 0;
        $noPrice     = 0;
        $missingFile = [];
        // The ids behind each count, so the owner can open those products
        // instead of being told a number. Capped at 50 per reason: the log
        // line is read by a person, and 1,000 ids is not read by anyone.
        $leftOut     = ['no photo' => [], 'no price' => [], 'no brand' => []];

        Product::query()
            ->with(['media', 'brand', 'category', 'variations', 'seo'])
            ->withSum('stockItems', 'quantity')
            ->where('status', Status::ACTIVE)
            ->storefront()
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->withReviewRating()
            ->chunk(200, function ($products) use ($xml, $json, $meta, $siteUrl, &$written, &$noImage, &$noPrice, &$missingFile, &$jsonWritten, &$noBrand, &$leftOut) {
                foreach ($products as $product) {
                    // Only photos whose file is really on disk. Ten products
                    // had media rows whose files were gone (uploads 1685-1727,
                    // September 2026): their image links 404'd, and Meta and
                    // Google reject a catalogue item whose image cannot be
                    // fetched. Better left out, and reported, until re-uploaded.
                    $previews = $product->previews;
                    $media    = $product->getMedia('product')->values();
                    $present  = [];
                    foreach ($previews as $index => $url) {
                        if ($url && isset($media[$index]) && $this->fileExists($media[$index])) {
                            $present[] = $url;
                        }
                    }

                    if ($previews && !$present) {
                        $missingFile[] = $product->id;
                    }

                    // Absolute, whatever the storage disk is configured to
                    // return: both platforms reject a relative image link.
                    $images = array_values(array_map(
                        fn ($url) => str_starts_with($url, '/') && !str_starts_with($url, '//') ? $siteUrl . $url : $url,
                        $present
                    ));

                    if (!$images) {
                        $noImage++;
                        $this->note($leftOut, 'no photo', $product->id);
                        continue;
                    }

                    $pricing = SeoSchema::pricing($product);

                    if ($pricing['regular'] <= 0) {
                        $noPrice++;
                        $this->note($leftOut, 'no price', $product->id);
                        continue;
                    }

                    $this->item($xml, $product, $meta->contentId($product), $images, $pricing, $siteUrl);
                    $written++;

                    if ($this->jsonItem($json, $product, $meta->contentId($product), $images, $pricing, $siteUrl)) {
                        $jsonWritten++;
                    } else {
                        $noBrand++;
                        $this->note($leftOut, 'no brand', $product->id);
                    }
                }
            });

        $xml->endElement(); // channel
        $xml->endElement(); // rss
        $xml->endDocument();
        $xml->flush();
        unset($xml);

        File::move($temporary, $path);

        fclose($json);
        File::move($jsonTemporary, $jsonPath);

        $this->info("Wrote {$written} products to feeds/products.xml.");
        $this->info("Wrote {$jsonWritten} products to " . basename($jsonPath) . ' for AI agents'
            . ($noBrand ? " ({$noBrand} left out: the agent feed requires a real brand; run brands:backfill)" : '') . '.');
        if ($noImage || $noPrice) {
            $this->warn("Left out {$noImage} with no product photo and {$noPrice} with no price - add them in the admin panel to include them.");
        }

        // Printed AND logged: the feed is regenerated hourly by cron, where
        // nobody reads stdout, and these three counts are the whole reason
        // two thirds of the catalogue was missing from Google Shopping, the
        // Meta catalogue and the agent feed without anyone noticing.
        if ($summary = $this->leftOutSummary([
            'no photo' => [$noImage, $leftOut['no photo']],
            'no price' => [$noPrice, $leftOut['no price']],
            'no brand' => [$noBrand, $leftOut['no brand']],
        ])) {
            $this->warn($summary);
            \Illuminate\Support\Facades\Log::warning('Product feed: ' . $summary);
        }

        if ($missingFile) {
            $message = 'Photo file missing on disk for product ids ' . implode(', ', $missingFile) . ' - re-upload their photos.';
            $this->warn($message);
            \Illuminate\Support\Facades\Log::warning('Product feed: ' . $message);
        }

        return self::SUCCESS;
    }

    /**
     * Remember a product id behind one of the "left out" counts, up to 50.
     *
     * @param  array<string,list<int>>  $leftOut
     */
    private function note(array &$leftOut, string $reason, int $id): void
    {
        if (count($leftOut[$reason]) < 50) {
            $leftOut[$reason][] = $id;
        }
    }

    /**
     * "left out of the feeds - no photo: 12 (41, 58, ...)" - the reasons that
     * actually bit, each with its real count and the first 50 ids.
     *
     * @param  array<string,array{0: int, 1: list<int>}>  $leftOut
     */
    private function leftOutSummary(array $leftOut): ?string
    {
        $parts = [];

        foreach ($leftOut as $reason => [$count, $ids]) {
            if ($count > 0) {
                $parts[] = $reason . ': ' . $count . ' (' . implode(', ', $ids)
                    . ($count > count($ids) ? ', ...' : '') . ')';
            }
        }

        return $parts === []
            ? null
            : 'left out of the feeds - ' . implode(', ', $parts)
                . ' - fix these in the admin panel (no brand only affects the AI agent feed).';
    }

    /**
     * Whether the file the image link points at exists: the preview
     * conversion when it was generated, otherwise the original.
     */
    private function fileExists(\Spatie\MediaLibrary\MediaCollections\Models\Media $media): bool
    {
        try {
            if ($media->hasGeneratedConversion('preview') && is_file($media->getPath('preview'))) {
                return true;
            }

            return is_file($media->getPath());
        } catch (\Throwable $e) {
            // A disk that cannot be stat'ed (not local): keep the old behaviour.
            return true;
        }
    }

    private function item(\XMLWriter $xml, Product $product, string $id, array $images, array $pricing, string $siteUrl): void
    {
        $xml->startElement('item');

        $xml->writeElement('g:id', $id);
        $xml->writeElement('g:title', SeoSchema::limit(SeoSchema::cleanName($product->name), 150));
        $xml->writeElement('g:description', SeoSchema::limit($this->description($product), 5000));
        $xml->writeElement('g:link', $siteUrl . '/product/' . rawurlencode($product->slug));
        $xml->writeElement('g:image_link', $images[0]);
        foreach (array_slice($images, 1, 10) as $image) {
            $xml->writeElement('g:additional_image_link', $image);
        }

        $xml->writeElement('g:availability', SeoSchema::isInStock($product) ? 'in_stock' : 'out_of_stock');
        $xml->writeElement('g:condition', 'new');
        $xml->writeElement('g:price', number_format($pricing['regular'], 2, '.', '') . ' BDT');
        if ($pricing['on_sale']) {
            $xml->writeElement('g:sale_price', number_format($pricing['current'], 2, '.', '') . ' BDT');
            $xml->writeElement('g:sale_price_effective_date', $pricing['sale_starts'] . '/' . $pricing['sale_ends']);
        }

        $brand = SeoSchema::brandName($product);
        $gtin  = SeoSchema::gtinFor($product);

        if ($brand) {
            $xml->writeElement('g:brand', $brand);
        }
        if ($gtin) {
            $xml->writeElement('g:gtin', (string) reset($gtin));
        }
        // Without a manufacturer barcode the product cannot be matched to a
        // global catalogue entry; saying so is what stops Google flagging
        // every such item as "missing GTIN".
        if (!$gtin) {
            $xml->writeElement('g:identifier_exists', 'no');
        }

        if ($type = $this->productType($product)) {
            $xml->writeElement('g:product_type', $type);
        }

        $xml->endElement();
    }

    /**
     * One products.jsonl line in the OpenAI product feed format, or false
     * when the product cannot be listed: the spec requires a real brand.
     *
     * @param  resource  $handle
     */
    private function jsonItem($handle, Product $product, string $id, array $images, array $pricing, string $siteUrl): bool
    {
        $facts = ProductSeoContent::nameFacts($product);
        // The brand row first; failing that, the brand the product's own name
        // states ("Dove Micellar ... Shampoo"), which is the same value
        // `brands:backfill` would attach and what the page's fact table and
        // the generated text already show. 85% of the catalogue is filed under
        // the placeholder brand, and dropping all of it left the agent feed
        // with 229 of 1,553 products.
        $brand = SeoSchema::brandName($product) ?: ($facts['brand'] ?: null);

        if (!$brand) {
            return false;
        }

        $gtin  = SeoSchema::gtinFor($product);
        $count = (int) $product->rating_star_count;

        $row = [
            'item_id'                 => $id,
            'title'                   => SeoSchema::limit(SeoSchema::cleanName($product->name), 150),
            'description'             => SeoSchema::limit($this->description($product), 5000),
            'url'                     => $siteUrl . '/product/' . rawurlencode($product->slug),
            'brand'                   => $brand,
            'seller_name'             => 'Suglow',
            'seller_url'              => $siteUrl,
            'image_url'               => $images[0],
            'additional_image_urls'   => array_values(array_slice($images, 1, 10)) ?: null,
            'availability'            => SeoSchema::isInStock($product) ? 'in_stock' : 'out_of_stock',
            'price'                   => number_format($pricing['regular'], 2, '.', '') . ' BDT',
            'sale_price'              => $pricing['on_sale'] ? number_format($pricing['current'], 2, '.', '') . ' BDT' : null,
            'gtin'                    => $gtin ? (string) reset($gtin) : null,
            'condition'               => 'new',
            'product_category'        => $this->productType($product),
            'size'                    => $facts['size'] ?? null,
            'is_eligible_search'      => true,
            'is_eligible_checkout'    => false,
            'shipping_price'          => number_format(SeoSchema::shippingRate(), 2, '.', '') . ' BDT',
            'accepts_returns'         => true,
            'return_deadline_in_days' => 7,
            'review_count'            => $count > 0 ? $count : null,
            'star_rating'             => $count > 0 ? number_format((float) $product->rating_star / $count, 2, '.', '') : null,
        ];

        fwrite($handle, json_encode(
            array_filter($row, fn ($value) => $value !== null && $value !== ''),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n");

        return true;
    }

    /** The whole written description, or the generated one. */
    private function description(Product $product): string
    {
        if (!SeoSchema::hasRealDescription($product)) {
            return SeoSchema::fallbackDescription($product);
        }

        $paragraphs = SeoSchema::paragraphs($product->description ?: $product->seo?->description);

        return $paragraphs ? implode("\n", $paragraphs) : SeoSchema::description($product);
    }

    /** "Skin Care > Face Wash": the shop's own category path. */
    private function productType(Product $product): ?string
    {
        $category = $product->category;

        if (!$category) {
            return null;
        }

        if (array_key_exists($category->id, $this->types)) {
            return $this->types[$category->id];
        }

        try {
            $names = $category->ancestorsAndSelf()->get()
                ->sortBy('depth')
                ->map(fn ($node) => SeoSchema::cleanName($node->name))
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            $names = [SeoSchema::cleanName($category->name)];
        }

        return $this->types[$category->id] = $names ? implode(' > ', $names) : null;
    }
}
