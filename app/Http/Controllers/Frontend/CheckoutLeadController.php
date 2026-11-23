<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\CheckoutLeadCapture;
use App\Support\ClientIp;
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
        // The site sits behind Hostinger's CDN; $request->ip() can be the CDN
        // edge, not the shopper - ClientIp::of() reads the real visitor address
        // the same way MetaConversionsService does, so the per-IP new-row limit
        // actually limits one visitor, not every shopper behind the same edge.
        $this->capture->capture($request->all(), $request->user('sanctum'), (string) ClientIp::of($request));

        return response()->noContent();
    }
}
