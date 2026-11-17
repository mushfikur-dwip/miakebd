<?php

namespace App\Console\Commands;

use App\Models\SteadfastParcel;
use App\Services\SteadfastCourier;
use Illuminate\Console\Command;

/**
 * Asks Steadfast where each booked parcel is now, for the Online Orders
 * list. Runs every 10 minutes (routes/console.php, and ScheduleFallback when
 * the cron is down); Steadfast's webhook, when set up, tells the shop sooner.
 *
 * Only parcels that can still move: booked, not yet delivered, partly
 * delivered or cancelled at Steadfast, sent in the last 45 days, and not
 * asked about (or told about) in the last 8 minutes. The oldest-asked go
 * first, at most --limit a run.
 */
class SyncSteadfastStatus extends Command
{
    protected $signature = 'steadfast:sync-status {--limit=150 : Most parcels asked about in one run}';

    protected $description = 'Read the current Steadfast status of booked parcels that have not settled yet';

    public function handle(SteadfastCourier $steadfast): int
    {
        if (!$steadfast->enabled()) {
            $this->line('Steadfast is switched off; nothing asked.');

            return self::SUCCESS;
        }

        $parcels = SteadfastParcel::with('order:id,order_serial_no')
            ->stillMoving()
            ->where(fn($recent) => $recent
                ->where('sent_at', '>=', now()->subDays(45))
                ->orWhere(fn($unknown) => $unknown->whereNull('sent_at')->where('created_at', '>=', now()->subDays(45))))
            ->notCheckedFor(8)
            ->orderByRaw('CASE WHEN status_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('status_checked_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $moved = 0;
        foreach ($parcels as $parcel) {
            $before = $parcel->delivery_status;
            $steadfast->refreshParcel($parcel);
            if ($parcel->delivery_status !== $before) {
                $moved++;
            }
        }

        $this->info('Asked about ' . $parcels->count() . ' parcels; ' . $moved . ' changed.');

        return self::SUCCESS;
    }
}
