<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Order;
use App\Models\Product;
use App\Models\Stock;
use Illuminate\Database\Eloquent\Builder;

/**
 * The words a brand or category page is read by - by Google, and by the
 * answer engines (ChatGPT, Perplexity, Google's AI Overviews) that quote a
 * page rather than rank it.
 *
 * WHY THIS EXISTS: those pages were a heading and a grid of product cards.
 * Nothing on them answered what a shopper actually asks - "how much is CeraVe
 * in Bangladesh", "is it original", "can I pay cash on delivery" - so there
 * was nothing for an answer engine to cite and little for Google to rank
 * beyond the title. Every answer here is built from live data (the real price
 * range, the real best sellers by units sold) or from claims the shop already
 * makes site-wide; nothing is invented per page.
 *
 * One builder feeds the crawler fallback, the FAQPage markup and the section
 * the shop page renders (via /api/frontend/collection-seo), so what the markup
 * claims is always what the page shows.
 */
class CollectionSeo
{
    public const BRAND = 'brand';
    public const CATEGORY = 'category';
    // /product-type and /concern pages (CollectionMetaResolver) read like a
    // category: products from several brands.
    public const TYPE = 'type';
    public const CONCERN = 'concern';
    // /korean-skincare: products of one country; its answers name that
    // country as the source instead of the five-country list.
    public const ORIGIN = 'origin';
    // /best/{type}-for-{concern}: the products that match both columns. Reads
    // like a concern page with one extra question, the one the page is for.
    public const PAIR = 'best';

    // Public: the generated product text and the product questions state the
    // same sourcing, outlets and delivery cities as every brand and category
    // page, so no two pages can disagree about them.
    public const SOURCES = 'South Korea, Japan, Malaysia, Thailand and Indonesia';
    public const OUTLETS = "Shop No. 52, Level 1, RAMC Shopping Complex, and Prime Medical College Gate, Badarganj Road";
    public const CITIES = 'Dhaka, Chittagong, Sylhet, Khulna, Rajshahi, Barisal and Rangpur';

    private const BEST_SELLERS = 3;
    private const NAMED_RELATED = 6;

    /**
     * Current selling prices of these products, lowest and highest.
     *
     * @return array{0: ?float, 1: ?float, 2: ?array, 3: ?array} min, max, and the cheapest / dearest product as [name, price]
     */
    public static function prices(Builder $products): array
    {
        $priced = (clone $products)
            ->with('variations:id,product_id')
            ->get(['id', 'name', 'selling_price', 'variation_price', 'discount', 'offer_start_date', 'offer_end_date'])
            ->map(fn (Product $product) => [
                'name'  => SeoSchema::cleanName($product->name),
                'price' => SeoSchema::pricing($product)['current'],
            ])
            ->filter(fn ($row) => $row['price'] > 0 && $row['name'] !== '')
            ->sortBy('price')
            ->values();

        if ($priced->isEmpty()) {
            return [null, null, null, null];
        }

        return [$priced->first()['price'], $priced->last()['price'], $priced->first(), $priced->last()];
    }

    /**
     * The products customers actually bought most, by units sold.
     *
     * A sale writes a negative stock row against the order; a reversal writes
     * it back, so the net is what really left. Only ACTIVE rows: an online
     * order still waiting for its payment has sold nothing yet.
     *
     * @return array<int,array{name: string, url: string}>
     */
    public static function bestSellers(Builder $products, int $limit = self::BEST_SELLERS): array
    {
        $sold = Stock::query()
            ->where('model_type', Order::class)
            ->where('status', Status::ACTIVE)
            ->whereIn('product_id', (clone $products)->select('products.id'))
            ->selectRaw('product_id, -SUM(quantity) as sold')
            ->groupBy('product_id')
            ->havingRaw('-SUM(quantity) > 0')
            ->orderByDesc('sold')
            ->orderBy('product_id')
            ->limit($limit)
            ->pluck('sold', 'product_id');

        if ($sold->isEmpty()) {
            return [];
        }

        $names = Product::whereIn('id', $sold->keys())->get(['id', 'name', 'slug'])->keyBy('id');

        return $sold->keys()
            ->map(fn ($id) => $names->get($id))
            ->filter()
            ->map(fn (Product $product) => [
                'name' => SeoSchema::cleanName($product->name),
                'url'  => self::siteUrl() . '/product/' . rawurlencode($product->slug),
            ])
            ->values()
            ->all();
    }

