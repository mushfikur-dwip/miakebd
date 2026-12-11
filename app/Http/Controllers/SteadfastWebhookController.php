<?php

namespace App\Http\Controllers;

use App\Services\SteadfastCourier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/steadfast/webhook - Steadfast Courier calls this the moment a
 * parcel's status changes, with "Authorization: Bearer <token>" (the token
 * shown on Admin -> Settings -> Steadfast Courier). Payload: notification_type
 * (delivery_status | tracking_update), consignment_id, invoice, status,
 * tracking_message, updated_at. See SteadfastCourier::webhook().
 *
 * Steadfast waits 5 seconds for a 2xx, sends again after a 5xx, and never
 * after a 4xx.
 */
class SteadfastWebhookController extends Controller
{
    public function __invoke(Request $request, SteadfastCourier $steadfast): JsonResponse
    {
        [$code, $body] = $steadfast->webhook((array) $request->json()->all(), $request->bearerToken());

        return response()->json($body, $code);
    }
}
