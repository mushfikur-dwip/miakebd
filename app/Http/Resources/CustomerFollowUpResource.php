<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use App\Services\CustomerFollowUpService;
use App\Support\PhoneDial;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerFollowUpResource extends JsonResource
{
    public function toArray($request): array
    {
        $lastPurchase = $this->last_purchase_at;

        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'phone'            => $this->phone === null ? '' : $this->phone,
            'country_code'     => $this->country_code,
            'dial'             => PhoneDial::digits($this->country_code, $this->phone),
            'is_guest'         => (int) $this->is_guest,
            'last_purchase_at' => $lastPurchase ? AppLibrary::date($lastPurchase) : null,
            'days_since'       => CustomerFollowUpService::daysSince($lastPurchase),
            'purchase_count'   => (int) $this->purchase_count,
            'purchase_total'   => AppLibrary::currencyAmountFormat($this->purchase_total ?? 0),
            'last_note'        => $this->last_note ? [
                'note'       => $this->last_note->note,
                'channel'    => $this->last_note->channel,
                'created_at' => AppLibrary::date($this->last_note->created_at),
                'by'         => $this->last_note->author->name ?? '',
            ] : null,
            'last_sms_at'      => $this->last_sms_at ? AppLibrary::date($this->last_sms_at) : null,
        ];
    }
}