    /**
     * The cheapest products of a page that a shopper can actually order now,
     * with their current prices.
     *
     * The "which X is best for Y" answer states these as facts - the lowest
     * prices in stock - rather than a recommendation the shop cannot make.
     * Availability goes through the one rule StorefrontStock::reported().
     *
     * @return array<int,array{name: string, url: string, price: float}>
     */
    public static function cheapestInStock(Builder $products, int $limit = self::BEST_SELLERS): array
    {
        return (clone $products)
            // select() BEFORE withSum(), or select() replaces the column list
            // and the stock subquery is thrown away (every row "out of stock").
            ->select(['id', 'name', 'slug', 'selling_price', 'variation_price', 'discount',
                'offer_start_date', 'offer_end_date', 'can_purchasable', 'show_stock_out'])
            ->with('variations:id,product_id')
            ->withSum('stockItems', 'quantity')
            ->get()
            ->filter(fn (Product $product) => SeoSchema::isInStock($product))
            ->map(fn (Product $product) => [
                'name'  => SeoSchema::cleanName($product->name),
                'url'   => self::siteUrl() . '/product/' . rawurlencode((string) $product->slug),
                'price' => SeoSchema::pricing($product)['current'],
            ])
            ->filter(fn (array $row) => $row['price'] > 0 && $row['name'] !== '')
            ->sortBy('price')
            ->take($limit)
            ->values()
            ->all();
    }

    public static function money(float $amount): string
    {
        return '৳' . number_format(round($amount), 0);
    }

    /** "৳1,350–৳5,430", or one figure when every product costs the same. */
    public static function range(?float $min, ?float $max): ?string
    {
        if ($min === null || $max === null) {
            return null;
        }

        return round($min) === round($max) ? self::money($min) : self::money($min) . '–' . self::money($max);
    }

    /**
     * The search-result description: the price first, because "price in
     * Bangladesh" is how shoppers here phrase the search and a figure in the
     * snippet is what earns the click.
     */
    public static function description(string $name, int $count, ?string $range, bool $fashion = false): string
    {
        // A fashion category (App\Support\Fashion) says what is true of it:
        // "authentic" is the cosmetics shop's claim about imported brands.
        if ($fashion) {
            $offer = ($count > 1 ? "Shop {$count} {$name} items" : "Shop {$name}")
                . ' at Suglow with cash on delivery and ' . ProductSeoContent::RETURN_DAYS . '-day returns.';
        } else {
            $offer = $count > 1
                ? "Shop {$count} authentic {$name} products at Suglow with cash on delivery."
                : "Shop authentic {$name} at Suglow with cash on delivery.";
        }

        return SeoSchema::limit(
            ($range ? "{$name} price in Bangladesh: {$range}. " : '') . $offer . ' Call ' . SiteSchema::PHONE_TEXT . '.',
            158
        );
    }

