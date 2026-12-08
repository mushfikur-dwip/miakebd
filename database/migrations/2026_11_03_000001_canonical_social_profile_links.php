<?php

use App\Support\SocialProfiles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The live Social Media settings held a Facebook *share* link
 * (facebook.com/share/1Ng2pYXPBw/) instead of the page's address, and no
 * Instagram. A share link answers HTTP 400 to crawlers, so the Organization
 * schema's sameAs pointed Google and the AI answer engines at nothing;
 * measured 2026-11-03. Rewrites that one known link to the page it opens
 * (facebook.com/suglow01) and fills the empty Instagram field with the
 * account the page's intro names. An address the owner typed is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $changed = SocialProfiles::repair();
        } catch (\Throwable $e) {
            // A fresh install without the settings table rows: nothing to repair.
            Log::warning('Social profile repair skipped: ' . $e->getMessage());

            return;
        }

        if ($changed !== []) {
            Log::info('Social profile links repaired: ' . implode(', ', $changed));
        }
    }

    public function down(): void
    {
        // Data repair; the previous value was a dead link, nothing to restore.
    }
};
