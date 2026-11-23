<?php

namespace App\Http\Resources;


use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Status;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PosReceiptLink;
use App\Models\PosSaleChange;
use App\Support\PaymentLink;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderDetailsResource extends JsonResource
{
    /**
     * The Online Orders list row's parcel and courier record, put here by
     * OnlineOrderController::index (SteadfastCourier::rows reads the whole
     * page at once). Null everywhere else.
     */
    public ?array $courier = null;

    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id'                             => $this->id,
            'order_serial_no'                => $this->order_serial_no,
            'user_id'                        => $this->user_id,
            // Opens /payment/{gateway}/pay/{id} - see PaymentLink.
            'payment_token'                  => PaymentLink::token((int) $this->id),
            "subtotal_currency_price"        => AppLibrary::currencyAmountFormat($this->subtotal),
            "tax_currency_price"             => AppLibrary::currencyAmountFormat($this->tax),
            "discount"                       => (float) ($this->discount ?? 0),
            "discount_currency_price"        => AppLibrary::currencyAmountFormat($this->discount),
            // Added to round a till bill up to a whole taka (PosRounding).
            "rounding"                       => (float) ($this->rounding ?? 0),
            "rounding_currency_price"        => AppLibrary::currencyAmountFormat($this->rounding ?? 0),
            "wallet_discount_currency_price" => AppLibrary::currencyAmountFormat($this->wallet_discount ?? 0),
            "wallet_discount"                => $this->wallet_discount ?? 0,
            "total_currency_price"           => AppLibrary::currencyAmountFormat($this->total),
            "total_amount_price"             => AppLibrary::flatAmountFormat($this->total),
            "shipping_charge_currency_price" => AppLibrary::currencyAmountFormat($this->shipping_charge),
            'order_type'                     => $this->order_type,
            'order_date'                     => AppLibrary::date($this->order_datetime),
            'order_time'                     => AppLibrary::time($this->order_datetime),
            'order_datetime'                 => AppLibrary::datetime($this->order_datetime),
            'payment_method'                 => $this->payment_method,
            'payment_method_name'            => $this->paymentMethod?->name,
            'payment_method_slug'            => $this->paymentMethod?->slug,
            'purchase_confirmed'             => $this->resource instanceof Order
                && !$this->resource->isTillOrder() && !$this->resource->isManual()
                && $this->resource->isConfirmedPurchase(),
            'payment_status'                 => $this->payment_status,
            'status'                         => $this->status,
            'reason'                         => $this->reason,
            'source'                         => $this->source,
            // Typed in by staff from Facebook, Messenger, WhatsApp... (Add Order):
            // the channel's name, who entered it and their note. Blank for a
            // website or till order. The note and the name are the shop's own
            // business - the customer's order page never gets them.
            'is_manual'                      => $isManual = $this->resource instanceof Order && $this->resource->isManual(),
            'channel_name'                   => $isManual ? trans('source.' . $this->source) : '',
            'staff_note'                     => $this->when($request->is('api/admin/*'), fn() => $isManual ? (string) $this->staff_note : ''),
            'created_by_name'                => $this->when($request->is('api/admin/*'), fn() => $isManual ? ($this->createdBy?->name ?? '') : ''),
            'active'                         => (int) $this->active,
            'return_and_refund'              => !$this->returnAndRefund,
            'user'                           => new UserResource($this->user),
            // Which branch sold or packs it is the shop's own business: the
            // customer's order page never gets it (owner, 2026-11-10). A
            // pick-up order's branch reaches the customer as outlet_address.
            'branch'                         => $this->when($request->is('api/admin/*'), fn() => new OutletResource($this->outlet)),
            'branch_name'                    => $this->when($request->is('api/admin/*'), fn() => $this?->outlet?->name ?? ''),
            'packed_at_name'                 => $this->when($request->is('api/admin/*'), fn() => $this->packedAt()),
            // The order's parcel at Steadfast Courier: booked, refused (with
            // the reason) or not sent yet. Null for pick-up and till orders,
            // and while Steadfast is off. The shop's own business, and only on
            // the one-order answers (a query a row would slow the list).
            'steadfast'                      => $this->when($request->is('api/admin/online-order/*') || ($request->is('api/admin/online-order') && $request->isMethod('post')), fn() => $this->resource instanceof Order ? app(\App\Services\SteadfastCourier::class)->summary($this->resource) : null),
            // The list's Parcel column and courier line; on the list only.
            'courier'                        => $this->when($request->is('api/admin/online-order') && $request->isMethod('get'), fn() => $this->courier),
            'sales_by_id'                    => $this->sales_by_id,
            'sales_by_name'                  => $this->salesBy?->name ?? '',
            'order_address'                  => AddressResource::collection($this->address),
            'outlet_address'                 => new OutletResource($this?->outletAddress),
            'order_products'                 => OrderProductResource::collection($this->orderProducts),
            // Sold beyond stock: units this order sold past recorded stock, for
            // the admin's red badge. Customers' own order lists never get it.
            // Only active lines: a cancelled or reversed sale handed its units
            // back (its lines went inactive), so it no longer counts.
            'beyond_stock' => $this->when($request->is('api/admin/*'), fn() => (int) $this->orderProducts->where('status', Status::ACTIVE)->sum('beyond_stock')),
            'pos_payment_method'             => $this->pos_payment_method,
            'pos_payment_method_name'        => trans("posPaymentMethod." . $this->pos_payment_method),
            'pos_payment_note'               => $this->pos_payment_note,
            "pos_received_amount"            => AppLibrary::flatAmountFormat($this->pos_received_amount),
            "pos_currency_received_amount"   => AppLibrary::currencyAmountFormat($this->pos_received_amount),
            // The notes handed over less what was due in notes: the whole
            // total for a cash sale, the cash part of a split.
            "change_currency_amount"         => AppLibrary::currencyAmountFormat($this->changeDue()),
            // The parts of a split sale, in till order; empty for a single method.
            'pos_payments'                   => $this->isTillSale() && $this->resource->isSplit()
                ? array_map(fn(array $tender) => [
                    'method'          => $tender['method'],
                    'method_name'     => trans('posPaymentMethod.' . $tender['method']),
                    'amount'          => AppLibrary::flatAmountFormat($tender['amount']),
                    'amount_currency' => AppLibrary::currencyAmountFormat($tender['amount']),
                    'note'            => $tender['note'],
                ], $this->resource->tenders())
                : [],
            // A till sale taken back with Reverse (cancelled), and every
            // correction made to it, oldest first.
            'is_reversed'                    => $this->isTillSale() && in_array((int) $this->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true),
            'pos_changes'                    => $this->isTillSale()
                ? PosSaleChangeResource::collection(PosSaleChange::with('creator:id,name')->where('order_id', $this->id)->orderBy('id')->get())
                : [],
            // The receipt links sent with this till sale's SMS, oldest first:
            // the history that stays after a link has destroyed itself. The
            // shop's own record - never part of what a customer is sent.
            'receipt_links'                  => $this->when(
                $request->is('api/admin/*') && $this->isTillSale(),
                fn() => PosReceiptLinkResource::collection(PosReceiptLink::where('order_id', $this->id)->orderBy('id')->get())
            ),
        ];
    }

    /**
     * The branch the parcel comes from: the one staff chose for an order they
     * typed in, or for a website delivery order the branch its lines came off
     * (OnlinePacking). Blank for a till sale, a website pick-up (its address
     * says where) and an order that still sits on the whole-shop pool.
     */
    private function packedAt(): string
    {
        if (!$this->resource instanceof Order || $this->resource->isTillOrder()) {
            return '';
        }
        if ($this->resource->isManual()) {
            return (string) ($this->outlet?->name ?? '');
        }
        if ((int) $this->order_type !== OrderType::DELIVERY) {
            return '';
        }

        $branches = $this->orderProducts->pluck('outlet_id')->filter()->unique()->values();

        return $branches->isEmpty() ? '' : Outlet::whereIn('id', $branches)->orderBy('id')->pluck('name')->implode(', ');
    }

    private function isTillSale(): bool
    {
        return $this->resource instanceof Order && $this->resource->isTillOrder();
    }

    private function changeDue(): float
    {
        if (!$this->resource instanceof Order) {
            return 0.0;
        }

        return max(0.0, round((float) $this->resource->pos_received_amount - $this->resource->cashDue(), 2));
    }
}
