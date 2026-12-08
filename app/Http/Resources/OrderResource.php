<?php

namespace App\Http\Resources;


use App\Enums\Status;
use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id'                   => $this->id,
            'order_serial_no'      => $this->order_serial_no,
            'user_id'              => $this->user_id,
            'branch'               => new OutletResource($this->outlet),
            'branch_name'          => $this?->outlet?->name ?? '',
            "total_amount_price"   => AppLibrary::flatAmountFormat($this->total),
            "total_currency_price" => AppLibrary::currencyAmountFormat($this->total),
            "wallet_discount"      => $this->wallet_discount,
            "wallet_discount_currency_price" => AppLibrary::currencyAmountFormat($this->wallet_discount),
            'payment_status'       => $this->payment_status,
            'status'               => $this->status,
            'status_name'          => trans('orderStatus.' . $this->status),
            'order_items'          => optional($this->orderProducts)->count(),
            'order_datetime'       => AppLibrary::datetime($this->order_datetime),
            'user'                 => new UserResource($this->user),
            // Sold beyond stock: units this order sold past recorded stock, for
            // the admin's red badge. Customers' own order lists never get it.
            // Only active lines: a cancelled or reversed sale handed its units
            // back (its lines went inactive), so it no longer counts.
            'beyond_stock' => $this->when($request->is('api/admin/*'), fn() => (int) $this->orderProducts->where('status', Status::ACTIVE)->sum('beyond_stock')),
        ];
    }
}
