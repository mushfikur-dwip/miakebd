<?php

use App\Enums\Ask;
use App\Enums\PaymentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (['meta_events', 'tiktok_events'] as $table) {
            DB::table($table)->where('event_name', 'Purchase')->where('ready', true)->whereNull('sent_at')
                ->whereExists(fn ($orders) => $orders->selectRaw('1')->from('orders')
                    ->whereRaw('orders.id = SUBSTR(event_id, 7)')
                    ->where('orders.active', Ask::NO)->where('orders.payment_status', PaymentStatus::UNPAID))
                ->update(['ready' => false]);
        }
    }

    public function down(): void
    {
        // A draft may have settled since this ran.
    }
};
