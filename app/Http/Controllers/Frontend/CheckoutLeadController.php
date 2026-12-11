<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\CheckoutLeadBasket;
use App\Services\CheckoutLeadCapture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The checkout form's autosave: the shopper's details and basket as they
 * type, so staff can call about it if they never finish - see
 * App\Services\CheckoutLeadCapture for the actual rules. Always answers 204:
 * a junk payload, a signed-out visitor or a throttled capture is invisible
 * to the browser, never an error it has to handle.
 */
class CheckoutLeadController extends Controller
{
    public function __construct(private CheckoutLeadCapture $capture)
    {
    }

    public function store(Request $request): Response
    {
        // $request->ip() is the real visitor here - a 2026-10-20 probe showed
        // LiteSpeed hands Laravel the client address directly. App\Support\ClientIp
        // is deliberately NOT used for this limit: it reads X-Forwarded-For,
        // which any visitor can forge, so trusting it here would let an abuser
        // rotate the header and dodge the per-IP new-row cap entirely.
        $this->capture->capture($request->all(), $request->user('sanctum'), (string) $request->ip());

        return response()->noContent();
    }

    /**
     * The link in the "your order is waiting" text (the /c/{code} page):
     * the shopper's products as they can be bought now - see
     * App\Services\CheckoutLeadBasket. Every link that opens nothing gets the
     * same 404 "expired", whatever the reason, and a lookup that throws is
     * the same answer: the page then simply says the link has expired.
     */
    public function basket(string $code, CheckoutLeadBasket $basket): JsonResponse
    {
        try {
            $data = $basket->open($code);
        } catch (\Throwable $exception) {
            $this->logBasketFailureOnce($exception);

            $data = null;
        }

        // Never stored by a browser or anything in between: the same
        // address answers differently once the shopper has ordered.
        $headers = ['Cache-Control' => 'no-store, private'];

        if ($data === null) {
            return response()->json(['status' => false, 'message' => 'expired'], 404, $headers);
        }

        return response()->json(['data' => $data], 200, $headers);
    }

    /**
     * Once per clock hour (LOG_LEVEL=error in production; a broken link
     * retried by a phone would otherwise fill the log). Class and place
     * only, never getMessage(): a failed query's message carries its bindings.
     */
    private function logBasketFailureOnce(\Throwable $exception): void
    {
        try {
            if (!Cache::add('checkout-lead:basket:logged:' . now()->format('YmdH'), true, 7200)) {
                return;
            }
        } catch (\Throwable) {
            // The cache itself is what failed: log anyway.
        }

        Log::error('checkout-lead basket link failed', [
            'error' => $exception::class,
            'code'  => $exception->getCode(),
            'at'    => basename($exception->getFile()) . ':' . $exception->getLine(),
        ]);
    }
}
