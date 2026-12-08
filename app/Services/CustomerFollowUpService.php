<?php

namespace App\Services;

use App\Enums\FollowUpGroup;
use App\Enums\FollowUpSort;
use App\Enums\Role as EnumRole;
use App\Enums\SmsRecipientStatus;
use App\Enums\Status;
use App\Models\CustomerFollowUpNote;
use App\Models\Order;
use App\Models\SmsCampaignRecipient;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Customer Follow-up page's query: who has stopped buying, and who buys
 * regularly. Built from one left-joined purchase aggregate so the four
 * group tabs, the summary counts and the search box can never disagree
 * about the numbers.
 *
 * The unit is a person, not a user row. Guest checkout creates a new
 * is_guest user for every order it takes (GuestController: reusing a row
 * keyed on the phone would hand that account to anyone who types the
 * number), and rows merge only when the shopper claims the account by OTP -
 * so one shopper often owns several rows with the same phone. Counted per
 * row, someone who bought two days ago on their newest row still sat in
 * every lapsed list through an older one (and was sent the paid "we miss
 * you" SMS), could appear twice in one tab, and had their notes and last SMS
 * split between rows.
 *
 * A person is every in-scope row with the same (COALESCE(country_code, ''),
 * phone), matched exactly; a row with no phone is a person on its own. The
 * person is listed on, and identified by, their newest in-scope row (highest
 * id - usually the one with the current name): the representative. Only
 * representatives are listed, counted, exported and texted, and purchases,
 * notes and SMS on any of the person's rows count for them. A legacy
 * "017..." vs "17..." spelling of one number stays two people - no
 * normalisation in SQL (SmsCampaignService still dedupes those by digits).
 *
 * "What counts as a purchase" is deliberately kept out of this class -
 * Order::scopePurchase() owns that rule, and the aggregate subquery is built
 * from it (via toBase()) instead of repeating the conditions here.
 */
class CustomerFollowUpService
{
    /** "Regular" and the recent-purchase count both look back this far. */
    private const REGULAR_WINDOW_DAYS = 30;

    /** The seeded account that takes unnamed POS sales - never a follow-up target. */
    private const WALKING_CUSTOMER_USERNAME = 'default-customer';

    /**
     * The country-code half of the person key: a missing code (NULL) and an
     * empty one are the same "no code", and NULL would never compare equal.
     */
    private const COUNTRY_CODE_KEY = "COALESCE(users.country_code, '')";

    /** Midnight, $days back, in the shop's timezone - a lapsed_N cut-off or the regular window. */
    public static function cutoff(int $days): Carbon
    {
        return now()->startOfDay()->subDays($days);
    }

    /**
     * Whole days between $date's midnight and today's midnight - the page's
     * "days since" column. Null in (never bought) gives null out, so both
     * callers can tell "no purchase" apart from "purchased today" (0).
     */
    public static function daysSince(?string $date): ?int
    {
        if ($date === null) {
            return null;
        }

        return (int) Carbon::parse($date)->startOfDay()->diffInDays(now()->startOfDay());
    }

    /**
     * Who is eligible for any group: customers, active, minus the Walking
     * Customer. Guests (POS-saved and guest checkout) are included. Every
     * person query below starts here, so a row outside this scope can never
     * lend a purchase, a note or a phone match to someone on the page.
     */
    private function scopedUsers(): Builder
    {
        return User::query()
            ->role(EnumRole::CUSTOMER)
            ->where('users.status', Status::ACTIVE)
            ->where('users.username', '!=', self::WALKING_CUSTOMER_USERNAME);
    }

    /**
     * One row per phone-holding person: the person key (cc, phone) and
     * canonical_id, the id of their newest in-scope row. Grouped once over
     * the users table rather than looked up row by row - users.phone has no
     * index.
     *
     * The key is computed in a derived table and grouped there as plain
     * columns, not as GROUP BY COALESCE(...): ONLY_FULL_GROUP_BY (Laravel's
     * strict mode) judges a selected expression against a grouped one
     * differently across MySQL and MariaDB versions; plain columns pass
     * everywhere, sqlite included.
     */
    private function personKeys(): QueryBuilder
    {
        $keyed = $this->scopedUsers()->toBase()
            ->whereNotNull('users.phone')
            ->where('users.phone', '!=', '')
            ->selectRaw(self::COUNTRY_CODE_KEY . ' as cc, users.phone as phone, users.id as id');

        return DB::query()
            ->fromSub($keyed, 'k')
            ->select('k.cc', 'k.phone')
            ->selectRaw('MAX(k.id) as canonical_id')
            ->groupBy('k.cc', 'k.phone');
    }

    /**
     * Left-joins personKeys() as `pk` onto a users query. A row without a
     * phone finds no pk row (personKeys() leaves them out), so its
     * pk.canonical_id is null: it is its own person.
     */
    private function joinPersonKeys(Builder|QueryBuilder $query): Builder|QueryBuilder
    {
        return $query->leftJoinSub($this->personKeys(), 'pk', function ($join) {
            $join->on('pk.phone', '=', 'users.phone')
                ->on('pk.cc', '=', DB::raw(self::COUNTRY_CODE_KEY));
        });
    }

    /**
     * Every in-scope row and the person it belongs to: user_id is the row,
     * canonical_id the person's representative (the row itself when it has
     * no phone). Joins purchases to people, and the page's rows to the
     * notes and SMS left on any of their people's rows.
     */
    private function personMap(): QueryBuilder
    {
        return $this->joinPersonKeys($this->scopedUsers()->toBase())
            ->selectRaw('users.id as user_id, COALESCE(pk.canonical_id, users.id) as canonical_id');
    }

    /**
     * One row per person who ever purchased, keyed by canonical_id: last
     * purchase date, how many, how much, and how many of those fell inside
     * the 30-day regular window - summed over every one of the person's
     * rows. Reuses Order::scopePurchase() so the purchase rule is written once.
     */
    private function purchaseAggregate(Carbon $recentCutoff): QueryBuilder
    {
        return Order::purchase()->toBase()
            ->joinSub($this->personMap(), 'm', 'm.user_id', '=', 'orders.user_id')
            ->selectRaw(
                'm.canonical_id, '
                . 'MAX(orders.order_datetime) as last_purchase_at, '
                . 'COUNT(*) as purchase_count, '
                . 'SUM(orders.total) as purchase_total, '
                . 'SUM(CASE WHEN orders.order_datetime >= ? THEN 1 ELSE 0 END) as recent_count',
                [$recentCutoff->format('Y-m-d H:i:s')]
            )
            ->groupBy('m.canonical_id');
    }

    /**
     * One row per person - their representative - left-joined to the
     * person's purchase aggregate (null columns: never bought). Every group,
     * count and export starts from this, so none of them can list a person
     * twice or judge them by one row's purchases.
     */
    private function people(): Builder
    {
        return $this->joinPersonKeys($this->scopedUsers())
            ->where(function ($q) {
                $q->whereNull('pk.canonical_id')
                    ->orWhereColumn('pk.canonical_id', 'users.id');
            })
            ->leftJoinSub(
                $this->purchaseAggregate(self::cutoff(self::REGULAR_WINDOW_DAYS)),
                'p',
                'p.canonical_id',
                '=',
                'users.id'
            )
            ->select('users.*', 'p.last_purchase_at', 'p.purchase_count', 'p.purchase_total', 'p.recent_count');
    }

    /**
     * People (representative rows with their person-wide aggregate),
     * filtered and sorted for $group. list()/all()/customerIds() each finish
     * this off differently (paginate, get, or reduce to an id list).
     *
     * The lapsed groups are buckets (FollowUpGroup::BOUNDS): a person is in
     * exactly one of them, so the three call lists never repeat a number.
     * $sort is one of FollowUpSort, or null for the group's own order.
     *
     * Every sort ends on users.id: ties on the date (POS sales in the same
     * second) would otherwise let the database order them differently per
     * page, repeating or skipping a row between pages.
     */
    public function query(string $group, ?string $search = null, ?string $sort = null): Builder
    {
        $query = $this->people();

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhereRaw('CONCAT(users.country_code, users.phone) LIKE ?', ["%{$search}%"]);
            });
        }

        if (array_key_exists($group, FollowUpGroup::BOUNDS)) {
            [$newest, $oldest] = FollowUpGroup::BOUNDS[$group];

            $query
                ->whereNotNull('p.last_purchase_at')
                ->where('p.last_purchase_at', '<', self::cutoff($newest)->format('Y-m-d H:i:s'));

            if ($oldest !== null) {
                $query->where('p.last_purchase_at', '>=', self::cutoff($oldest)->format('Y-m-d H:i:s'));
            }

            return $this->sorted($query, $sort ?? FollowUpSort::GAP);
        }

        if ($group === FollowUpGroup::REGULAR) {
            $query->where('p.recent_count', '>=', 2);

            // Regular's own order is "most active lately": by purchases inside
            // the 30-day window, newest purchase first among equals.
            if ($sort === null) {
                return $query
                    ->orderBy('p.recent_count', 'desc')
                    ->orderBy('p.last_purchase_at', 'desc')
                    ->orderBy('users.id');
            }

            return $this->sorted($query, $sort);
        }

        throw new \InvalidArgumentException("Unknown follow-up group: {$group}");
    }

    /** The owner's sort choices (FollowUpSort); unknown values are refused by the request. */
    private function sorted(Builder $query, string $sort): Builder
    {
        switch ($sort) {
            case FollowUpSort::SPENT:
                $query->orderBy('p.purchase_total', 'desc');
                break;
            case FollowUpSort::PURCHASES:
                $query->orderBy('p.purchase_count', 'desc');
                break;
            case FollowUpSort::GAP:
                $query->orderBy('p.last_purchase_at', 'asc');
                break;
            default:
                throw new \InvalidArgumentException("Unknown follow-up sort: {$sort}");
        }

        return $query->orderBy('users.id');
    }

    /** One page of $group, with each row's last note and last SMS attached. */
    public function list(string $group, ?string $search, int $perPage, ?string $sort = null)
    {
        $paginator = $this->query($group, $search, $sort)->paginate($perPage);

        $this->withLastContact($paginator->getCollection());

        return $paginator;
    }

    /** Every row of $group, decorated - for the Excel export, which has no pagination. */
    public function all(string $group, ?string $search, ?string $sort = null): Collection
    {
        $users = $this->query($group, $search, $sort)->get();

        $this->withLastContact($users);

        return $users;
    }

    /** Counts of people for the four tabs, plus how many have never bought on any of their rows. */
    public function summary(): array
    {
        $counts = [];

        foreach (FollowUpGroup::ALL as $group) {
            // reorder(): the group's sort order has no bearing on a count and
            // an ORDER BY over a joined column some drivers dislike on a plain
            // aggregate query - simplest to drop it before counting.
            $counts[$group] = $this->query($group)->reorder()->count();
        }

        $counts['never_bought'] = $this->people()
            ->whereNull('p.canonical_id')
            ->count();

        return $counts;
    }

    /**
     * Representative users.id for $group, for an SMS audience's whereIn() -
     * see SmsCampaignService. One id per person, so the paid text goes to
     * the person once and only when the person (not one stale row) is in
     * the group.
     */
    public function customerIds(string $group): QueryBuilder
    {
        return $this->query($group)->toBase()->reorder()->select('users.id');
    }

    /**
     * Decorates each listed person with last_note (the latest
     * CustomerFollowUpNote on any of the person's rows, author eager-loaded)
     * and last_sms_at: when the most recent SENT campaign SMS to any of the
     * person's rows went out, or null.
     *
     * Spans the rows because notes and campaigns land on whichever row was
     * current at the time - an "all customers" campaign even keeps the
     * person's OLDEST row (lowest id), while the page lists the newest.
     * $users are representatives, as query() returns them; any other row
     * just gets its own history.
     */
    public function withLastContact(Collection $users): void
    {
        $ids = $users->pluck('id')->all();

        // row id => the listed person it belongs to, for every in-scope row
        // of the page's people. One query for the whole page.
        $personOf = [];

        if (!empty($ids)) {
            $rows = DB::query()
                ->fromSub($this->personMap(), 'm')
                ->whereIn('m.canonical_id', $ids)
                ->pluck('m.canonical_id', 'm.user_id');

            foreach ($rows as $rowId => $personId) {
                $personOf[(int) $rowId] = (int) $personId;
            }
        }

        foreach ($ids as $id) {
            $personOf[(int) $id] ??= (int) $id;
        }

        $rowIds = array_keys($personOf);

        // updated_at, not created_at: a recipient row is created when the
        // campaign freezes its list, possibly days before the batch that
        // actually texts it marks it SENT.
        $lastSms = [];

        if (!empty($rowIds)) {
            $sent = SmsCampaignRecipient::query()
                ->whereIn('user_id', $rowIds)
                ->where('status', SmsRecipientStatus::SENT)
                ->selectRaw('user_id, MAX(updated_at) as last_sms_at')
                ->groupBy('user_id')
                ->pluck('last_sms_at', 'user_id');

            foreach ($sent as $rowId => $sentAt) {
                $person           = $personOf[(int) $rowId];
                $lastSms[$person] = isset($lastSms[$person]) ? max($lastSms[$person], $sentAt) : $sentAt;
            }
        }

        // Newest first over all the people's rows, then keep only the first
        // (= latest) note per person - one query for the whole page rather
        // than one per row.
        $lastNotes = empty($rowIds)
            ? collect()
            : CustomerFollowUpNote::whereIn('user_id', $rowIds)
                ->with('author')
                ->orderBy('id', 'desc')
                ->get()
                ->unique(fn ($note) => $personOf[(int) $note->user_id])
                ->keyBy(fn ($note) => $personOf[(int) $note->user_id]);

        foreach ($users as $user) {
            $user->last_note   = $lastNotes[$user->id] ?? null;
            $user->last_sms_at = $lastSms[$user->id] ?? null;
        }
    }

    /**
     * Every note left for $customer's person, newest first - the page's
     * note history panel. Matches the same person key as people(): every
     * in-scope row with the customer's (country code, phone), plus the
     * customer's own row, whatever its scope or phone.
     */
    public function notes(User $customer): Collection
    {
        $rowIds = [$customer->id];

        if ($customer->phone !== null && $customer->phone !== '') {
            $rowIds = $this->scopedUsers()
                ->whereRaw(self::COUNTRY_CODE_KEY . ' = ?', [(string) $customer->country_code])
                ->where('users.phone', $customer->phone)
                ->pluck('users.id')
                ->push($customer->id)
                ->unique()
                ->values()
                ->all();
        }

        return CustomerFollowUpNote::whereIn('user_id', $rowIds)
            ->with('author')
            ->orderBy('id', 'desc')
            ->get();
    }

    /**
     * Logs one note against $customer, attributed to the staff member who
     * wrote it. Stored on the row the page shows (the person's
     * representative); notes() and withLastContact() read it back across all
     * of the person's rows.
     */
    public function addNote(User $customer, User $author, int $channel, string $note): CustomerFollowUpNote
    {
        return CustomerFollowUpNote::create([
            'user_id'   => $customer->id,
            'author_id' => $author->id,
            'channel'   => $channel,
            'note'      => $note,
        ]);
    }
}
