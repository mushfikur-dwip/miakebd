<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI adviser's own tables (2026-12-06).
 *
 * Everything she knows and everything she said lives here, in the shop's
 * own database, and not with the AI company or in the API key: changing
 * the key or the model keeps all of it.
 *
 *   adviser_lessons        what the owner taught her ("Improve her brain"):
 *                          a question and the answer to give. A lesson
 *                          marked quick is also a frequent question the
 *                          customer can tap, answered with no AI at all.
 *   adviser_prompts        each version of her instructions, stored once.
 *                          A conversation keeps the version it began with.
 *   adviser_conversations  one chat: whose it is (a random visitor token,
 *                          never a name or a phone), which model and
 *                          instructions it began with, what it has cost.
 *   adviser_messages       every message of a chat exactly as the model
 *                          API sent or received it, plus the plain text
 *                          the admin's chat log shows.
 *   adviser_ai_days        one row a day: what was spent, how many
 *                          questions were asked, answered, or fell back
 *                          to the shop search.
 *
 * Chats are deleted after 60 days (adviser:prune). Each table is created
 * only if it is missing, so a deploy that ran half-way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('adviser_lessons')) {
            Schema::create('adviser_lessons', function (Blueprint $table) {
                $table->id();
                $table->string('question', 200);
                $table->text('answer');
                $table->boolean('quick')->default(false);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('adviser_prompts')) {
            Schema::create('adviser_prompts', function (Blueprint $table) {
                $table->id();
                $table->char('hash', 64)->unique();
                $table->longText('text');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('adviser_conversations')) {
            Schema::create('adviser_conversations', function (Blueprint $table) {
                $table->id();
                $table->string('token', 32)->unique();
                $table->string('visitor', 40)->index();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('locale', 8)->default('en');
                $table->string('model', 60);
                $table->string('engine', 40);
                $table->unsignedInteger('key_epoch')->default(0);
                $table->unsignedBigInteger('prompt_id');
                $table->unsignedSmallInteger('customer_messages')->default(0);
                // Which model request the open customer message is on; 0 = none open.
                $table->unsignedTinyInteger('pending')->default(0);
                // The ids of every product her lookups showed her (JSON).
                $table->text('seen')->nullable();
                $table->unsignedBigInteger('cost_micro')->default(0);
                $table->boolean('is_test')->default(false);
                // Why it ended without her answer: "refusal", "error:rate" ...
                $table->string('flags', 40)->nullable();
                $table->string('first_question', 200)->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamp('last_at')->nullable()->index();
                $table->timestamps();

                $table->index(['is_test', 'id']);
            });
        }

        if (!Schema::hasTable('adviser_messages')) {
            Schema::create('adviser_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('conversation_id')->index();
                $table->string('role', 10);
                // text (the customer), tools (she asked to look up), results
                // (what the lookups gave), answer (hers).
                $table->string('kind', 10);
                // The content blocks as JSON, exactly as sent to or received
                // from the API. Replayed as they are; never edited.
                $table->longText('content');
                $table->text('text')->nullable();
                $table->string('products', 255)->nullable();
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->unsignedInteger('cache_read')->default(0);
                $table->unsignedInteger('cache_write')->default(0);
                $table->unsignedBigInteger('cost_micro')->default(0);
                $table->unsignedInteger('ms')->default(0);
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('adviser_ai_days')) {
            Schema::create('adviser_ai_days', function (Blueprint $table) {
                $table->id();
                $table->date('day')->unique();
                // Millionths of a US dollar. Customers' chats and the
                // owner's own tries are counted apart.
                $table->unsignedBigInteger('cost_micro')->default(0);
                $table->unsignedBigInteger('test_cost_micro')->default(0);
                $table->unsignedInteger('questions')->default(0);
                $table->unsignedInteger('answered')->default(0);
                $table->unsignedInteger('fell_back')->default(0);
                // 0, 80 or 100: which Telegram warning has gone out today.
                $table->unsignedTinyInteger('alerted')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('adviser_ai_days');
        Schema::dropIfExists('adviser_messages');
        Schema::dropIfExists('adviser_conversations');
        Schema::dropIfExists('adviser_prompts');
        Schema::dropIfExists('adviser_lessons');
    }
};
