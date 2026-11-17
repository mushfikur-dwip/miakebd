<?php

namespace App\Console\Commands;

use App\Models\SteadfastFraudCheck;
use App\Models\SteadfastParcel;
use App\Services\SteadfastCourier;
use App\Support\ScheduleFallback;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * What Steadfast actually answers, for when the Online Orders list looks
 * wrong: the balance (are the keys right?), the customer record for a phone,
 * the newest parcel's status, whether the cron runs, when statuses were last
 * read and whether the webhook has a token. Prints Steadfast's own answers;
 * never the keys.
 *
 *   php artisan steadfast:check 01711111111
 */
class SteadfastCheck extends Command
{
    protected $signature = 'steadfast:check {phone? : An 11-digit customer mobile to run the customer check for}';

    protected $description = 'Show what Steadfast answers: balance, a customer record, the newest parcel status';

    public function handle(SteadfastCourier $steadfast): int
    {
        $this->line('Switched on in Settings: ' . ($steadfast->enabled() ? 'yes' : 'NO (nothing is sent or read)'));

        $balance = $steadfast->ask('get_balance');
        $this->line('');
        $this->line('Balance (are the keys right?): HTTP ' . $balance['code']);
        $this->line('  ' . $balance['body']);

        $phone = preg_replace('/[^0-9]/', '', (string) $this->argument('phone'));
        if ($phone !== '') {
            $phone = preg_match('/^8801[3-9][0-9]{8}$/', $phone) ? substr($phone, 2) : $phone;
            $score = $steadfast->ask('fraud_check/score/' . $phone);
            $this->line('');
            $this->line('Customer record ' . $phone . ' (fraud_check/score, what the list uses): HTTP ' . $score['code']);
            $this->line('  ' . $score['body']);
            $old = $steadfast->ask('fraud_check/' . $phone);
            $this->line('Customer record ' . $phone . ' (older fraud_check, for comparison only): HTTP ' . $old['code']);
            $this->line('  ' . $old['body']);
            $stored = SteadfastFraudCheck::where('phone', $phone)->first();
            $this->line('Kept by the shop: ' . ($stored ? json_encode($stored->summary()) : 'nothing yet'));
        }

        $parcel = SteadfastParcel::whereNotNull('consignment_id')->latest('id')->first();
        $this->line('');
        if ($parcel) {
            $status = $steadfast->ask('status_by_cid/' . rawurlencode((string) $parcel->consignment_id));
            $this->line('Newest parcel ' . $parcel->consignment_id . ' (status_by_cid): HTTP ' . $status['code']);
            $this->line('  ' . $status['body']);
            $this->line('Kept by the shop: ' . ($parcel->delivery_status ?: '(no status yet)')
                . ', last read ' . ($parcel->status_checked_at?->diffForHumans() ?? 'never'));
        } else {
            $this->line('No parcel has a consignment id yet.');
        }

        $beat = (int) Cache::get(ScheduleFallback::HEARTBEAT_KEY, 0);
        $this->line('');
        $this->line('Cron (schedule:run): ' . ($beat > 0 ? 'last ran ' . (time() - $beat) . ' seconds ago' : 'NOT seen - statuses are read by the website fallback instead'));
        $last = SteadfastParcel::max('status_checked_at');
        $this->line('Parcel statuses last read: ' . ($last ?? 'never'));
        $waiting = SteadfastParcel::stillMoving()->count();
        $this->line('Parcels still moving (read every 10 minutes): ' . $waiting);
        $this->line('Webhook token made: ' . ($steadfast->webhookTokenSet() ? 'yes (paste it in the Steadfast panel, Settings -> Steadfast Courier shows it)' : 'no - open Settings -> Steadfast Courier once'));

        return self::SUCCESS;
    }
}
