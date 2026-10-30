<?php

namespace App\Models;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Order extends Model
{
    use HasFactory;

    protected $table = "orders";
    protected $fillable = [
        'order_serial_no',
        'user_id',
        'outlet_id',
        'sales_by_id',
        'tax',
        'discount',
        'subtotal',
        'total',
        'total_amount_for_cashback',
        'wallet_discount',
        'shipping_charge',
        'order_type',
        'order_datetime',
        'payment_method',
        'payment_status',
        'status',
        'reason',
        'source',
        'pos_payment_method',
        'pos_payment_note',
        'pos_received_amount',
        'active'
    ];

    protected $casts = [
        'id'                          => 'integer',
        'order_serial_no'             => 'string',
        'user_id'                     => 'integer',
        'outlet_id'                   => 'integer',
        'tax'                         => 'decimal:6',
        'discount'                    => 'decimal:6',
        'subtotal'                    => 'decimal:6',
        'total'                       => 'decimal:6',
        'total_amount_for_cashback'   => 'decimal:6',
        'wallet_discount'             => 'decimal:6',
        'shipping_charge'             => 'decimal:6',
        'order_type'                  => 'integer',
        'order_datetime'              => 'datetime',
        'payment_method'              => 'integer',
        'payment_status'              => 'integer',
        'status'                      => 'integer',
        'reason'                      => 'string',
        'source'                      => 'integer',
        'pos_payment_method'          => 'integer',
        'pos_payment_note'            => 'string',
        'pos_received_amount'         => 'decimal:6',
        'active'                      => 'integer'
    ];

    public function transaction(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Transaction::class);
    }

    public function orderProducts(): \Illuminate\Database\Eloquent\Relations\morphMany
    {
        return $this->morphMany(Stock::class, 'model');
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** The employee picked as "Sale By" at the till. */
    public function salesBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_by_id', 'id');
    }

    /**
     * What an employee's sales figures count: paid orders that were not later
     * cancelled or rejected. Paid-only matches the dashboard's total sales.
     * Returns are not subtracted - the figure is what was rung up.
     */
    public function scopeCountedAsSale($query)
    {
        return $query->where('payment_status', PaymentStatus::PAID)
            ->whereNotIn('status', [OrderStatus::CANCELED, OrderStatus::REJECTED]);
    }

    /** The same test as scopeCountedAsSale(), for an order already loaded. */
    public function countsAsSale(): bool
    {
        return (int) $this->payment_status === PaymentStatus::PAID
            && !in_array((int) $this->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true);
    }

    /**
     * What the Customer Follow-up page counts as the customer having bought
     * something - looser than scopeCountedAsSale(), which needs PAID on
     * every order. A till sale is paid at once, so POS still needs PAID; a
     * cash-on-delivery order is only paid on delivery, so online/pick-up
     * orders instead need `active` (a real placed order, not an abandoned
     * checkout). Either way a cancelled or rejected order never counts.
     */
    public function scopePurchase($query)
    {
        return $query->where(function ($group) {
            $group->where(function ($pos) {
                $pos->where('order_type', OrderType::POS)
                    ->where('payment_status', PaymentStatus::PAID);
            })->orWhere(function ($online) {
                $online->where('order_type', '!=', OrderType::POS)
                    ->where('active', Ask::YES);
            });
        })->whereNotIn('status', [OrderStatus::CANCELED, OrderStatus::REJECTED]);
    }

    /** Rung up at the till rather than ordered online. */
    public function isTillOrder(): bool
    {
        return (int) $this->source === Source::POS || (int) $this->order_type === OrderType::POS;
    }

    /**
     * Orders placed between two dates, both days included. Dates are parsed
     * like the report filters' from_date/to_date; without both there is no
     * limit, so callers can pass the request values straight through.
     */
    public function scopePlacedBetween($query, ?string $from, ?string $to)
    {
        if ($from && $to) {
            $query->whereDate('order_datetime', '>=', date('Y-m-d', strtotime($from)))
                ->whereDate('order_datetime', '<=', date('Y-m-d', strtotime($to)));
        }

        return $query;
    }

    public function outlet(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function address(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(OrderAddress::class);
    }

    public function outletAddress(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(OrderOutletAddress::class);
    }

    public function paymentMethod(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_method');
    }

    public function scopePending($query)
    {
        return $query->where('status', OrderStatus::PENDING);
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', OrderStatus::CONFIRMED);
    }

    public function scopeOngoing($query)
    {
        return $query->where('status', OrderStatus::ON_THE_WAY);
    }

    public function scopeDelivered($query)
    {
        return $query->where('status', OrderStatus::DELIVERED);
    }

    public function scopeCanceled($query)
    {
        return $query->where('status', OrderStatus::CANCELED);
    }

    public function scopeRejected($query)
    {
        return $query->where('status', OrderStatus::REJECTED);
    }

    public function returnAndRefund(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ReturnAndRefund::class);
    }
}
