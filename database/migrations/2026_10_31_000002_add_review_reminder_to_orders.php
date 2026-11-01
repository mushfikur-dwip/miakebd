<?php

use App\Enums\SwitchBox;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The data foundation for "review after delivery": when an order was
     * delivered is the clock every reminder and signed review link is
     * measured from, and review_reminder_sent_at is how the reminder command
     * tells an order it has already nudged apart from one it has not.
     *
     * The Notification Alert row is what puts the switch and the editable
     * message on Settings > Notification Alert. It ships with SMS and mail
     * already on - unlike most alerts here - because a reminder nobody turned
     * on is a feature that silently never runs.
     */
    public const LANGUAGE = 'review_reminder_message';

    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'delivered_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('delivered_at')->nullable()->index();
                $table->timestamp('review_reminder_sent_at')->nullable();
            });
        }

        if (!DB::table('notification_alerts')->where('language', self::LANGUAGE)->exists()) {
            $message = 'Hi {name}, how are you liking your order #{order}? Rate your products in one tap: {link}';

            DB::table('notification_alerts')->insert([
                'name'                      => 'Review Reminder Message',
                'language'                  => self::LANGUAGE,
                // No greeting: the email view already opens with "Hello {name},".
                'mail_message'              => 'How are you liking your order #{order}? Rate your products in one tap: {link}',
                'sms_message'               => $message,
                'push_notification_message' => $message,
                'mail'                      => SwitchBox::ON,
                'sms'                       => SwitchBox::ON,
                'push_notification'         => SwitchBox::OFF,
                'created_at'                => now(),
                'updated_at'                => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('notification_alerts')->where('language', self::LANGUAGE)->delete();

        if (Schema::hasColumn('orders', 'delivered_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn(['delivered_at', 'review_reminder_sent_at']);
            });
        }
    }
};
