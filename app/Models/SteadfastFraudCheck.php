<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer's courier record at Steadfast (parcels delivered and cancelled
 * across every merchant), by 11-digit phone. Written only by
 * App\Services\SteadfastCourier::fraudCheck(); kept for a day.
 */
class SteadfastFraudCheck extends Model
{
    /** How long an answer is reused before Steadfast is asked again. */
    public const FRESH_HOURS = 24;

    protected $table = 'steadfast_fraud_checks';

    protected $fillable = ['phone', 'total', 'delivered', 'cancelled', 'success_ratio', 'reports', 'volume_band', 'checked_at'];

    protected $casts = [
        'id'            => 'integer',
        'total'         => 'integer',
        'delivered'     => 'integer',
        'cancelled'     => 'integer',
        'success_ratio' => 'float',
        'reports'       => 'integer',
        'checked_at'    => 'datetime',
    ];

    public function isFresh(): bool
    {
        return $this->checked_at !== null && $this->checked_at->gt(now()->subHours(self::FRESH_HOURS));
    }

    /** What the admin screens show. */
    public function summary(): array
    {
        return [
            'total'         => $this->total,
            'delivered'     => $this->delivered,
            'cancelled'     => $this->cancelled,
            'success_ratio' => $this->success_ratio,
            'reports'       => (int) $this->reports,
            // none, low (1-5 parcels), medium (6-20), high (21-200),
            // very_high (200+); null when Steadfast did not say.
            'volume_band'   => $this->volume_band,
            'checked_at'    => $this->checked_at?->format('d-m-Y h:i A') ?? '',
            'checked_iso'   => $this->checked_at?->toIso8601String() ?? '',
        ];
    }
}
