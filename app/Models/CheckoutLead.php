<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A shopper's checkout saved mid-way - staff call these "incomplete orders".
 * One row per browser attempt (see the migration for the shape); this class
 * only carries the plumbing other tasks build on: the step/status constants,
 * the ordered/open/closed scopes, and "did this number go on to buy
 * something?" (refreshOrdered()). Capture and admin endpoints live elsewhere.
 */
class CheckoutLead extends Model
{
    protected $table = 'checkout_leads';

    public const STEP_TYPING  = 1;
    public const STEP_ADDRESS = 2;
    public const STEP_PAYMENT = 3;
    public const STEP_CONFIRM = 4;

    public const STATUS_NEW            = 1;
    public const STATUS_NO_ANSWER      = 2;
    public const STATUS_CALL_BACK      = 3;
    public const STATUS_NOT_INTERESTED = 4;

    /** How many not-yet-ordered leads one refreshOrdered() query batch covers. */
    private const REFRESH_CHUNK = 500;

    /** A lead is only ever refreshed by default while this recent. */
    private const REFRESH_WINDOW_DAYS = 90;

    /** The forms a legacy user row's country_code carries for "on the number". */
    private const COUNTRY_CODES = ['+880', '880', ''];

    protected $fillable = [
        'token',
        'user_id',
        'name',
        'phone',
        'country_code',
        'state',
        'city',
        'address',
        'items',
        'total',
        'step',
        'status',
        'note',
        'handled_by',
        'notified_at',
        'ordered_order_id',
        'ordered_at',
        'last_seen_at',
        'sms_code',
        'sms_sent_at',
        'sms_failure',
        'sms_clicked_at',
    ];

    protected $casts = [
        'items'          => 'array',
        'total'          => 'decimal:2',
        'last_seen_at'   => 'datetime',
        'notified_at'    => 'datetime',
        'ordered_at'     => 'datetime',
        'sms_sent_at'    => 'datetime',
        'sms_clicked_at' => 'datetime',
    ];

