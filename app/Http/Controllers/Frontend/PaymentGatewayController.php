<?php

namespace App\Http\Controllers\Frontend;


use App\Http\Controllers\Admin\AdminController;
use App\Http\Requests\PaginateRequest;
use App\Http\Resources\SimplePaymentGatewayResource;
use App\Services\PaymentGatewayService;
use App\Support\VerifiedGateways;
use Exception;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Facades\Log;


class PaymentGatewayController extends AdminController
{
    private PaymentGatewayService $paymentGatewayService;

    public function __construct(PaymentGatewayService $paymentGatewayService)
    {
        parent::__construct();
        $this->paymentGatewayService = $paymentGatewayService;
    }

    public function index(PaginateRequest $request): \Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            // Only the gateways allowed to settle an order are offered to a
            // shopper - see VerifiedGateways. The admin list is untouched: it
            // uses the same service through its own controller.
            $gateways = $this->paymentGatewayService->list($request);
            $verified = fn ($gateway) => VerifiedGateways::allows($gateway->slug);

            if ($gateways instanceof AbstractPaginator) {
                $gateways->setCollection($gateways->getCollection()->filter($verified)->values());
            } else {
                $gateways = collect($gateways)->filter($verified)->values();
            }

            return SimplePaymentGatewayResource::collection($gateways);
        } catch (Exception $exception) {
            // Nothing this endpoint can fail with is a message the shop wrote
            // for a shopper - it only lists gateways - so no exception text
            // goes out: a database or driver failure used to hand an anonymous
            // caller the SQL and its table names. The real one is logged.
            Log::error('Storefront payment gateway list failed: ' . $exception->getMessage());

            return response([
                'status'  => false,
                'message' => config('app.debug') ? $exception->getMessage() : trans('all.message.something_wrong'),
            ], 422);
        }
    }
}
