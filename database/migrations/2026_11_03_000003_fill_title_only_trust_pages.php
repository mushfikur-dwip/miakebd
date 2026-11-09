<?php

use App\Support\TrustPages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Second pass over About us, Legal and Support. The first pass
 * (2026_11_03_000002) ran on the live site and filled nothing: each page's
 * body was not empty but held only its own title typed into the editor
 * ("About us" as a centred heading, "<p>Legal</p>", "<p>Support</p>").
 * TrustPages now treats a title-only body as blank; this pass writes the
 * content into those pages. A page with any other words is still left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $written = TrustPages::fillBlank();
        } catch (\Throwable $e) {
            Log::warning('Trust pages not filled (second pass): ' . $e->getMessage());

            return;
        }

        if ($written !== []) {
            Log::info('Trust pages written (second pass): ' . implode(', ', $written));
        }
    }

    public function down(): void
    {
        // Content the owner can edit or clear in Admin -> Pages; nothing to undo.
    }
};
