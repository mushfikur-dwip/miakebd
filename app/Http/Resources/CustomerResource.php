<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use App\Support\PhoneDial;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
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
            "id"           => $this->id,
            "name"         => $this->name,
            "username"     => $this->username,
            "email"        => $this->email,
            "phone"        => $this->phone === null ? '' : $this->phone,
            "status"       => $this->status,
            "image"        => $this->image,
            "country_code" => $this->country_code,
            // A guest row (saved at the till, or left by guest checkout) is not
            // an account: nobody can sign in with it. The page says which is which.
            "is_guest"     => (int) $this->is_guest,
            "joined"       => $this->created_at ? AppLibrary::date($this->created_at) : null,
            // Digits for tel: and WhatsApp links, as the follow-up page builds them.
            "dial"         => PhoneDial::digits($this->country_code, $this->phone),
            // Counted by the list (CustomerService::list); null where it was not.
            "purchases"    => $this->purchases_count === null ? null : (int) $this->purchases_count,
        ];
    }
}
