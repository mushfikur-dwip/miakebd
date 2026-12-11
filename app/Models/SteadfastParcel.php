<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An order's parcel at Steadfast Courier: booked, being sent, or refused with
 * the reason. See App\Services\SteadfastCourier, the only place these change.
 */
class SteadfastParcel extends Model
{
    /** A request is on its way to Steadfast right now. */
    public const SENDING = 'sending';
    /** Steadfast took the parcel: consignment_id and tracking_code are set. */
    public const BOOKED = 'booked';
    /** Steadfast refused it or could not be reached; `error` says why. */
    public const FAILED = 'failed';
    /** Steadfast already holds a parcel under this invoice; its id is unknown here. */
    public const EXISTS = 'exists';

    protected $table = 'steadfast_parcels';

    /**
     * Steadfast's delivery statuses after which a parcel no longer moves:
     * `steadfast:sync-status` stops asking about it.
     */
    public const FINAL_DELIVERY_STATUSES = ['delivered', 'partial_delivered', 'cancelled'];

    protected $fillable = ['order_id', 'status', 'consignment_id', 'tracking_code', 'delivery_status', 'tracking_message', 'cod_amount', 'error', 'attempts', 'sent_at', 'status_checked_at', 'steadfast_updated_at'];

    protected $casts = [
        'id'         => 'integer',
        'order_id'   => 'integer',
        'attempts'   => 'integer',
        'cod_amount' => 'float',
        'sent_at'    => 'datetime',
        'status_checked_at' => 'datetime',
        'steadfast_updated_at' => 'datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Steadfast holds this parcel: never send the order again. */
    public function isBooked(): bool
    {
        return in_array($this->status, [self::BOOKED, self::EXISTS], true);
    }

    /** Booked and not yet delivered, partly delivered or cancelled at Steadfast. */
    public function scopeStillMoving($query)
    {
        return $query->whereIn('status', [self::BOOKED, self::EXISTS])
            ->where(fn($open) => $open
                ->whereNull('delivery_status')
                ->orWhereNotIn('delivery_status', self::FINAL_DELIVERY_STATUSES));
    }

    /** Not asked about (or told about) for $minutes. */
    public function scopeNotCheckedFor($query, int $minutes)
    {
        return $query->where(fn($stale) => $stale
            ->whereNull('status_checked_at')
            ->orWhere('status_checked_at', '<', now()->subMinutes($minutes)));
    }

    /** Delivered, partly delivered or cancelled at Steadfast: it will not change again. */
    public function isSettled(): bool
    {
        return in_array((string) $this->delivery_status, self::FINAL_DELIVERY_STATUSES, true);
    }
}