    public function orderedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'ordered_order_id');
    }

    /** The staff member who last set status/note. */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** The signed-in session (if any) this attempt was captured under - null for a guest browser. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOrdered($query)
    {
        return $query->whereNotNull('ordered_order_id');
    }

    public function scopeNotOrdered($query)
    {
        return $query->whereNull('ordered_order_id');
    }

    /** Still worth calling: not yet ordered, and staff haven't closed it out. */
    public function scopeOpen($query)
    {
        return $query->notOrdered()->where('status', '!=', self::STATUS_NOT_INTERESTED);
    }

    /** Not-yet-ordered leads staff marked Not interested - the other not-ordered tab. */
    public function scopeClosed($query)
    {
        return $query->notOrdered()->where('status', self::STATUS_NOT_INTERESTED);
    }

    /**
     * Leads whose reminder SMS went out (App\Services\CheckoutLeadReminder):
     * attempted, and not refused. `sms_sent_at` alone only says a run tried.
     */
    public function scopeTexted($query)
    {
        return $query->whereNotNull('sms_sent_at')->whereNull('sms_failure');
    }

    /** Instance-level mirror of scopeOpen(), for code (e.g. CheckoutLeadCapture) deciding about one already-loaded row. */
    public function isOpen(): bool
    {
        return $this->ordered_order_id === null && (int) $this->status !== self::STATUS_NOT_INTERESTED;
    }

    /**
     * The shapes a legacy `users.phone` row might carry for this local number
     * (mirrors App\Services\ManualOrderService::customersOn(), minus its
     * Customer-role filter - any user row on the number counts here).
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    public static function phoneForms(string $local): array
    {
        return [$local, '0' . $local, '880' . $local, '+880' . $local];
    }

    /**
     * Turns whatever shape a phone number was typed or stored in into the
     * bare local digits `1XXXXXXXXX`, or null when it's not a real Bangladeshi
     * mobile number. Bangla digits are already converted to Latin ones by the
     * caller (the storefront does this client-side); this only strips
     * formatting and the country/trunk prefix.
     */
    public static function localPhone(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^1[3-9]\d{8}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Stamps `ordered_order_id`/`ordered_at` on leads whose number has since
     * placed a qualifying order (Order::purchase()), and never touches a lead
     * that already carries one - once Ordered, a lead stays Ordered.
     *
     * With no argument it looks at every not-yet-ordered lead seen in the
     * last 90 days; given a set of leads (e.g. the one row a capture just
     * touched), it looks only at those, skipping any already ordered. Either
     * way the number is matched in one indexed `whereIn('users.phone', ...)`
     * query per 500 leads, and each lead gets the earliest purchase on its
     * number at or after its own created_at - so a late cash confirmation or
     * a staff-typed Add Order is picked up without any hook into order code.
     *
     * @param iterable<CheckoutLead>|null $leads
     * @return int how many leads were stamped
     */
    public static function refreshOrdered(?iterable $leads = null): int
    {
        $candidates = $leads === null
            ? static::query()->notOrdered()->where('last_seen_at', '>=', now()->subDays(self::REFRESH_WINDOW_DAYS))->get()
            : collect($leads)->filter(fn (self $lead) => blank($lead->ordered_order_id))->values();

        $stamped = 0;

        foreach ($candidates->chunk(self::REFRESH_CHUNK) as $chunk) {
            $stamped += self::stampChunk($chunk);
        }

        return $stamped;
    }

    /** One refreshOrdered() batch: one purchases query, then one earliest match per lead in PHP. */
    private static function stampChunk(Collection $leads): int
    {
        if ($leads->isEmpty()) {
            return 0;
        }

        // array_unique(), not Collection::unique(): the default loose Collection
        // comparison treats numeric-looking strings as numbers, so a leading
        // zero or '+' is dropped and '01712345678' collapses into '1712345678'.
        $forms = array_values(array_unique(
            $leads->flatMap(fn (self $lead) => self::phoneForms((string) $lead->phone))->all()
        ));

        /** @var Carbon $earliestCreatedAt the oldest created_at among this batch's leads */
        $earliestCreatedAt = $leads->pluck('created_at')->sort()->first();

        $purchases = self::purchasesOnForms($forms)
            ->where('orders.created_at', '>=', $earliestCreatedAt)
            ->get(['orders.id as order_id', 'orders.created_at as order_created_at', 'matched_users.phone as user_phone']);

        $stamped = 0;

        foreach ($leads as $lead) {
            $leadForms = self::phoneForms((string) $lead->phone);

            $match = $purchases->first(fn ($row) => in_array($row->user_phone, $leadForms, true)
                && Carbon::parse($row->order_created_at)->gte($lead->created_at));

            if ($match === null) {
                continue;
            }

            $lead->forceFill([
                'ordered_order_id' => (int) $match->order_id,
                'ordered_at'       => Carbon::parse($match->order_created_at),
            ])->save();

            $stamped++;
        }

        return $stamped;
    }

    /**
     * The earliest qualifying purchase (Order::purchase()) on this local
     * number at or after $since - the same "on the number" rule stampChunk()
     * uses, but for one number and one caller-given cutoff rather than a
     * lead's own created_at. Used by the backfill command to decide whether a
     * guest who never opened a CheckoutLead row already bought something
     * after they were seen, so it is not duplicated there.
     */
    public static function earliestPurchaseSince(string $localPhone, Carbon $since): ?Order
    {
        return self::purchasesOnForms(self::phoneForms($localPhone))
            ->where('orders.created_at', '>=', $since)
            ->select('orders.*')
            ->first();
    }

    /**
     * Order::purchase() rows belonging to any user on one of these phone
     * forms, oldest first - the "on the number" matching query shared by
     * refreshOrdered() (many leads/forms, one batch) and
     * earliestPurchaseSince() (one number, one cutoff). Callers add their own
     * date filter, column selection and limit/first.
     *
     * @param string[] $forms
     */
    private static function purchasesOnForms(array $forms)
    {
        // Joined as a derived table of just (id, phone), not the users table
        // itself: users also has a `status` column, and Order::purchase()
        // reads an unqualified `status` - a plain join would make that
        // ambiguous to the query engine.
        $matchingUsers = User::query()
            ->select(['id', 'phone'])
            ->whereIn('phone', $forms)
            ->where(fn ($query) => $query->whereIn('country_code', self::COUNTRY_CODES)->orWhereNull('country_code'));

        return Order::query()->purchase()
            ->joinSub($matchingUsers, 'matched_users', 'matched_users.id', '=', 'orders.user_id')
            ->orderBy('orders.created_at')
            ->orderBy('orders.id');
    }
}
