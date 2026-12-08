<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

class SearchLogResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'               => $this->id,
            'term'             => $this->term,
            'searches'         => $this->searches,
            'results'          => $this->results,
            'match'            => $this->match,
            // AppLibrary::datetime() parses null as "now" rather than leaving
            // it empty, so a never-searched/blank timestamp must be guarded
            // here rather than formatted.
            'last_searched_at' => $this->last_searched_at ? AppLibrary::datetime($this->last_searched_at) : null,
        ];
    }
}
