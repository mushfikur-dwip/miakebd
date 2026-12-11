<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use App\Services\PriceSheetService;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the Price Sheet: the product, its regular price and the box.
 *
 * `special_price` is what the box holds for the chosen target - the product's
 * own offer for the whole shop, or the campaign's price when the list was
 * asked for a campaign (PriceSheetService::list marks those rows).
 */
class PriceSheetRowResource extends JsonResource
{
    public function toArray($request): array
    {
        $forCampaign = $this->resource->getAttribute('sheet_for_campaign') === true;
        $campaign    = $this->resource->getAttribute('sheet_campaign_price');

        $box = $forCampaign
            ? ['special_price' => $campaign === null ? '' : AppLibrary::flatAmountFormat($campaign), 'offer' => null]
            : PriceSheetService::box($this->resource);

        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'sku'            => $this->sku,
            'cover'          => $this->thumb,
            'status'         => $this->status,
            'category_name'  => $this->category?->name,
            'price'          => AppLibrary::flatAmountFormat(PriceSheetService::regular($this->resource)),
            'has_variations' => (int) $this->variations_count > 0,
        ] + $box;
    }
}
