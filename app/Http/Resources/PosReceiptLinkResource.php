<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One receipt link in the history a till sale's page shows in the admin: when
 * its SMS went and to which number, until when it opens, how often it was
 * opened, and when it was destroyed.
 *
 * Never the link itself: the secret in its address is not stored anywhere
 * (App\Support\PosReceipt), and the fingerprint that is stored has no place
 * outside the database.
 */
class PosReceiptLinkResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'              => (int) $this->id,
            // open | destroyed | failed (its SMS never left) | locked (wrong
            // digits closed it) - PosReceiptLink::state().
            'state'           => $this->resource->state(),
            'phone'           => (string) $this->phone,
            'sent_at'         => $this->moment($this->sent_at),
            // What the SMS company answered when it refused the message
            // ("1007: Balance Insufficient"); null for any other link.
            'failure'         => filled($this->failure) ? (string) $this->failure : null,
            'expires_at'      => $this->moment($this->expires_at),
            'open_count'      => (int) $this->open_count,
            // Wrong digits typed at the link's lock, and when the fifth one
            // closed it for good (state "locked").
            'wrong_tries'     => (int) $this->wrong_tries,
            'locked_at'       => $this->moment($this->locked_at),
            'first_opened_at' => $this->moment($this->first_opened_at),
            'last_opened_at'  => $this->moment($this->last_opened_at),
            'destroyed_at'    => $this->moment($this->destroyed_at),
        ];
    }

    private function moment($value): ?string
    {
        return $value ? AppLibrary::datetime($value) : null;
    }
}
