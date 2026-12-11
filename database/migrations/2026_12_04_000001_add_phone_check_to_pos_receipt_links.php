<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A receipt link no longer opens by itself: it asks for the last four
     * digits of the number its SMS went to (App\Support\PosReceipt::unlock).
     *
     * `wrong_tries` counts the wrong digits typed at a link - in the table,
     * not the cache, so clearing the cache on a deploy gives a guesser no
     * fresh tries - and `locked_at` is when the fifth one closed it for good.
     * The sale's page in the admin shows both.
     *
     * Each column is added only if missing, so running it twice changes
     * nothing.
     */
    public function up(): void
    {
        if (!Schema::hasTable('pos_receipt_links')) {
            return;
        }

        if (!Schema::hasColumn('pos_receipt_links', 'wrong_tries')) {
            Schema::table('pos_receipt_links', function (Blueprint $table) {
                $table->unsignedTinyInteger('wrong_tries')->default(0)->after('open_count');
            });
        }

        if (!Schema::hasColumn('pos_receipt_links', 'locked_at')) {
            Schema::table('pos_receipt_links', function (Blueprint $table) {
                $table->timestamp('locked_at')->nullable()->after('wrong_tries');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('pos_receipt_links')) {
            return;
        }

        foreach (['locked_at', 'wrong_tries'] as $column) {
            if (Schema::hasColumn('pos_receipt_links', $column)) {
                Schema::table('pos_receipt_links', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
