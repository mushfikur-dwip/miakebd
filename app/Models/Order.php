<?php

namespace App\Models;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PosPaymentMethod;
use App\Enums\Source;
use App\Support\PosTenders;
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
        'rounding',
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
        'active',
        'delivered_at',
        'review_reminder_sent_at',
        'created_by_id',
        'staff_note'
    ];

    protected $casts = [
        'id'                          => 'integer',
        'order_serial_no'             => 'string',
        'user_id'                     => 'integer',
        'outlet_id'                   => 'integer',
        'tax'                         => 'decimal:6',
        'discount'                    => 'decimal:6',
        'rounding'                    => 'decimal:6',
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
        'active'                      => 'integer',
        'delivered_at'                => 'datetime',
        'review_reminder_sent_at'     => 'datetime',
        'created_by_id'               => 'integer',
        'staff_note'                  => 'string'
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

    /** The payment cleared, or a cash-on-delivery order finished confirmation. */
    public function isConfirmedPurchase(): bool
    {
        if (in_array((int) $this->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true)) {
            return false;
        }

        if ((int) $this->payment_status === PaymentStatus::PAID) {
            return true;
        }

        if ((int) $this->active !== Ask::YES) {
            return false;
        }

        $gateway = $this->paymentMethod;

        return $gateway ? $gateway->slug === 'cashondelivery'
            : (int) $this->payment_method === \App\Enums\PaymentGateway::CASH_ON_DELIVERY;
    }

    /**
     * Typed in by staff from a chat or a call (Facebook, Messenger, WhatsApp,
     * ...) rather than placed on the website. Never reported to the ad
     * platforms: the browser that made it is the admin's own.
     */
    public function isManual(): bool
    {
        return in_array((int) $this->source, Source::MANUAL, true);
    }

    /** The staff member who typed a manual order in. */
    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id', 'id')->withTrashed();
    }

    /** The parts of a till sale paid by more than one method; empty unless isSplit(). */
    public function posPayments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PosPayment::class)->orderBy('id');
    }

    public function isSplit(): bool
    {
        return (int) $this->pos_payment_method === PosPaymentMethod::SPLIT;
    }

    /**
     * How the sale was paid, part by part: the pos_payments rows of a split
     * sale, or one part - the whole total by the order's own method - for
     * anything else. The ledger, the day's figures by method and the
     * receipts all read this, so the two shapes are never told apart
     * anywhere else. Read fresh each time: the rows can change under a
     * correction and the ledger must see what is really there.
     *
     * @return array<int, array{method:int, amount:float, note:?string}>
     */
    public function tenders(): array
    {
        if ($this->isSplit()) {
            return PosTenders::normalize($this->posPayments()->get()->map(fn(PosPayment $part) => [
                'method' => $part->method,
                'amount' => $part->amount,
                'note'   => $part->note,
            ])->all());
        }

        return [[
            'method' => (int) $this->pos_payment_method,
            'amount' => round((float) $this->total, 2),
            'note'   => $this->pos_payment_note,
        ]];
    }

    /** What was to be paid in notes: the change due is the notes handed over less this. */
    public function cashDue(): float
    {
        if ($this->isSplit()) {
            return PosTenders::cashPortion($this->tenders());
        }

        return (int) $this->pos_payment_method === PosPaymentMethod::CASH ? round((float) $this->total, 2) : 0.0;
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

    /** The order's parcel at Steadfast Courier, if it was ever sent or tried. */
    public function steadfastParcel(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SteadfastParcel::class);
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
