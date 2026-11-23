<?php

namespace App\Http\Resources;

use App\Enums\Ask;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the Incomplete Orders admin list (also the PATCH response).
 *
 * CheckoutLead::phone is already the bare local digits a capture normalised
 * (e.g. "1712345678") - unlike the legacy multi-shape phone/country_code
 * pairs PhoneDial exists for, so the display/dial/whatsapp strings are built
 * directly here instead of through it.
 */
class CheckoutLeadResource extends JsonResource
{
    public function toArray($request): array
    {
        $order = $this->orderedOrder;
        $user  = $this->user;

        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'phone'           => '0' . $this->phone,
            'dial'            => 'tel:+880' . $this->phone,
            'whatsapp'        => 'https://wa.me/880' . $this->phone,
            'state'           => $this->state,
            'city'            => $this->city,
            'address'         => $this->address,
            'items'           => $this->items ?? [],
            'total'           => $this->total,
            'step'            => (int) $this->step,
            'status'          => (int) $this->status,
            'note'            => $this->note,
            'handled_by_name' => $this->handler->name ?? null,
            'last_seen_at'    => $this->last_seen_at?->toIso8601String(),
            'created_at'      => $this->created_at?->toIso8601String(),
            'is_guest'        => $user === null ? null : ($user->is_guest == Ask::YES),
            // Decides the admin link the same way SoldBeyondStockComponent's
            // orderLink() does: a till sale opens in the POS order view, an
            // online one in the regular order view.
            'order'           => $order === null ? null : [
                'id'     => $order->id,
                'serial' => $order->order_serial_no,
                'type'   => $order->isTillOrder() ? 'pos' : 'online',
            ],
        ];
    }
}
