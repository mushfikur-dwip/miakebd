<?php

namespace App\Services\Adviser;

use App\Enums\Status;
use App\Http\Resources\SimpleProductResource;
use App\Models\Product;
use App\Support\CardPrice;
use App\Support\DeliveryCharges;
use App\Support\Fashion;
use App\Support\ProductTypes;
use App\Support\Search\ProductSearch;
use App\Support\StorefrontStock;
use App\Support\Stores;
use Closure;
use Throwable;

/**
 * What the AI may look up in the shop (2026-12-06): a product search, one
 * product's details, and the shop's own facts (delivery, the two shops).
 *
 * This is the only door between her and the catalogue. She never sees the
 * database and cannot change anything: three read-only lookups, each
 * answering a small JSON text. Everything they return is on sale right now
 * by the storefront's own rule (StorefrontStock::reported, a price above
 * zero, not switched off, not till-only), and `price` is what the product
 * card charges, offer included.
 *
 * run() never throws. A tool she named wrongly, an input she got wrong or
 * an id she made up comes back as an error text she can read and correct
 * in the same conversation, which is how the API expects a failed tool to
 * be reported (`is_error`).
 */
final class AdviserTools
{
    public const SEARCH  = 'search_products';
    public const DETAILS = 'product_details';
    public const SHOP    = 'shop_info';

    /** Products one search shows her. */
    private const ROWS = 8;

    /** How far down the word search's list a type, concern or price filter looks. */
    private const POOL = 120;

    private const QUERY_CHARS       = 80;
    private const DESCRIPTION_CHARS = 1500;

