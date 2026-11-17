<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

/** One line of the price change history. `can_undo` is set by PriceChangeService. */
class PriceChangeResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'           => $this->id,
            'direction'    => $this->direction,
            'mode'         => $this->mode,
            'amount'       => (float) $this->amount,
            'round_to'     => $this->round_to,
            'scope'        => $this->scope,
            'scope_name'   => $this->scope_name,
            'move_special' => (bool) $this->move_special,
            'changed'      => (int) $this->changed,
            'unchanged'    => (int) $this->unchanged,
            'skipped'      => (int) $this->skipped,
            'by'           => $this->user?->name,
            'at'           => $this->created_at ? AppLibrary::datetime($this->created_at) : null,
            'undone'       => $this->undone_at !== null,
            'undone_at'    => $this->undone_at ? AppLibrary::datetime($this->undone_at) : null,
            'undone_by'    => $this->undoneBy?->name,
            'restored'     => $this->restored,
            'left_alone'   => $this->left_alone,
            'can_undo'     => (bool) $this->resource->getAttribute('can_undo'),
        ];
    }
}
