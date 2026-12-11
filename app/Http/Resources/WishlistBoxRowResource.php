<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One wish in the Wishlist Box, as WishlistBoxService::row() shapes it.
 *
 * `key` tells every row apart: a website heart and a staff note come from two
 * tables and can share an id. Only a staff note can be deleted from here - a
 * heart is the customer's own.
 */
class WishlistBoxRowResource extends JsonResource
{
    public function toArray($request): array
    {
        $row = $this->resource;

        return [
            'key'            => $row['source'] . '-' . $row['id'],
            'id'             => $row['id'],
            'source'         => $row['source'],
            'customer_id'    => $row['customer_id'],
            'customer_name'  => $row['customer_name'],
            'customer_phone' => $row['customer_phone'],
            'product_id'     => $row['product_id'],
            'product_name'   => $row['product_name'],
            'note'           => $row['note'],
            'added_by'       => $row['added_by'],
            'date'           => $row['created_at'] !== '' ? AppLibrary::datetime($row['created_at']) : null,
            'can_delete'     => $row['source'] === 'staff',
        ];
    }
}
