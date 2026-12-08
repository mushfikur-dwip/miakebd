<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The hash of the one-time proof the verify step hands the verifying browser.
 * Register, login-verify and reset-password demand the proof, so a verified
 * code can no longer be used from another session. See App\Support\OtpProof.
 */
return new class extends Migration
{
    private const TABLES = ['otps', 'password_reset_tokens'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'proof')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('proof', 64)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'proof')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('proof');
                });
            }
        }
    }
};
