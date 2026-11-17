<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One product's prices before and after a PriceChange: what undo restores from. */
class PriceChangeItem extends Model
{
    protected $table = 'price_change_items';

    public $timestamps = false;

    protected $fillable = ['price_change_id', 'product_id', 'before', 'after'];

    protected $casts = [
        'id'              => 'integer',
        'price_change_id' => 'integer',
        'product_id'      => 'integer',
        'before'          => 'array',
        'after'           => 'array',
    ];
}
