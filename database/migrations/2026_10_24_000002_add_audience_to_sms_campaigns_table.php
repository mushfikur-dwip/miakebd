<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which slice of the customer list a campaign went to - one of the Customer
 * Follow-up page's four groups, or everyone. Null covers every row created
 * before this column existed; SmsCampaignResource reads that as "all" so a
 * campaign that already sent does not suddenly look like it targeted nobody.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (!Schema::hasColumn('sms_campaigns', 'audience')) {
                $table->string('audience', 20)->nullable()->after('message');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sms_campaigns', function (Blueprint $table) {
            if (Schema::hasColumn('sms_campaigns', 'audience')) {
                $table->dropColumn('audience');
            }
        });
    }
};
