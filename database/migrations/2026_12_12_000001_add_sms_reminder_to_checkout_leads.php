<?php

use App\Enums\SwitchBox;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The "your order is waiting" text a shopper gets about five minutes after
 * leaving checkout unfinished (App\Services\CheckoutLeadReminder).
 *
 * On the lead: `sms_sent_at` is the one attempt a lead ever gets (stamped
 * before the message is handed to the SMS company, so two runs can never
 * text the same shopper twice); `sms_failure` is why that attempt did not go
 * out, when it did not; `sms_code` is the short code in the message's link
 * (it opens a list of products and nothing personal); `sms_clicked_at` is
 * the first time that link was opened.
 *
 * The Notification Alert row is what puts the switch and the editable text
 * on Settings > Notification Alert. It ships switched ON: the owner asked
 * for the reminder to go out on its own, and one nobody turned on is a
 * feature that silently never runs. Mail and push stay off - only the SMS
 * column of this row is ever read.
 */
return new class extends Migration
{
    public const LANGUAGE = 'incomplete_order_reminder_message';

    public const MESSAGE = 'Suglow: Your order is waiting! Complete it in one tap: {link}';

    public function up(): void
    {
        if (Schema::hasTable('checkout_leads')) {
            Schema::table('checkout_leads', function (Blueprint $table) {
                if (!Schema::hasColumn('checkout_leads', 'sms_code')) {
                    $table->string('sms_code', 16)->nullable()->unique();
                }
                if (!Schema::hasColumn('checkout_leads', 'sms_sent_at')) {
                    $table->dateTime('sms_sent_at')->nullable()->index();
                }
                if (!Schema::hasColumn('checkout_leads', 'sms_failure')) {
                    $table->string('sms_failure', 190)->nullable();
                }
                if (!Schema::hasColumn('checkout_leads', 'sms_clicked_at')) {
                    $table->dateTime('sms_clicked_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('notification_alerts')
            && !DB::table('notification_alerts')->where('language', self::LANGUAGE)->exists()) {
            DB::table('notification_alerts')->insert([
                'name'                      => 'Incomplete Order Reminder',
                'language'                  => self::LANGUAGE,
                'mail_message'              => self::MESSAGE,
                'sms_message'               => self::MESSAGE,
                'push_notification_message' => self::MESSAGE,
                'mail'                      => SwitchBox::OFF,
                'sms'                       => SwitchBox::ON,
                'push_notification'         => SwitchBox::OFF,
                'created_at'                => now(),
                'updated_at'                => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_alerts')) {
            DB::table('notification_alerts')->where('language', self::LANGUAGE)->delete();
        }

        if (Schema::hasTable('checkout_leads')) {
            Schema::table('checkout_leads', function (Blueprint $table) {
                if (Schema::hasColumn('checkout_leads', 'sms_code')) {
                    $table->dropUnique(['sms_code']);
                }
                if (Schema::hasColumn('checkout_leads', 'sms_sent_at')) {
                    $table->dropIndex(['sms_sent_at']);
                }
            });

            Schema::table('checkout_leads', function (Blueprint $table) {
                foreach (['sms_code', 'sms_sent_at', 'sms_failure', 'sms_clicked_at'] as $column) {
                    if (Schema::hasColumn('checkout_leads', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
