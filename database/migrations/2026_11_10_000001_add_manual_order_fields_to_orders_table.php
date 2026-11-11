<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders staff type in from Facebook, Messenger, WhatsApp and the like
     * (Online Orders -> Add Order). The channel itself lives in the existing
     * orders.source; these two record who entered the order and what they
     * noted on it (an advance payment's transaction id, a delivery time).
     *
     * created_by_id is a plain indexed column, not a foreign key: a staff
     * account can be deleted while its orders stay.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'created_by_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->unsignedBigInteger('created_by_id')->nullable()->index();
                $table->text('staff_note')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'created_by_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex(['created_by_id']);
                $table->dropColumn(['created_by_id', 'staff_note']);
            });
        }
    }
};
