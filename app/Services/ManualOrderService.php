<?php

namespace App\Services;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentGateway as PaymentGatewayId;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Libraries\AppLibrary;
use App\Libraries\QueryExceptionLibrary;
use App\Models\Address;
use App\Models\CampaignProduct;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderCoupon;
use App\Models\OrderOutletAddress;
use App\Models\Outlet;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\StockTax;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\OrderPriceGuard;
use App\Support\OrderTotals;
use App\Support\StockPolicy;
use App\Support\StorefrontOrderGuard;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Online Orders -> Add Order (2026-11-10): orders staff type in from
 * Facebook, Messenger, WhatsApp, Instagram or a phone call.
 *
 * Such an order is placed the moment it is saved - the customer already said
 * yes in the chat - so it is written CONFIRMED and active, and its items come
 * off the branch that packs the parcel at once: stock rows ACTIVE against
 * that branch, then StockGuard, exactly like a till sale. Refused when the
 * branch is short while "stock cannot be zero" is on; sold and marked beyond
 * stock while it is off. Cancelling it later hands the units back
 * (OrderObserver::syncStock), as for every order.
 *
 * Prices and tax come from the catalogue (the website's figures, offer
 * included), never from the form; staff adjust with an order discount. The
 * total the form showed is checked against the server's, because staff have
 * already quoted it to the customer.
 *
 * Offers (2026-12-11, owner: "site a kuno promotion thakle auto jeno add kora
 * jay"): a running campaign's special price replaces the catalogue price when
 * it is lower, and the coupon that saves the customer most is applied unless
 * staff choose another or none. Both are decided here and checked again when
 * the order is placed.
 */
class ManualOrderService
{
    public const COUNTRY      = 'Bangladesh';
    public const COUNTRY_CODE = '+880';

    /** Products a search looks at, and items it answers with at most. */
    private const PRODUCT_LIMIT = 20;
    private const ITEM_LIMIT    = 40;

    /** Earlier delivery addresses offered for one-click fill. */
    private const ADDRESS_LIMIT = 5;

    private const BENGALI_DIGITS = [
        '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
        '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
    ];

    public function __construct(
        private readonly StockGuard $stockGuard,
        private readonly ProductVariationService $variationService,
    ) {
    }

    /**
     * A Bangladeshi mobile number as accounts and order addresses store it:
     * "01712-345678", "+880 1712 345678", "8801712345678" and the same typed
     * in Bengali digits all become "1712345678".
     */
    public static function normalisePhone(mixed $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', strtr((string) $raw, self::BENGALI_DIGITS));
        $digits = ltrim($digits, '0');

        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 3);
        }

        return ltrim($digits, '0');
    }

    /**
     * Sellable items matching a name or SKU, with the stock the packing branch
     * holds: every product without variations, and each variation that can
     * be sold (the ones with a SKU) of a product that has them. An exact SKU -
     * a scanned barcode - comes first and is flagged.
     */
    public function items(string $query, mixed $outletId): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        // A staff member limited to branches never sees another one's shelf.
        $outletId = BranchAccess::current()->outletIdFor(blank($outletId) ? null : (int) $outletId);
        $like     = '%' . $query . '%';

        $products = Product::with(['media', 'variations' => fn($variations) => $variations->whereNotNull('sku')->orderBy('id')])
            ->withCount('variations')
            ->where('status', Status::ACTIVE)
            ->where(fn($match) => $match->where('name', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhereHas('variations', fn($variation) => $variation->where('sku', 'like', $like)))
            ->orderBy('name')
            ->limit(self::PRODUCT_LIMIT)
            ->get();

        $offers = $this->campaignOffers($products->pluck('id')->all());

        $items = [];
        foreach ($products as $product) {
            if ((int) $product->variations_count > 0) {
                foreach ($product->variations as $variation) {
                    $items[] = $this->item($product, $variation, $query, $offers);
                }
            } else {
                $items[] = $this->item($product, null, $query, $offers);
            }
        }

        // A scanned barcode first, then as listed.
        usort($items, fn(array $a, array $b) => (int) $b['exact'] <=> (int) $a['exact']);
        $items = array_slice($items, 0, self::ITEM_LIMIT);

        $held    = $this->heldMany($items, $outletId);
        $limited = app(StockPolicy::class)->cannotBeZero();

        return array_map(function (array $item) use ($held, $limited) {
            $key = ($item['variation_id'] ? ProductVariation::class : Product::class) . '|' . ($item['variation_id'] ?: $item['product_id']);

            $item['stock']         = (int) ($held[$key] ?? 0);
            $item['stock_limited'] = $limited && $item['counted'];

            return $item;
        }, $items);
    }

    /**
     * Who a phone number belongs to, for the form to show before the order is
     * placed: the customer the order would go to, how many orders that number
     * has placed, and the delivery addresses it used before.
     */
    public function customer(mixed $rawPhone): array
    {
        $phone = self::normalisePhone($rawPhone);
        if (!preg_match('/^1[3-9][0-9]{8}$/', $phone)) {
            return ['customer' => null, 'addresses' => []];
        }

        $rows     = $this->customersOn($phone);
        $customer = $this->pick($rows);
        if (!$customer) {
            return ['customer' => null, 'addresses' => []];
        }

        $ids = $rows->pluck('id');

        return [
            'customer'  => [
                'id'           => $customer->id,
                'name'         => $customer->name,
                'phone'        => $phone,
                'country_code' => self::COUNTRY_CODE,
                'is_guest'     => (int) $customer->is_guest === Ask::YES,
                'orders'       => Order::whereIn('user_id', $ids)->where('active', Ask::YES)->count(),
            ],
            'addresses' => $this->recentAddresses($ids),
        ];
    }

    /**
     * What the form shows before it is saved: each line's price and tax from
     * the catalogue (a running campaign's price when lower) and what the
     * packing branch holds of it, the delivery charge the shop's shipping
     * settings suggest for the district and thana (the checkout's own rule)
     * with the rule that gave it, and the coupons the order can take.
     *
     * `coupon_id` in the input: missing or null = the one that saves most,
     * 0 = none, any other = that coupon, while it still qualifies.
     *
     * @throws Exception
     */
    public function quote(array $input): array
    {
        try {
            $priced   = $this->priceLines($input['lines'] ?? []);
            $outletId = BranchAccess::current()->outletIdFor(blank($input['outlet_id'] ?? null) ? null : (int) $input['outlet_id']);
            $held     = $this->heldMany($priced['lines'], $outletId);
            $limited  = app(StockPolicy::class)->cannotBeZero();

            $rule    = OrderTotals::deliveryRule(
                (int) ($input['order_type'] ?? OrderType::DELIVERY),
                self::COUNTRY,
                blank($input['state'] ?? null) ? null : (string) $input['state'],
                $priced['lines'],
                blank($input['thana'] ?? null) ? null : (string) $input['thana']
            );
            $coupons = $this->couponChoices($priced['subtotal'], $input['phone'] ?? null);

            return [
                'lines'           => array_map(function (array $line) use ($held, $limited) {
                    $counted = (int) $line['product']->can_purchasable !== Ask::NO;
                    $key     = ($line['variation_id'] ? ProductVariation::class : Product::class) . '|' . ($line['variation_id'] ?: $line['product_id']);

                    return [
                        'product_id'    => $line['product_id'],
                        'variation_id'  => $line['variation_id'],
                        'price'         => $line['price'],
                        // The price before any offer, shown crossed out.
                        'old_price'     => $line['old_price'],
                        // The campaign whose price this is, or null.
                        'campaign'      => $line['campaign'],
                        'tax'           => $line['tax'],
                        'stock'         => (int) ($held[$key] ?? 0),
                        'counted'       => $counted,
                        'stock_limited' => $limited && $counted,
                    ];
                }, $priced['lines']),
                'subtotal'        => $priced['subtotal'],
                'tax'             => $priced['tax'],
                'shipping_charge' => round($rule['cost'], $this->decimals()),
                'shipping_rule'   => ['kind' => $rule['kind'], 'area' => $rule['area']],
                'coupon'          => $this->chooseCoupon($coupons, $input['coupon_id'] ?? null),
                'coupons'         => $coupons,
            ];
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Places the order. Everything is written in one transaction, so a refused
     * order (stock, price, discount) leaves nothing behind - not even a new
     * customer row.
     *
     * @param array $data ManualOrderRequest::validated()
     * @throws Exception 422 with the reason
     */
    public function store(array $data, User $staff): Order
    {
        try {
            $order = DB::transaction(function () use ($data, $staff) {
                // The coupon the form showed is held FIRST, before anything else
                // is read: on MySQL the first plain read fixes what the whole
                // transaction sees, so a lock taken later would wait out a
                // parallel order on this coupon and then still count its uses
                // from before that order. A form from before coupons sends none.
                $couponId = (int) ($data['coupon_id'] ?? 0);
                $held     = $couponId > 0 ? Coupon::whereKey($couponId)->lockForUpdate()->first() : null;

                $decimals = $this->decimals();
                $priced   = $this->priceLines($data['lines']);
                $subtotal = $priced['subtotal'];
                $tax      = $priced['tax'];

                // Checked again: it may have ended or been used up on this
                // number meanwhile.
                $coupon       = $couponId > 0 ? $this->redeemableCoupon($held, $subtotal, $data['phone']) : null;
                $couponAmount = $coupon ? $this->couponAmount($coupon, $subtotal) : 0.0;

                // Staff's own discount (the form turns a % into taka) on top.
                $discount = round((float) ($data['discount'] ?? 0), $decimals);
                if (round($discount + $couponAmount, $decimals) > $subtotal) {
                    throw new Exception(trans('all.message.manual_order_discount_too_big'), 422);
                }

                $delivery = (int) $data['order_type'] === OrderType::DELIVERY;
                $shipping = $delivery ? round((float) ($data['shipping_charge'] ?? 0), $decimals) : 0.0;
                $total    = round($subtotal - $discount - $couponAmount + $tax + $shipping, $decimals);

                // Staff have already told the customer a figure: a price that
                // moved since the form priced it is pointed out, not swapped in.
                if (abs($total - round((float) $data['total'], $decimals)) > 0.01) {
                    throw new Exception(trans('all.message.manual_order_total_changed'), 422);
                }

                $outlet   = Outlet::findOrFail((int) $data['outlet_id']);
                $customer = $this->findOrCreateCustomer($data['phone'], $data['full_name']);

                $order = Order::create([
                    'user_id'                   => $customer->id,
                    'outlet_id'                 => $outlet->id,
                    'subtotal'                  => $subtotal,
                    'tax'                       => $tax,
                    'discount'                  => round($discount + $couponAmount, $decimals),
                    'shipping_charge'           => $shipping,
                    'total'                     => $total,
                    // What the customer pays, as for a website order.
                    'total_amount_for_cashback' => $total,
                    'order_type'                => (int) $data['order_type'],
                    'order_datetime'            => now()->format('Y-m-d H:i:s'),
                    'payment_method'            => $this->cashOnDelivery(),
                    'payment_status'            => !empty($data['paid']) ? PaymentStatus::PAID : PaymentStatus::UNPAID,
                    'status'                    => OrderStatus::CONFIRMED,
                    'source'                    => (int) $data['source'],
                    'active'                    => Ask::YES,
                    'created_by_id'             => $staff->id,
                    'staff_note'                => filled($data['note'] ?? null) ? $data['note'] : null,
                ]);

                // As a website order records it: the coupon counts toward
                // this customer's limit from now on.
                if ($coupon) {
                    OrderCoupon::create([
                        'order_id'  => $order->id,
                        'coupon_id' => $coupon->id,
                        'user_id'   => $customer->id,
                        'discount'  => $couponAmount,
                    ]);
                }

                $changes = [];
                foreach ($priced['lines'] as $line) {
                    $isVariation = $line['variation_id'] !== null;
                    $itemType    = $isVariation ? ProductVariation::class : Product::class;
                    $itemId      = $isVariation ? $line['variation_id'] : $line['product_id'];

                    $row = Stock::create([
                        'product_id'      => $line['product_id'],
                        // The branch that packs the parcel gives up the units.
                        'outlet_id'       => $outlet->id,
                        'model_type'      => Order::class,
                        'model_id'        => $order->id,
                        'item_type'       => $itemType,
                        'item_id'         => $itemId,
                        'variation_names' => $line['variation_names'],
                        'sku'             => $line['sku'],
                        'price'           => $line['price'],
                        'quantity'        => -$line['quantity'],
                        'discount'        => 0,
                        'tax'             => number_format($line['tax'], $decimals, '.', ''),
                        'subtotal'        => $line['subtotal'],
                        'total'           => $line['total'],
                        'status'          => Status::ACTIVE,
                    ]);

                    if ($line['taxes']) {
                        StockTax::insert(array_map(fn(array $lineTax) => [
                            'stock_id'   => $row->id,
                            'product_id' => $line['product_id'],
                            'tax_id'     => $lineTax['id'],
                            'name'       => $lineTax['name'],
                            'code'       => $lineTax['code'],
                            'tax_rate'   => $lineTax['tax_rate'],
                            'tax_amount' => $lineTax['tax_amount'],
                            'created_at' => now(),
                            'updated_at' => now(),
                        ], $line['taxes']));
                    }

                    $changes[] = [
                        'product_id' => $line['product_id'],
                        'item_type'  => $itemType,
                        'item_id'    => $itemId,
                        'outlet_id'  => $outlet->id,
                        'quantity'   => -$line['quantity'],
                        'stock_id'   => (int) $row->id,
                        'model_type' => Order::class,
                    ];
                }

                // The branch must hold what it sends out (switch on), or the
                // lines past its count are marked beyond stock (switch off).
                $this->stockGuard->settle($changes);

                $order->order_serial_no = date('dmy') . $order->id;
                $order->save();

                $this->writeAddress($order, $data, $outlet);

                return $order;
            });
        } catch (Exception $exception) {
            // No DB::rollBack() here: the transaction above has rolled itself
            // back, and another would reach past it.
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }

        // After the response, like a till sale: the SMS gateway and Telegram
        // can each keep a request waiting for seconds.
        $orderId = $order->id;
        app()->terminating(fn() => $this->announce($orderId));

        return $order;
    }

    /**
     * Each line priced from the catalogue, with its tax.
     *
     * @throws Exception
     */
    private function priceLines(array $lines): array
    {
        $decimals   = $this->decimals();
        $productIds = array_map(fn($line) => (int) ($line['product_id'] ?? 0), $lines);

        // Switched off or deleted since it was added to the form: not sold.
        StorefrontOrderGuard::assertOnSale($productIds);

        $products = Product::with('taxes.tax')->withCount([
            'variations',
            'variations as sellable_variations_count' => fn($variations) => $variations->whereNotNull('sku'),
        ])->whereIn('id', $productIds)->get()->keyBy('id');
        $offers   = $this->campaignOffers($productIds);

        $priced   = [];
        $subtotal = 0.0;
        $tax      = 0.0;

        foreach ($lines as $line) {
            $product     = $products->get((int) $line['product_id']);
            $variationId = (int) ($line['variation_id'] ?? 0);
            $quantity    = (int) $line['quantity'];
            $variation   = null;

            if ($variationId > 0) {
                $variation = ProductVariation::where('id', $variationId)->where('product_id', $product->id)->whereNotNull('sku')->first();
                if (!$variation) {
                    throw new Exception(trans('all.message.product_not_available'), 422);
                }
            } elseif ((int) $product->sellable_variations_count > 0) {
                // A product sold in sizes or colours is never sold as itself.
                throw new Exception(trans('all.message.manual_order_choose_variation', ['name' => $product->name]), 422);
            }

            [$price, $campaign]  = $this->offerPrice($product, $variation, $offers);
            [$lineTax, $taxes]   = OrderTotals::lineTax($product, $price, $quantity);
            $lineSubtotal        = $price * $quantity;

            $priced[] = [
                'product'         => $product,
                'product_id'      => (int) $product->id,
                'variation_id'    => $variation ? (int) $variation->id : null,
                'variation_names' => $variation ? $this->variationService->ancestorsToString($variation) : '',
                'sku'             => $variation ? $variation->sku : $product->sku,
                'quantity'        => $quantity,
                'price'           => $price,
                'old_price'       => round($this->listPrice($product, $variation), $decimals),
                'campaign'        => $campaign,
                'subtotal'        => $lineSubtotal,
                'tax'             => round($lineTax, $decimals),
                'taxes'           => $taxes,
                'total'           => $lineSubtotal + round($lineTax, $decimals),
            ];

            $subtotal += $lineSubtotal;
            $tax      += round($lineTax, $decimals);
        }

        return ['lines' => $priced, 'subtotal' => round($subtotal, $decimals), 'tax' => round($tax, $decimals)];
    }

    /** One search result. Stock is filled in afterwards, for all of them at once. */
    private function item(Product $product, ?ProductVariation $variation, string $query, array $offers): array
    {
        $decimals          = $this->decimals();
        $sku               = $variation ? (string) $variation->sku : (string) $product->sku;
        [$price, $campaign] = $this->offerPrice($product, $variation, $offers);

        return [
            'key'             => $product->id . '-' . ($variation?->id ?? 0),
            'product_id'      => (int) $product->id,
            'variation_id'    => $variation ? (int) $variation->id : null,
            'name'            => $product->name,
            'variation_names' => $variation ? $this->variationService->ancestorsToString($variation) : '',
            'sku'             => $sku,
            'image'           => $product->thumb,
            'price'           => $price,
            'old_price'       => round($this->listPrice($product, $variation), $decimals),
            'campaign'        => $campaign,
            'counted'         => (int) $product->can_purchasable !== Ask::NO,
            'exact'           => $sku !== '' && strcasecmp($sku, $query) === 0,
        ];
    }

    /**
     * The price a line sells at and the campaign behind it: the catalogue
     * price (product offer included), or a running campaign's special price
     * when that is lower. Campaigns hold whole products, never a size or a
     * colour, so a variation never takes one - the storefront's rule too.
     *
     * @return array{0: float, 1: ?string}
     * @throws Exception
     */
    private function offerPrice(Product $product, ?ProductVariation $variation, array $offers): array
    {
        $decimals  = $this->decimals();
        $catalogue = round(OrderPriceGuard::cataloguePrice($product, (int) ($variation?->id ?? 0)), $decimals);
        $offer     = $variation === null ? ($offers[$product->id] ?? null) : null;

        if ($offer && $offer['price'] < $catalogue) {
            return [$offer['price'], $offer['name']];
        }

        return [$catalogue, null];
    }

    /** The price before any offer: the variation's own, else the product's. */
    private function listPrice(Product $product, ?ProductVariation $variation): float
    {
        if ($variation) {
            return (float) $variation->price;
        }

        return (int) $product->variations_count > 0 ? (float) $product->variation_price : (float) $product->selling_price;
    }

    /**
     * The lowest special price each product has in a campaign running right
     * now, with that campaign. A blank (0) special price is no offer.
     *
     * @return array<int, array{price: float, id: int, name: string}>
     */
    private function campaignOffers(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$productIds) {
            return [];
        }

        $decimals = $this->decimals();
        $offers   = [];
        $rows     = CampaignProduct::with('campaign:id,name')
            ->whereIn('product_id', $productIds)
            ->where('special_price', '>', 0)
            ->whereHas('campaign', fn($campaign) => $campaign->running())
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $price = round((float) $row->special_price, $decimals);
            if (!isset($offers[$row->product_id]) || $price < $offers[$row->product_id]['price']) {
                $offers[$row->product_id] = ['price' => $price, 'id' => (int) $row->campaign_id, 'name' => (string) $row->campaign->name];
            }
        }

        return $offers;
    }

    /**
     * Every coupon inside its dates, with what it takes off this order and
     * whether the order may use it: the minimum order (on the items), and the
     * per-customer limit counted over EVERY customer row on this number - a
     * guest row and a website account of the same person share one limit.
     * The usable ones first, each group biggest saving first.
     */
    private function couponChoices(float $subtotal, mixed $rawPhone): array
    {
        $now     = now();
        $coupons = Coupon::where('start_date', '<=', $now)->where('end_date', '>=', $now)->orderBy('id')->get();
        if ($coupons->isEmpty()) {
            return [];
        }

        $used = OrderCoupon::whereIn('user_id', $this->customerIdsOn($rawPhone) ?: [0])
            ->whereIn('coupon_id', $coupons->pluck('id'))
            ->groupBy('coupon_id')
            ->selectRaw('coupon_id, COUNT(*) as uses')
            ->pluck('uses', 'coupon_id');

        $choices = $coupons->map(function (Coupon $coupon) use ($subtotal, $used) {
            $reason = null;
            if ((float) $coupon->minimum_order > $subtotal) {
                $reason = 'minimum_order';
            } elseif ((int) $coupon->limit_per_user <= (int) ($used[$coupon->id] ?? 0)) {
                $reason = 'limit';
            }

            return [
                'id'            => (int) $coupon->id,
                'code'          => (string) $coupon->code,
                'name'          => (string) $coupon->name,
                'amount'        => $this->couponAmount($coupon, $subtotal),
                'usable'        => $reason === null,
                'reason'        => $reason,
                'minimum_order' => round((float) $coupon->minimum_order, $this->decimals()),
            ];
        })->all();

        usort($choices, fn(array $a, array $b) => [$b['usable'], $b['amount'], $a['id']] <=> [$a['usable'], $a['amount'], $b['id']]);

        return $choices;
    }

    /** The coupon the order carries: staff's choice while it qualifies, none, or the best. */
    private function chooseCoupon(array $choices, mixed $choice): ?array
    {
        $usable = array_values(array_filter($choices, fn(array $coupon) => $coupon['usable'] && $coupon['amount'] > 0));

        if ($choice !== null && $choice !== '') {
            $usable = array_values(array_filter($usable, fn(array $coupon) => $coupon['id'] === (int) $choice));
        }

        $picked = $usable[0] ?? null;

        return $picked ? array_intersect_key($picked, array_flip(['id', 'code', 'name', 'amount'])) : null;
    }

    /** What a coupon takes off: the website's figure, never more than the items. */
    private function couponAmount(Coupon $coupon, float $subtotal): float
    {
        return round(min(OrderTotals::couponDiscount($coupon, $subtotal), $subtotal), $this->decimals());
    }

    /**
     * The coupon store() holds under a lock, checked again as the order is
     * written - with the website's own messages. Two orders on the same number
     * at the same moment queue on that lock, so they cannot both slip under
     * the limit.
     *
     * @throws Exception
     */
    private function redeemableCoupon(?Coupon $coupon, float $subtotal, string $phone): Coupon
    {
        if (!$coupon) {
            throw new Exception(trans('all.message.coupon_not_exist'), 422);
        }

        $now = now();
        if (!$coupon->start_date || !$coupon->end_date || $coupon->start_date->gt($now) || $coupon->end_date->lt($now)) {
            throw new Exception(trans('all.message.coupon_date_expired'), 422);
        }

        if ((float) $coupon->minimum_order > $subtotal) {
            throw new Exception(trans('all.message.minimum_order_amount') . AppLibrary::convertAmountFormat($coupon->minimum_order), 422);
        }

        $used = OrderCoupon::whereIn('user_id', $this->customerIdsOn($phone) ?: [0])->where('coupon_id', $coupon->id)->count();
        if ((int) $coupon->limit_per_user <= $used) {
            throw new Exception(trans('all.message.coupon_limit_exceeded'), 422);
        }

        return $coupon;
    }

    /** @return list<int> every customer row on this number; none for a number that is not valid */
    private function customerIdsOn(mixed $rawPhone): array
    {
        $phone = self::normalisePhone($rawPhone);
        if (!preg_match('/^1[3-9][0-9]{8}$/', $phone)) {
            return [];
        }

        return $this->customersOn($phone)->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    /** What the branch (or, with none, the whole shop) holds of each item, in one query. */
    private function heldMany(array $items, mixed $outletId): array
    {
        $productIds   = array_values(array_unique(array_column(array_filter($items, fn($item) => !$item['variation_id']), 'product_id')));
        $variationIds = array_values(array_unique(array_column(array_filter($items, fn($item) => (bool) $item['variation_id']), 'variation_id')));

        if (!$productIds && !$variationIds) {
            return [];
        }

        return Stock::where('status', Status::ACTIVE)
            ->when(!blank($outletId), fn($query) => $query->where('outlet_id', $outletId))
            ->where(fn($query) => $query
                ->where(fn($products) => $products->where('item_type', Product::class)->whereIn('item_id', $productIds ?: [0]))
                ->orWhere(fn($variations) => $variations->where('item_type', ProductVariation::class)->whereIn('item_id', $variationIds ?: [0])))
            ->groupBy('item_type', 'item_id')
            ->selectRaw('item_type, item_id, SUM(quantity) as quantity')
            ->get()
            ->mapWithKeys(fn($row) => [$row->item_type . '|' . $row->item_id => (int) $row->quantity])
            ->all();
    }

    /**
     * Every customer row on this number. Numbers were stored both with and
     * without the leading 0 before they were normalised, so both are matched.
     * Staff and admin accounts are never customers here.
     */
    private function customersOn(string $phone): Collection
    {
        return User::role(EnumRole::CUSTOMER)
            ->whereIn('phone', [$phone, '0' . $phone, '880' . $phone, '+880' . $phone])
            ->where(fn($code) => $code->whereIn('country_code', [self::COUNTRY_CODE, '880'])->orWhereNull('country_code')->orWhere('country_code', ''))
            ->get();
    }

    /** A real account before a guest row; the newest of either. */
    private function pick(Collection $rows): ?User
    {
        return $rows->sortBy(fn(User $user) => [(int) $user->is_guest === Ask::YES ? 1 : 0, -$user->id])->first();
    }

    private function findOrCreateCustomer(string $phone, string $name): User
    {
        $existing = $this->pick($this->customersOn($phone));
        if ($existing) {
            return $existing;
        }

        // The same kind of row the till's "add customer" writes: it records who
        // bought and where the order SMS goes. Nobody can sign in with it; the
        // customer can claim it by OTP later, which merges their orders.
        $user = User::create([
            'name'              => $name,
            'username'          => AppLibrary::username($name),
            'email'             => null,
            'phone'             => $phone,
            'country_code'      => self::COUNTRY_CODE,
            'password'          => Hash::make(Str::random(40)),
            'email_verified_at' => now(),
            'status'            => Status::ACTIVE,
            'is_guest'          => Ask::YES,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** The delivery addresses this number used before, newest first. */
    private function recentAddresses(Collection $userIds): array
    {
        $fromOrders = OrderAddress::whereIn('user_id', $userIds)->where('address_type', AddressType::SHIPPING)
            ->orderByDesc('id')->limit(30)->get(['full_name', 'state', 'city', 'address']);
        $saved      = Address::whereIn('user_id', $userIds)->orderByDesc('id')->limit(10)->get(['full_name', 'state', 'city', 'address']);

        return $fromOrders->concat($saved)
            ->filter(fn($address) => filled($address->address))
            ->unique(fn($address) => mb_strtolower(trim($address->full_name . '|' . $address->state . '|' . $address->city . '|' . $address->address)))
            ->take(self::ADDRESS_LIMIT)
            ->map(fn($address) => [
                'full_name' => (string) $address->full_name,
                'state'     => (string) $address->state,
                // The thana; blank on an address saved before it was asked for.
                'thana'     => (string) $address->city,
                'address'   => (string) $address->address,
            ])
            ->values()
            ->all();
    }

    private function writeAddress(Order $order, array $data, Outlet $outlet): void
    {
        if ((int) $order->order_type === OrderType::PICK_UP) {
            OrderOutletAddress::create([
                'order_id'     => $order->id,
                'user_id'      => $order->user_id,
                'name'         => $outlet->name,
                'email'        => $outlet->email,
                'phone'        => $outlet->phone,
                'country_code' => $outlet->country_code,
                'latitude'     => $outlet->latitude,
                'longitude'    => $outlet->longitude,
                'city'         => $outlet->city,
                'state'        => $outlet->state,
                'zip_code'     => $outlet->zip_code,
                'address'      => $outlet->address,
            ]);

            return;
        }

        // Shipping and billing alike, as a website order writes them.
        foreach ([AddressType::SHIPPING, AddressType::BILLING] as $type) {
            OrderAddress::create([
                'order_id'     => $order->id,
                'user_id'      => $order->user_id,
                'address_type' => $type,
                'full_name'    => $data['full_name'],
                'email'        => null,
                'country_code' => self::COUNTRY_CODE,
                'phone'        => $data['phone'],
                'country'      => self::COUNTRY,
                'state'        => $data['state'],
                // The thana lives in the city column.
                'city'         => $data['thana'] ?? null,
                'address'      => $data['address'],
            ]);
        }
    }

    /**
     * The customer's order messages (each follows Settings > Notification
     * Alert, as when a website order is accepted) and the shop's Telegram
     * chat. One failing never stops the others.
     */
    private function announce(int $orderId): void
    {
        foreach ([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class] as $event) {
            try {
                $event::dispatch(['order_id' => $orderId, 'status' => OrderStatus::CONFIRMED]);
            } catch (\Throwable $exception) {
                Log::warning('Manual order ' . $orderId . ': ' . class_basename($event) . ' failed: ' . $exception->getMessage());
            }
        }

        try {
            SendOnlineOrderTelegram::dispatch(['order_id' => $orderId]);
        } catch (\Throwable $exception) {
            Log::warning('Manual order ' . $orderId . ': Telegram failed: ' . $exception->getMessage());
        }
    }

    private function cashOnDelivery(): int
    {
        return (int) (PaymentGateway::where('slug', 'cashondelivery')->value('id') ?? PaymentGatewayId::CASH_ON_DELIVERY);
    }

    private function decimals(): int
    {
        return (int) env('CURRENCY_DECIMAL_POINT', 2);
    }
}
