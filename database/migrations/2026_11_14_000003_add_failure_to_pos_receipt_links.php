<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why a receipt link's SMS never left, when the SMS company said why:
     * "1007: Balance Insufficient". The sale's page in the admin shows it
     * beside "SMS not sent", so a run of refused messages - an empty SMS
     * balance, a sender id switched off - is seen on the next sale instead
     * of when a customer asks where their message is.
     *
     * A migration of its own rather than a line in the one that creates the
     * table: a shop that already ran that one gets the column too.
     */
    public function up(): void
    {
        if (!Schema::hasTable('pos_receipt_links') || Schema::hasColumn('pos_receipt_links', 'failure')) {
            return;
        }

        Schema::table('pos_receipt_links', function (Blueprint $table) {
            $table->string('failure', 190)->nullable()->after('sent_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_receipt_links') && Schema::hasColumn('pos_receipt_links', 'failure')) {
            Schema::table('pos_receipt_links', function (Blueprint $table) {
                $table->dropColumn('failure');
            });
        }
    }
};
