<?php

use App\Support\TrustPages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * About us, Legal and Support were live and empty (2026-11-03): the pages
 * answer engines read to judge whether a shop is real said nothing. Writes
 * TrustPages' content into each of those pages whose body is blank; a page
 * the owner has written in Admin -> Pages is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $written = TrustPages::fillBlank();
        } catch (\Throwable $e) {
            // A fresh install without the pages yet: nothing to fill.
            Log::warning('Trust pages not filled: ' . $e->getMessage());

            return;
        }

        if ($written !== []) {
            Log::info('Trust pages written: ' . implode(', ', $written));
        }
    }

    public function down(): void
    {
        // Content the owner can edit or clear in Admin -> Pages; nothing to undo.
    }
};
