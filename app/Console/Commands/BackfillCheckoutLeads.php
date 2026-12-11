<?php

namespace App\Console\Commands;

use App\Enums\Ask;
use App\Models\Address;
use App\Models\CheckoutLead;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * One-time (run once at deploy) catch-up: guests who pressed Continue to
 * payment before this feature existed, and never ordered, get a CheckoutLead
 * row too - so the Incomplete Orders page is not empty on day one and staff
 * can still call them back. See the design doc's "Housekeeping" section.
 *
 * A guest counts once per phone number, newest guest row first: if the same
 * number signed up more than once in the window, only the newest row is
 * looked at, and if THAT one already ordered the number is skipped entirely
 * rather than falling back to an older, order-free row on the same number.
 */
class BackfillCheckoutLeads extends Command
{
    protected $signature = 'checkout-leads:backfill {--days=30 : How many days back to look for guest signups}';

    protected $description = 'Add a step-2 checkout lead for recent guests who pressed Continue but never ordered';

    public function handle(): int
    {
        $days  = max(1, (int) $this->option('days'));
        $added = 0;

        try {
            $added = $this->backfill($days);
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a DB exception's message can
            // carry a bound value (a phone number) straight into the log.
            Log::error('checkout-leads:backfill failed (' . $exception::class . ')');
        }

        $this->info('Added ' . $added . ' backfilled checkout-lead rows.');

        return self::SUCCESS;
    }

    private function backfill(int $days): int
    {
        $since = now()->subDays($days);

        $guests = User::query()
            ->where('is_guest', Ask::YES)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $seenPhones = [];
        $added      = 0;

        foreach ($guests as $guest) {
            $phone = CheckoutLead::localPhone($guest->phone);

            if ($phone === null || array_key_exists($phone, $seenPhones)) {
                continue;
            }

            // Marked seen now, before any of the skip checks below: once the
            // newest row on a number has been looked at, an older row on the
            // same number must never be considered instead.
            $seenPhones[$phone] = true;

            if ($this->addLead($guest, $phone)) {
                $added++;
            }
        }

        return $added;
    }

    private function addLead(User $guest, string $phone): bool
    {
        // Already has at least one CheckoutLead row (open, closed or
        // ordered, from any source) - nothing to backfill, and re-running
        // this command must not add a second one.
        if (CheckoutLead::query()->where('phone', $phone)->exists()) {
            return false;
        }

        $address = Address::query()->where('user_id', $guest->id)->latest('id')->first();

        if ($address === null) {
            return false;
        }

        if (CheckoutLead::earliestPurchaseSince($phone, $guest->created_at) !== null) {
            return false;
        }

        $lead = CheckoutLead::create([
            'token'        => null,
            'user_id'      => $guest->id,
            'name'         => filled($guest->name) ? $guest->name : $address->full_name,
            'phone'        => $phone,
            'country_code' => '+880',
            'state'        => $address->state,
            'city'         => $address->city,
            'address'      => $address->address,
            'items'        => [],
            'total'        => null,
            'step'         => CheckoutLead::STEP_ADDRESS,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => $guest->created_at,
            'notified_at'  => now(),
        ]);

        // created_at is not mass-assignable (and Eloquent would otherwise
        // stamp "now" on create()); set to the guest's own signup time so
        // the lead reads as old as the attempt actually was.
        CheckoutLead::query()->where('id', $lead->id)->update(['created_at' => $guest->created_at]);

        return true;
    }
}
