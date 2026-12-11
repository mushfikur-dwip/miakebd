<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for every receipt link sent with a till sale's SMS
     * (App\Support\PosReceipt).
     *
     * The row is the history and outlives the link: `token_hash` - a keyed
     * fingerprint of the secret in the address, never the secret - is erased
     * when the link is destroyed, three days after it was made, and everything
     * else stays. No foreign key, like the other tables added beside `orders`:
     * a till sale is never deleted (PosSaleService), and a missing order only
     * means the link opens nothing.
     */
    public function up(): void
    {
        if (Schema::hasTable('pos_receipt_links')) {
            return;
        }

        Schema::create('pos_receipt_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->char('token_hash', 64)->nullable()->unique();
            // Where the SMS went, as it was sent: the customer's number can
            // be edited later, and the history should still say who got it.
            $table->string('phone', 32)->nullable();
            $table->dateTime('expires_at')->index();
            // Null until the gateway took the message.
            $table->dateTime('sent_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->dateTime('first_opened_at')->nullable();
            $table->dateTime('last_opened_at')->nullable();
            $table->dateTime('destroyed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_receipt_links');
    }
};
