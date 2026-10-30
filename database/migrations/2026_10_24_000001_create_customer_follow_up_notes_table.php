<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff notes left on the Customer Follow-up page - one row per call/message logged against a customer. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customer_follow_up_notes')) {
            Schema::create('customer_follow_up_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                // nullOnDelete, not cascade: the note is the record of what was
                // said to the customer, and should survive the staff member
                // who wrote it being removed later.
                $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedTinyInteger('channel')->default(1);
                $table->text('note');
                $table->timestamps();

                // The page's only two reads: a customer's notes, newest first.
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_follow_up_notes');
    }
};
