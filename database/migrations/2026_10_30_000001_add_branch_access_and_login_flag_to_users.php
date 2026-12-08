<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Branch-scoped staff.
     *
     * `outlet_user` names the branches an employee may work in. No rows means
     * every branch, which leaves the owner and every employee set up before
     * this exactly as they were. With rows, the POS, the cash page and the
     * stock, order and report screens answer only for those branches, and
     * EnsureBranchAccess refuses a request that names any other (see
     * App\Support\BranchAccess).
     *
     * `users.can_login` marks an employee who exists only to be credited with
     * till sales ("Sale By") and counts: 0 refuses every sign-in.
     *
     * Each step checks for itself, so a half-applied run can simply be run
     * again (MySQL does not roll DDL back).
     */
    public function up(): void
    {
        if (!Schema::hasTable('outlet_user')) {
            Schema::create('outlet_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['user_id', 'outlet_id']);
            });
        }

        if (!Schema::hasColumn('users', 'can_login')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_login')->default(true)->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'can_login')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_login');
            });
        }

        Schema::dropIfExists('outlet_user');
    }
};
