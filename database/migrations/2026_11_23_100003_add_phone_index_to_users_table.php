<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.phone has no index. Every CheckoutLead capture after the first, every
 * admin Incomplete Orders list/summary request and every checkout-leads:notify
 * run (all through CheckoutLead::purchasesOnForms()) scan the whole users
 * table to match a phone number - and the guest checkout flow adds a new
 * user row on every order, so that table only grows.
 *
 * Schema::hasIndex() exists on this Laravel version (vendor/laravel/framework
 * is ^12.0 - see composer.json), so it is used directly; the try/catch below
 * is only a safety net for a future downgrade that loses the method, falling
 * back to the same Schema::getIndexes() scan the stocks-table migration uses
 * (that one is also MySQL/SQLite-portable, unlike a raw SHOW INDEX).
 */
return new class extends Migration
{
    private const INDEX = 'users_phone_index';

    public function up(): void
    {
        if ($this->hasPhoneIndex()) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->index('phone', self::INDEX);
        });
    }

    public function down(): void
    {
        if (!$this->hasPhoneIndex()) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }

    private function hasPhoneIndex(): bool
    {
        try {
            return Schema::hasIndex('users', ['phone']);
        } catch (\Throwable $e) {
            return collect(Schema::getIndexes('users'))->contains(fn ($idx) => $idx['columns'] === ['phone']);
        }
    }
};