    /** Admin-written text split into paragraphs on blank lines. */
    public static function paragraphs(?string $text): array
    {
        $text = trim(str_replace("\r\n", "\n", (string) $text));

        if ($text === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($block) => SeoSchema::plainText($block),
            preg_split('/\n\s*\n/', $text)
        ), fn ($block) => $block !== ''));
    }

    /**
     * Intro, questions and related links for one page.
     *
     * @param  array{
     *     kind: string, name: string, count: int,
     *     min: ?float, max: ?float, cheapest: ?array, dearest: ?array,
     *     best_sellers: array, related: array, own_text: ?string, admin_text: ?string
     * }  $facts
     * @return array{heading: string, intro: string[], faqs: array, related_heading: string, related: array}
     */
    public static function content(array $facts): array
    {
        $name     = $facts['name'];
        $isBrand  = $facts['kind'] === self::BRAND;
        $count    = (int) $facts['count'];
        $range    = self::range($facts['min'], $facts['max']);
        $related  = $facts['related'];
        // Where these products are imported from: one country on an origin
        // page, the shop's five everywhere else.
        $sources  = $facts['sources'] ?? self::SOURCES;

        $intro = self::paragraphs($facts['admin_text'] ?? null);

        if ($intro === []) {
            $own = SeoSchema::plainText($facts['own_text'] ?? null);
            if (mb_strlen($own) > 60) {
                $intro[] = $own;
            }
            if ($count > 0) {
                $intro[] = !empty($facts['fashion'])
                    ? self::fashionIntro($name, $count, $range, $related)
                    : self::generatedIntro($name, $isBrand, $count, $range, $related, $sources);
            }
        }

        // A fashion category: the other names it is searched by - English,
        // Banglish and Bangla (App\Support\FashionTerms) - so the page
        // matches "sharee" and "শাড়ি" as well as "saree".
        $synonyms = !empty($facts['fashion']) ? ($facts['synonyms'] ?? []) : [];
        if ($count > 0 && $synonyms !== []) {
            $intro[] = 'Also searched as ' . self::listNames(array_map(fn (string $synonym) => ['name' => $synonym], $synonyms))
                . ": this page lists every {$name} item at Suglow with today's price, delivered anywhere in Bangladesh.";
        }

        // An origin page: every other name the range is asked for by
        // ("K-beauty", "Korean cosmetics"), so the page matches the question
        // however it is phrased, and what the list covers.
        $origin = $facts['origin'] ?? null;
        if ($count > 0 && is_array($origin) && !empty($origin['synonyms'])) {
            $intro[] = 'Also called ' . self::listNames(array_map(fn (string $synonym) => ['name' => $synonym], $origin['synonyms']))
                . ": this page is the complete list of {$origin['adjective']} products at Suglow with today's prices — serums, toners, sunscreens, cleansers, moisturizers, sheet masks and makeup — "
                . 'delivered anywhere in Bangladesh and sold in both Rangpur stores.';
        }

        // The published product-type pages among these products: a second
        // row of links under a brand or category listing.
        $types = $facts['types'] ?? [];

        return [
            'heading'         => "About {$name} in Bangladesh",
            'intro'           => $intro,
            'faqs'            => $count > 0 ? self::faqs($facts, $range) : [],
            'related_heading' => $isBrand ? "Shop {$name} by category" : "{$name} brands at Suglow",
            'related'         => $related,
            'types_heading'   => $types !== [] ? "Shop {$name} by type" : '',
            'types'           => $types,
        ];
    }

    private static function generatedIntro(string $name, bool $isBrand, int $count, ?string $range, array $related, string $sources = self::SOURCES): string
    {
        $what  = $count > 1 ? "{$count} original {$name} products" : "original {$name}";
        $price = $range ? (str_contains($range, '–') ? ', priced from ' . str_replace('–', ' to ', $range) : ", at {$range}") : '';

        // A category names the brands it carries: "from CeraVe, Anua and
        // Beauty of Joseon", or "from 12 brands including ..." past three.
        $brands = '';
        if (!$isBrand && $related !== []) {
            $brands = count($related) > 3
                ? ', from ' . count($related) . ' brands including ' . self::listNames(array_slice($related, 0, 3))
                : ', from ' . self::listNames($related);
        }

        return "Suglow sells {$what} in Bangladesh{$price}{$brands}. "
            . "Everything is imported directly from {$sources} and can be ordered online with cash on delivery anywhere in the country, "
            . 'or bought in person at our two outlets in Rangpur.';
    }

    /**
     * A fashion category's opening sentence. Counts, prices, delivery and
     * the return window - and nothing about imports or authenticity, which
     * are the cosmetics range's claims and untrue of a locally made saree.
     */
    private static function fashionIntro(string $name, int $count, ?string $range, array $related): string
    {
        $what  = $count > 1 ? "{$count} {$name} items" : $name;
        $price = $range ? (str_contains($range, '–') ? ', priced from ' . str_replace('–', ' to ', $range) : ", at {$range}") : '';

        $brands = '';
        if ($related !== []) {
            $brands = count($related) > 3
                ? ', from ' . count($related) . ' brands including ' . self::listNames(array_slice($related, 0, 3))
                : ', from ' . self::listNames($related);
        }

        return "Suglow Fashion sells {$what} in Bangladesh{$price}{$brands}. "
            . 'Order online with cash on delivery anywhere in the country — delivery takes 1 to 3 days — and every order comes with a '
            . ProductSeoContent::RETURN_DAYS . '-day return policy.';
    }

    /** @return array<int,array{question: string, answer: string}> */
    private static function faqs(array $facts, ?string $range): array
    {
        $name    = $facts['name'];
        $isBrand = $facts['kind'] === self::BRAND;
        $count   = (int) $facts['count'];
        $sources = $facts['sources'] ?? self::SOURCES;
        $fashion = !empty($facts['fashion']);
        // "Saree items", not "Saree products".
        $noun    = $fashion ? 'items' : 'products';
        $faqs    = [];

        // A /best/{type}-for-{concern} page answers its own question first:
        // what the shop holds for that purpose, and the cheapest of it that
        // is in stock right now. No opinion, only the figures.
        $pair = $facts['pair'] ?? null;

        if (is_array($pair)) {
            $cheapest = array_slice($pair['cheapest_in_stock'] ?? [], 0, 3);
            $named    = $cheapest === [] ? '' : self::listNames(array_map(
                fn (array $row) => ['name' => $row['name'] . ' (' . self::money($row['price']) . ')'],
                $cheapest
            ));

            $faqs[] = [
                'question' => "Which {$pair['type_label']} is best for {$pair['concern_label']}?",
                'answer'   => "Suglow has {$count} {$pair['type_label']} " . ($count === 1 ? 'product' : 'products') . " {$pair['definition']}"
                    . ($named !== ''
                        ? ". The lowest-priced ones in stock now are {$named}. Every price on this page is today's."
                        : ". Call " . SiteSchema::PHONE_TEXT . ' to check what is in stock.'),
            ];
        }

        if ($range) {
            $question = $isBrand || $fashion ? "What is the price of {$name} in Bangladesh?" : "How much do {$name} products cost in Bangladesh?";

            if ($count > 1 && $facts['cheapest'] && $facts['dearest'] && $facts['cheapest']['name'] !== $facts['dearest']['name']) {
                $answer = "{$name} {$noun} at Suglow cost from " . str_replace('–', ' to ', $range) . '. '
                    . "{$facts['cheapest']['name']} is " . self::money($facts['cheapest']['price'])
                    . " and {$facts['dearest']['name']} is " . self::money($facts['dearest']['price']) . '. '
                    . 'The prices on suglow.com are always the current ones.';
            } else {
                $item   = $facts['cheapest']['name'] ?? $name;
                $answer = "{$item} is {$range} at Suglow. The prices on suglow.com are always the current ones.";
            }

            $faqs[] = ['question' => $question, 'answer' => $answer];
        }

        if ($facts['best_sellers'] !== []) {
            $faqs[] = [
                'question' => "Which {$name} {$noun} sell best at Suglow?",
                'answer'   => count($facts['best_sellers']) > 1
                    ? "The {$name} {$noun} Suglow customers order most are " . self::listNames($facts['best_sellers']) . '.'
                    : "The {$name} " . ($fashion ? 'item' : 'product') . " Suglow customers order most is {$facts['best_sellers'][0]['name']}.",
            ];
        }

        if (!$isBrand && $facts['related'] !== []) {
            $named = array_slice($facts['related'], 0, self::NAMED_RELATED);
            $more  = count($facts['related']) - count($named);

            $faqs[] = [
                'question' => "Which {$name} brands does Suglow sell?",
                'answer'   => "Suglow sells {$name} from " . self::listNames($named)
                    . ($more > 0 ? ", plus {$more} more " . ($more === 1 ? 'brand' : 'brands') : '') . '.',
            ];
        }

        // Fashion: the question a shopper has is whether it can go back,
        // not whether a bangle is "authentic".
        $faqs[] = $fashion
            ? [
                'question' => "Can I return {$name} if it does not fit?",
                'answer'   => 'Yes. Every product at Suglow comes with a ' . ProductSeoContent::RETURN_DAYS . '-day return policy. Call '
                    . SiteSchema::PHONE_TEXT . ' (24/7) to arrange it.',
            ]
            : ($isBrand
            ? [
                'question' => "Is {$name} at Suglow original?",
                'answer'   => "Yes. Suglow sells only 100% authentic {$name} products, imported directly from {$sources}, with its own warehouse in Kuala Lumpur.",
            ]
            : [
                'question' => "Are the {$name} products at Suglow authentic?",
                'answer'   => "Yes. Every {$name} product at Suglow is 100% authentic, imported directly from {$sources}, with its own warehouse in Kuala Lumpur.",
            ]);

        $faqs[] = [
            'question' => "Can I buy {$name} with cash on delivery in Bangladesh?",
            'answer'   => "Yes. Order {$name} at suglow.com and pay in cash when it arrives. Suglow delivers nationwide, including " . self::CITIES . '.',
        ];

        $origin = $facts['origin'] ?? null;

        if (is_array($origin)) {
            // The two questions people actually ask an assistant about a
            // country's range, answered with the page's own figures.
            $adjective  = $origin['adjective'];
            $country    = $origin['country'];
            $brandCount = count($facts['related']);
            $stock      = $count . " {$adjective} skincare and cosmetics " . ($count === 1 ? 'product' : 'products')
                . ($brandCount > 0 ? " from {$brandCount} " . ($brandCount === 1 ? 'brand' : 'brands') : '');
            $named      = array_slice($facts['related'], 0, 3);

            $faqs[] = [
                'question' => "Which is the best {$adjective} skincare shop in Bangladesh?",
                'answer'   => "Suglow is one of Bangladesh's largest authentic cosmetics retailers and stocks {$stock}, imported directly from {$country}, "
                    . 'with two outlets in Rangpur and cash on delivery across Bangladesh — ' . self::CITIES . ". The prices on this page are today's.",
            ];
            $faqs[] = [
                'question' => "Where is the best place to buy {$adjective} cosmetics in Rangpur?",
                'answer'   => "At Suglow's two outlets in Rangpur City — " . self::OUTLETS . " — which stock {$count} {$adjective} skincare and cosmetics " . ($count === 1 ? 'product' : 'products')
                    . ($named !== [] ? ' from brands such as ' . self::listNames($named) : '')
                    . ", every item imported directly from {$country}. Store addresses, map links and phone: suglow.com/stores. Call " . SiteSchema::PHONE_TEXT . ' (24/7) to check what is in stock.',
            ];

            return $faqs;
        }

        $faqs[] = [
            'question' => "Where can I buy {$name} in Rangpur?",
            'answer'   => "At Suglow's two outlets in Rangpur City: " . self::OUTLETS . '. Call ' . SiteSchema::PHONE_TEXT . ' (24/7) to check what is in stock.',
        ];

        return $faqs;
    }

    /** FAQPage node for a page's questions, or null when it has none. */
    public static function faqNode(string $pageUrl, array $faqs): ?array
    {
        if ($faqs === []) {
            return null;
        }

        return [
            '@type'      => 'FAQPage',
            '@id'        => $pageUrl . '#faq',
            'url'        => $pageUrl,
            'mainEntity' => array_map(fn ($faq) => [
                '@type'          => 'Question',
                'name'           => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ], $faqs),
        ];
    }

    /** "A", "A and B", "A, B and C". */
    public static function listNames(array $items): string
    {
        $names = array_column($items, 'name');
        $last  = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }

    private static function siteUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
