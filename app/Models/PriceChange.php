<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One click of the Price Sheet's "increase / decrease all prices" (PriceChangeService). */
class PriceChange extends Model
{
    protected $table = 'price_changes';

    protected $fillable = [
        'user_id', 'direction', 'mode', 'amount', 'round_to', 'scope', 'scope_id', 'scope_name', 'move_special',
        'changed', 'unchanged', 'skipped', 'undone_at', 'undone_by', 'restored', 'left_alone',
    ];

    protected $casts = [
        'id'           => 'integer',
        'user_id'      => 'integer',
        'amount'       => 'float',
        'round_to'     => 'integer',
        'scope_id'     => 'integer',
        'move_special' => 'boolean',
        'changed'      => 'integer',
        'unchanged'    => 'integer',
        'skipped'      => 'integer',
        'undone_at'    => 'datetime',
        'undone_by'    => 'integer',
        'restored'     => 'integer',
        'left_alone'   => 'integer',
    ];

    /** withTrashed: the history still names a staff member who has since left. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceChangeItem::class, 'price_change_id');
    }
}
