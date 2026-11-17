<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A wish staff noted down by hand in the Wishlist Box. The customer's own
 * website wishlist is App\Models\Wishlist; the two are listed together by
 * WishlistBoxService and never written into each other.
 */
class ManualWish extends Model
{
    protected $table = 'manual_wishes';

    protected $fillable = [
        'user_id', 'customer_name', 'customer_phone', 'product_id', 'product_name', 'note', 'created_by',
    ];

    protected $casts = [
        'id'         => 'integer',
        'user_id'    => 'integer',
        'product_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
