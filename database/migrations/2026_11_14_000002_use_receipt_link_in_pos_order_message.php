<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The till's SMS now reads like a shop's receipt and ends in the sale's
     * private receipt link (App\Support\PosReceipt):
     *
     *   Thanks for shopping at Suglow RAMC at 07:47PM on 19-09-2026.
     *   Invoice: 1909261234, TK.773, Details: https://suglow.com/r/...
     *
     * It ends with the link on purpose: an SMS app takes a full stop or a
     * comma that follows a link as part of it. It stays inside one plain
     * 160-character SMS.
     *
     * Only the wording changes. Whether the message is sent at all is the
     * switch in Settings > Notification Alert > SMS, which is left exactly as
     * the shop has it. Wording that already uses {link} is the shop's own and
     * is left alone, so running this twice changes nothing; the wording it
     * replaces is written to the log, in case it was the shop's own too.
     */
    private const LANGUAGE = 'pos_order_message';

    private const MESSAGE = 'Thanks for shopping at {shop} at {time} on {date}. Invoice: {order}, TK.{total}, Details: {link}';

    public function up(): void
    {
        if (!Schema::hasTable('notification_alerts')) {
            return;
        }

        $alert = DB::table('notification_alerts')->where('language', self::LANGUAGE)->first();

        if (!$alert || str_contains((string) $alert->sms_message, '{link}')) {
            return;
        }

        Log::info('POS Order Message: the SMS wording was replaced by the receipt-link wording. It was: ' . $alert->sms_message);

        DB::table('notification_alerts')->where('id', $alert->id)->update([
            'sms_message' => self::MESSAGE,
            'updated_at'  => now(),
        ]);
    }

    public function down(): void
    {
        // The wording is the shop's to edit; there is nothing to put back.
    }
};
