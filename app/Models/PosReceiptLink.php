<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The record of one receipt link sent with a till sale's SMS. See
 * App\Support\PosReceipt, the only place these are made, opened or destroyed.
 */
class PosReceiptLink extends Model
{
    public const OPEN      = 'open';
    public const DESTROYED = 'destroyed';
    public const FAILED    = 'failed';
    public const LOCKED    = 'locked';

    protected $table = 'pos_receipt_links';

    protected $fillable = ['order_id', 'token_hash', 'phone', 'expires_at'];

    // Never part of an array or JSON form of the row, whoever builds one.
    protected $hidden = ['token_hash'];

    protected $casts = [
        'id'              => 'integer',
        'order_id'        => 'integer',
        'open_count'      => 'integer',
        // Wrong digits typed at the link's lock; the fifth closes it for good.
        'wrong_tries'     => 'integer',
        'locked_at'       => 'datetime',
        // What the SMS company answered when it refused the message.
        'failure'         => 'string',
        'expires_at'      => 'datetime',
        'sent_at'         => 'datetime',
        'first_opened_at' => 'datetime',
        'last_opened_at'  => 'datetime',
        'destroyed_at'    => 'datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Still opens the receipt: not destroyed, and inside its three days. */
    public function isOpen(?Carbon $now = null): bool
    {
        return $this->destroyed_at === null
            && $this->token_hash !== null
            && $this->expires_at->gt($now ?: now());
    }

    /** How many more wrong digits its lock takes before it closes for good. */
    public function triesLeft(): int
    {
        return max(0, \App\Support\PosReceipt::MAX_WRONG_TRIES - (int) $this->wrong_tries);
    }

    /**
     * What the sale's page in the admin says about it. A link past its time
     * reads as destroyed whether or not the sweep has reached it yet: it
     * opens nothing either way. `failed` is a link whose SMS never left, and
     * `locked` one that wrong digits closed.
     */
    public function state(?Carbon $now = null): string
    {
        if ($this->locked_at !== null) {
            return self::LOCKED;
        }

        if ($this->isOpen($now)) {
            return self::OPEN;
        }

        return $this->sent_at === null && $this->destroyed_at !== null ? self::FAILED : self::DESTROYED;
    }
}
