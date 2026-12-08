<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerFollowUpNoteResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'         => $this->id,
            'note'       => $this->note,
            'channel'    => $this->channel,
            'created_at' => AppLibrary::date($this->created_at),
            'by'         => $this->author->name ?? '',
        ];
    }
}
