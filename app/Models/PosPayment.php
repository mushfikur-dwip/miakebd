<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a split till sale: how much was paid by one method, with the
 * reference that method needs. Read through Order::tenders(), never on its
 * own, so single-method sales (which have no rows) read the same way.
 */
class PosPayment extends Model
{
    protected $fillable = [
        'order_id',
        'method',
        'amount',
        'note',
    ];

    protected $casts = [
        'id'       => 'integer',
        'order_id' => 'integer',
        'method'   => 'integer',
        'amount'   => 'decimal:6',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
