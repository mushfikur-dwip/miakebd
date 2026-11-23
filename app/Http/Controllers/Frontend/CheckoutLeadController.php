<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\CheckoutLeadCapture;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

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
}
