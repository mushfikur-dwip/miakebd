<?php

namespace App\Console\Commands;

use App\Models\AdviserConversation;
use App\Models\AdviserMessage;
use App\Models\AdviserPrompt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes the AI adviser's old chats (2026-12-06). Runs daily
 * (routes/console.php / ScheduleFallback).
 *
 * A chat is kept `adviser.limits.keep_days` days after it was last used,
 * then goes with all its messages. A conversation nobody asked anything in
 * goes after a day. Instructions no chat was begun with any more go too.
 *
 * What the owner taught her is NOT a chat and is never touched here: the
 * notes, the lessons, the key and the daily figures all stay.
 *
 * Never throws: a page view may drive this through ScheduleFallback after
 * the response has already been sent.
 */
class PruneAdviserChats extends Command
{
    protected $signature = 'adviser:prune {--chunk=200 : Chats per delete batch}';

    protected $description = 'Delete AI adviser chats older than the keeping time';

    public function handle(): int
    {
        $chunk   = max(1, (int) $this->option('chunk'));
        $days    = max(1, (int) config('adviser.limits.keep_days', 60));
        $deleted = 0;

        try {
            $deleted += $this->prune($chunk, fn ($query) => $query->where('last_at', '<', now()->subDays($days)));
            $deleted += $this->prune($chunk, fn ($query) => $query->where('customer_messages', 0)->where('last_at', '<', now()->subDay()));

            // Not one stored in the last day: a chat that is just beginning
            // stores its instructions a moment before its own row.
            AdviserPrompt::query()
                ->where('created_at', '<', now()->subDay())
                ->whereNotIn('id', AdviserConversation::query()->select('prompt_id'))
                ->delete();
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a DB exception's message can
            // carry what a customer typed straight into the log.
            Log::error('adviser:prune failed (' . $exception::class . ')');
        }

        $this->info('Deleted ' . $deleted . ' adviser chats.');

        return self::SUCCESS;
    }

    /** Oldest first, by id, in bounded batches, messages before their chat. */
    private function prune(int $chunk, callable $which): int
    {
        $deleted = 0;

        do {
            $query = AdviserConversation::query();
            $which($query);
            $ids = $query->orderBy('id')->limit($chunk)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            AdviserMessage::query()->whereIn('conversation_id', $ids)->delete();
            AdviserConversation::query()->whereIn('id', $ids)->delete();
            $deleted += $ids->count();
        } while ($ids->count() === $chunk);

        return $deleted;
    }
}