    /**
     * The tool list as the API takes it. The same bytes on every request:
     * a conversation's requests must carry the same tools, and the cached
     * part of the prompt starts with them.
     */
    public static function definitions(): array
    {
        return [
            [
                'name'        => self::SEARCH,
                'description' => 'Search the products this shop has on sale right now. Call it before you recommend anything: '
                    . 'you may only recommend products that this tool or product_details returned in this conversation. '
                    . 'Give `query` for words (a product name, a brand, an ingredient; English, Bangla and Banglish all work), '
                    . 'or `type` and `concern` to browse a shelf; they can be combined. `max_price` is in Bangladeshi taka. '
                    . 'Returns at most 8 products, best first, each with id, name, brand, type, concerns, price (taka, what the customer pays), '
                    . 'rating (out of 5, null when nobody has rated it), reviews, and department ("beauty" or "fashion").',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query'     => ['type' => 'string', 'description' => 'Words to search for, as the customer said them.'],
                        'type'      => ['type' => 'string', 'enum' => array_keys(ProductTypes::types()), 'description' => 'The kind of product.'],
                        'concern'   => ['type' => 'string', 'enum' => array_keys(ProductTypes::concerns()), 'description' => 'What the product is for.'],
                        'max_price' => ['type' => 'integer', 'description' => 'The most the customer wants to pay for one product, in taka.'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name'        => self::DETAILS,
                'description' => 'Everything the shop knows about one product that is on sale: its description, how to use it, its price. '
                    . 'Use it when the customer asks about a product by name or wants to know what is in it. `id` comes from search_products.',
                'input_schema' => [
                    'type'                 => 'object',
                    'properties'           => ['id' => ['type' => 'integer', 'description' => 'The product id from search_products.']],
                    'required'             => ['id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name'        => self::SHOP,
                'description' => 'The shop\'s own facts: what delivery costs and where, and the address and opening hours of each shop. '
                    . 'Use it for questions about delivery or visiting; never guess these.',
                'input_schema' => [
                    'type'                 => 'object',
                    // (object): an empty list would go out as [] and be refused.
                    'properties'           => (object) [],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * One lookup she asked for.
     *
     * @param  mixed $input the tool input as the API gave it (an object)
     * @return array{content: string, error: bool, ids: array<int,int>} `ids`: the products this lookup showed her
     */
    public function run(string $name, mixed $input): array
    {
        $input = is_object($input) ? get_object_vars($input) : (is_array($input) ? $input : []);

        try {
            return match ($name) {
                self::SEARCH  => $this->search($input),
                self::DETAILS => $this->details($input),
                self::SHOP    => $this->shop(),
                default       => $this->failed('There is no tool called that. The tools are search_products, product_details and shop_info.'),
            };
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed('The shop could not be read just now.');
        }
    }

    /**
     * The shop's own product cards (SimpleProductResource) for these ids, in
     * this order, without whatever stopped being on sale since she saw it.
     */
    public function cards(array $ids): array
    {
        $ids = $this->onSale($ids);

        if ($ids === []) {
            return [];
        }

        // Loaded the way AdviserPicker loads its picks. The wishlist relation
        // is set to nothing: left unset, the resource would lazy-load a
        // customer's wishlist row for the product.
        $products = Product::storefront()
            ->whereIn('products.id', $ids)
            ->select('products.*')
            ->withStockQuantity()
            ->withReviewRating()
            ->with('media', 'variations', 'taxes')
            ->get()
            ->each(fn (Product $product) => $product->setRelation('wishlist', null))
            ->keyBy('id');

        $ordered = collect($ids)->map(fn (int $id) => $products->get($id))->filter()->values();

        return SimpleProductResource::collection($ordered)->resolve(request());
    }

    /**
     * Of these ids, the ones the storefront sells right now, in the order given.
     *
     * @return array<int,int>
     */
    public function onSale(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $selling = array_column($this->rows(fn ($query) => $query->whereIn('products.id', $ids)), 'id', 'id');

        return array_values(array_filter($ids, fn (int $id) => isset($selling[$id])));
    }

    private function search(array $input): array
    {
        foreach (['query', 'type', 'concern'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                return $this->failed("`$field` must be text.");
            }
        }

        $query   = mb_substr(trim((string) ($input['query'] ?? '')), 0, self::QUERY_CHARS);
        $type    = trim((string) ($input['type'] ?? ''));
        $concern = trim((string) ($input['concern'] ?? ''));
        $cap     = is_numeric($input['max_price'] ?? null) && (float) $input['max_price'] > 0 ? (float) $input['max_price'] : null;

        if ($type !== '' && ProductTypes::type($type) === null) {
            return $this->failed('Unknown `type`. Leave it out, or use one of: ' . implode(', ', array_keys(ProductTypes::types())) . '.');
        }
        if ($concern !== '' && ProductTypes::concern($concern) === null) {
            return $this->failed('Unknown `concern`. Leave it out, or use one of: ' . implode(', ', array_keys(ProductTypes::concerns())) . '.');
        }
        if ($query === '' && $type === '' && $concern === '') {
            return $this->failed('Give a `query`, a `type` or a `concern` to search on.');
        }

        $found = $query !== '' ? ProductSearch::forCatalogue()->search($query) : null;

        if ($found !== null) {
            // Her words: the shop search's own order (the closest name first).
            $ids  = array_slice($found->ids, 0, self::POOL);
            $rank = array_flip($ids);
            $rows = $ids === [] ? [] : $this->rows(fn ($builder) => $builder->whereIn('products.id', $ids));

            usort($rows, fn (array $a, array $b) => $rank[$a['id']] <=> $rank[$b['id']]);
        } elseif ($type !== '' || $concern !== '') {
            // A shelf: with a photo first, then the best rated and best
            // selling, the cheaper of two equals, the lower id last of all so
            // the same question gets the same answer.
            $rows = array_filter(
                $this->rows(function ($builder) use ($type, $concern) {
                    if ($type !== '') {
                        $builder->where('products.seo_type', $type);
                    }
                    if ($concern !== '') {
                        $builder->where('products.seo_concerns', 'like', '%,' . $concern . ',%');
                    }
                }),
                // A scarf whose name happened to match "face wash" is not on this shelf.
                fn (array $row) => !$row['fashion']
            );

            usort($rows, fn (array $a, array $b) => [$b['photo'], $b['score'], $a['charged'], $a['id']]
                <=> [$a['photo'], $a['score'], $b['charged'], $b['id']]);
        } else {
            // Only words the search cannot use ("the", "for").
            $rows = [];
        }

        $rows = array_filter($rows, function (array $row) use ($found, $type, $concern, $cap) {
            if ($found !== null && $type !== '' && ($row['fashion'] || $row['type'] !== $type)) {
                return false;
            }
            if ($found !== null && $concern !== '' && ($row['fashion'] || !in_array($concern, $row['concerns'], true))) {
                return false;
            }

            return $cap === null || $row['charged'] <= $cap;
        });

        $rows = array_slice(array_values($rows), 0, self::ROWS);

        return [
            'content' => ClaudeClient::encode(
                ['products' => array_map(fn (array $row) => $this->shown($row), $rows)]
                + ($rows === [] ? ['note' => 'Nothing on sale matched. Try fewer or different words, or browse by type or concern.'] : [])
            ),
            'error'   => false,
            'ids'     => array_column($rows, 'id'),
        ];
    }

    private function details(array $input): array
    {
        $id = $input['id'] ?? null;

        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return $this->failed('`id` must be a product id from search_products.');
        }

        $id   = (int) $id;
        $rows = $id > 0 ? $this->rows(fn ($builder) => $builder->where('products.id', $id)) : [];

        if ($rows === []) {
            return $this->failed("No product with id $id is on sale in this shop. Use search_products to find one.");
        }

        $row  = $rows[0];
        $type = $row['fashion'] ? null : ProductTypes::type($row['type']);

        return [
            'content' => ClaudeClient::encode($this->shown($row) + [
                'description' => self::plain((string) Product::query()->whereKey($id)->value('description')),
                'how_to_use'  => $type['usage'] ?? null,
            ]),
            'error'   => false,
            'ids'     => [$id],
        ];
    }

    private function shop(): array
    {
        $shops = [];

        foreach (Stores::all() as $store) {
            $shops[] = [
                'name'    => $store['name'],
                'address' => implode(', ', array_filter([$store['street'] ?? null, $store['locality'] ?? null])),
                'hours'   => $store['hours_text'] ?? '',
            ];
        }

        return [
            'content' => ClaudeClient::encode([
                'delivery_charge' => DeliveryCharges::phrase(),
                'shops'           => $shops,
            ]),
            'error'   => false,
            'ids'     => [],
        ];
    }

    /** A row as she reads it. */
    private function shown(array $row): array
    {
        return [
            'id'         => $row['id'],
            'name'       => $row['name'],
            'brand'      => $row['brand'],
            'type'       => $row['fashion'] ? null : (ProductTypes::type($row['type'])['name'] ?? null),
            'concerns'   => $row['fashion'] ? [] : array_values(array_filter(array_map(
                fn (string $slug) => ProductTypes::concern($slug)['name'] ?? null,
                $row['concerns']
            ))),
            'price'      => (int) round($row['charged']),
            'rating'     => $row['reviews'] > 0 ? round($row['rating'], 1) : null,
            'reviews'    => $row['reviews'],
            'department' => $row['fashion'] ? 'fashion' : 'beauty',
        ];
    }

    /**
     * The products a query selects, cut down to what the storefront sells
     * right now, as light rows. The same test AdviserPicker applies.
     *
     * @return array<int,array{id: int, name: string, brand: ?string, type: string, concerns: array<int,string>, charged: float, rating: float, reviews: int, photo: bool, score: float, fashion: bool}>
     */
    private function rows(Closure $narrow): array
    {
        $query = Product::storefront()
            ->where('products.status', Status::ACTIVE)
            ->select(
                'products.id',
                'products.name',
                'products.product_category_id',
                'products.product_brand_id',
                'products.selling_price',
                'products.variation_price',
                'products.discount',
                'products.offer_start_date',
                'products.offer_end_date',
                'products.seo_type',
                'products.seo_concerns',
                'products.show_stock_out',
                'products.can_purchasable'
            )
            ->withStockQuantity()
            ->withReviewRating()
            ->withCount([
                'variations',
                'orderCountable',
                'media as photo_count' => fn ($media) => $media->where('collection_name', 'product'),
            ])
            ->with('brand:id,name');

        $narrow($query);

        $rows = [];

        foreach ($query->get() as $product) {
            $stock = StorefrontStock::reported(
                (int) $product->stock_items_sum_quantity,
                (int) $product->can_purchasable,
                (int) $product->show_stock_out
            );

            if ($stock <= 0) {
                continue;
            }

            $charged = CardPrice::from(
                (float) $product->selling_price,
                (float) $product->variation_price,
                (int) $product->variations_count > 0,
                (float) $product->discount,
                $product->offer_start_date,
                $product->offer_end_date
            )->charged();

            if ($charged <= 0) {
                continue;
            }

            $reviews = (int) $product->rating_star_count;
            $rating  = $reviews > 0 ? (float) $product->rating_star / $reviews : 0.0;

            $rows[] = [
                'id'       => (int) $product->id,
                'name'     => (string) $product->name,
                'brand'    => $product->brand?->name,
                'type'     => (string) $product->seo_type,
                'concerns' => ProductTypes::decodeConcerns($product->seo_concerns),
                'charged'  => $charged,
                'rating'   => $rating,
                'reviews'  => $reviews,
                'photo'    => (int) $product->photo_count > 0,
                // Five stars from one review should not beat 4.6 from sixty.
                'score'    => round(0.6 * ($rating / 5) * log10(1 + $reviews) + 0.4 * log10(1 + (int) $product->order_countable_count), 6),
                'fashion'  => Fashion::has($product->product_category_id),
            ];
        }

        return $rows;
    }

    /** A product description as plain words, short enough to read in one go. */
    private static function plain(string $html): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? '';
        $text = preg_replace('#</(p|div|li|h[1-6]|tr|td|th|ul|ol)>|<br\s*/?>#i', ' ', $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, self::DESCRIPTION_CHARS);
    }

    private function failed(string $why): array
    {
        return ['content' => ClaudeClient::encode(['error' => $why]), 'error' => true, 'ids' => []];
    }
}
