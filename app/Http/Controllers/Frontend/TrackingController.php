<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Requests\TrackEventRequest;
use App\Http\Requests\TrackIdentifyRequest;
use App\Models\Product;
use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use App\Support\AnonymousEventHold;
use App\Support\MetaPixel;
use Illuminate\Http\Response;

/**
 * The storefront's own endpoint for mirroring pixel events to Meta's
 * Conversions API and TikTok's Events API.
 *
 * A blocked browser cannot reach facebook.net, but it can still reach this
 * site - so the event survives. Each one carries the same event_id as the
 * browser's attempt, and Meta keeps whichever arrives first.
 *
 * Everything that decides money - prices, quantities in the total, the
 * currency - is read from the database here. The request only says which
 * products were involved.
 */
class TrackingController extends Controller
{
    public function __construct(private MetaConversionsService $meta, private TikTokEventsService $tiktok)
    {
    }

    public function store(TrackEventRequest $request): Response
    {
        // Variant lines persisted by older storefronts have only the variant
        // SKU. Their browser pixel needs the parent catalogue IDs, even if
        // server tracking is switched off.
        $event = $request->validated('event');
        $basket = in_array($event, ['InitiateCheckout', 'AddPaymentInfo'], true);
        $resolveCatalogue = $basket && $request->boolean('resolve_catalogue');
        $enabled = $this->meta->enabled() || $this->tiktok->enabled();
        if (!$enabled && !$resolveCatalogue) {
            return response()->noContent();
        }

        try {
            $data = $basket
                ? $this->checkoutData($request->validated('contents', []))
                : $this->productData($request);

            if ($data === null) {
                return response()->noContent();
            }

            if ($resolveCatalogue) {
                $catalogue = response(['contents' => $data['contents']]);
                if (!$enabled) {
                    return $catalogue;
                }
            }

            $user = auth('sanctum')->user();
            $url  = $this->sourceUrl($request->validated('source_url'));
            // A guest's checkout and basket events wait a few minutes for the
            // guest form to say who they are - see identify() below.
            $ready = !AnonymousEventHold::applies($event, $user);

            // Each is a no-op when its own token is missing.
            $this->meta->queue($event, $request->validated('event_id'), $this->meta->userData($user, $request, $this->address()), $data, $url, $ready);
            $this->tiktok->queue($event, $request->validated('event_id'), $this->tiktok->userData($user, $request), $this->tiktok->properties($data), $url, $ready);
        } catch (\Throwable $e) {
            // Tracking is never worth a visible error.
        }

        return $catalogue ?? response()->noContent();
    }

    /**
     * The visitor behind earlier anonymous events has just said who they are:
     * the guest form started their session and saved their address, or they
     * signed in (pixelService.identify()). The held events they name are
     * filled in with their hashed details and let go, under the ids they
     * already had - see App\Support\AnonymousEventHold.
     *
     * 204 for everyone, signed in or not: a 401 here would sign the storefront
     * out (services/sessionGuard.js), for a call no shopper is waiting on.
     */
    public function identify(TrackIdentifyRequest $request): Response
    {
        $user = auth('sanctum')->user();

        if (!$user || (!$this->meta->enabled() && !$this->tiktok->enabled())) {
            return response()->noContent();
        }

        try {
            $ids = array_values(array_unique($request->validated('event_ids')));

            $this->meta->identify($ids, $user, $request, $this->address());
            $this->tiktok->identify($ids, $user, $request);
        } catch (\Throwable $e) {
            // Tracking is never worth a visible error.
        }

        return response()->noContent();
    }

    private function productData(TrackEventRequest $request): ?array
    {
        $product = Product::find($request->validated('product_id'));

        if (!$product) {
            return null;
        }

        return $this->meta->productData(
            $product,
            (int) ($request->validated('quantity') ?? 1),
            (int) $request->validated('variation_id', 0),
            $request->validated('price_source') ?? 'catalogue'
        );
    }

    private function checkoutData(array $lines): ?array
    {
        $contents = [];

        foreach ($lines as $line) {
            $product = Product::storefront()->active()->find($line['id'] ?? 0);

            if (!$product) {
                continue;
            }

            $contents[] = [
                'id'         => $this->meta->contentId($product),
                'quantity'   => (int) $line['quantity'],
                'item_price' => $this->meta->productValue($product, (int) ($line['variation_id'] ?? 0), $line['price_source'] ?? 'catalogue'),
            ];
        }

        if (blank($contents)) {
            return null;
        }

        return [
            'content_ids'  => array_values(array_unique(array_column($contents, 'id'))),
            'content_type' => 'product',
            'contents'     => $contents,
            'num_items'    => array_sum(array_column($contents, 'quantity')),
            'value'        => round(array_sum(array_map(fn($c) => $c['item_price'] * $c['quantity'], $contents)), 2),
            'currency'     => MetaPixel::resolve()['currency'],
        ];
    }

    /**
     * The customer's delivery address, when they are signed in and have one.
     * Its district, not its thana - see MetaConversionsService::userData().
     */
    private function address(): array
    {
        $user = auth('sanctum')->user();

        if (!$user) {
            return [];
        }

        $address = \App\Models\Address::where('user_id', $user->id)->latest('id')->first();

        return $address ? [
            'state'    => $address->state,
            'zip_code' => $address->zip_code,
            'country'  => $address->country,
        ] : [];
    }

    /** Only ever this shop's own URLs, never whatever the request claimed. */
    private function sourceUrl(?string $url): string
    {
        $base = rtrim((string) config('app.url'), '/');

        return $url && str_starts_with($url, $base) ? $url : $base;
    }
}
