<?php

namespace App\Services\Adviser;

use App\Models\AdviserConversation;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One round of a chat with the AI adviser (2026-12-06), for the customer's
 * panel and for the owner's try-box alike.
 *
 * say() takes a new message; more() carries on while she is looking things
 * up. Each makes at most one request to the model (AdviserBrain::step) and
 * answers a `state`: ok, more, busy or fallback.
 *
 * Two guards sit around every model request:
 *
 * - a slot. Only `limits.in_flight` requests to the model run at once
 *   across the whole shop: each holds a PHP worker for up to 20 seconds on
 *   shared hosting, and the storefront needs the rest. No free slot is
 *   "busy", decided before anything is stored.
 * - the conversation's own lock, so two tabs or a double click cannot run
 *   the same conversation twice at once and store its messages out of
 *   order.
 *
 * Which conversation: the one the browser names, when it belongs to this
 * visitor and may still be continued (open, idle, not too long, used in
 * the last day, and begun with today's model, instructions and key);
 * otherwise a new one. A conversation is never looked up by token alone.
 */
final class AdviserTalk
{
    /** Cache lock names. The slots are numbered from 1. */
    public const SLOT         = 'adviser-ai:slot:';
    public const CONVERSATION = 'adviser-ai:conversation:';

    /** Longer than one model request can take (connect + answer). */
    private const HOLD_SECONDS = 40;

    public function __construct(
        private readonly AdviserBrain $brain,
        private readonly AdviserTools $tools,
    ) {
    }

    /**
     * A new message.
     *
     * @return array{state: string, conversation: ?string, reply?: string, products?: array, mood?: string, usage?: array, kind?: string, error?: string}
     */
    public function say(?string $token, string $visitor, ?int $userId, string $locale, bool $test, string $message, string $key): array
    {
        $slot = $this->slot();

        if ($slot === null) {
            return ['state' => 'busy', 'conversation' => null];
        }

        try {
            $conversation = $this->open($token, $visitor, $userId, $locale, $test);
            $own          = $this->hold($conversation);

            if ($own === null) {
                return ['state' => 'busy', 'conversation' => $conversation->token];
            }

            try {
                $this->brain->ask($conversation, $message);

                return $this->told($conversation, $this->brain->step($conversation, $key));
            } finally {
                $this->release($own);
            }
        } finally {
            $this->release($slot);
        }
    }

    /** The next request of a message she is still working on. */
    public function more(?string $token, string $visitor, bool $test, string $key): array
    {
        $conversation = $this->find($token, $visitor, $test);

        if ($conversation === null || $conversation->closed_at !== null || $conversation->pending < 1) {
            return ['state' => 'fallback', 'conversation' => $conversation?->token];
        }

        $own = $this->hold($conversation);

        if ($own === null) {
            // Another request of this browser is on it right now: ask again.
            return ['state' => 'more', 'conversation' => $conversation->token];
        }

        try {
            $slot = $this->slot();

            if ($slot === null) {
                return ['state' => 'busy', 'conversation' => $conversation->token];
            }

            try {
                // Read again under the lock: the other request may have finished it.
                $conversation->refresh();

                return $this->told($conversation, $this->brain->step($conversation, $key));
            } finally {
                $this->release($slot);
            }
        } finally {
            $this->release($own);
        }
    }

    /** The conversation to continue, or a new one. */
    public function open(?string $token, string $visitor, ?int $userId, string $locale, bool $test): AdviserConversation
    {
        $found = $this->find($token, $visitor, $test);

        if ($found !== null && $this->continues($found)) {
            return $found;
        }

        return $this->brain->begin($visitor, $userId, $locale, $test);
    }

    /** A conversation by its token, only for the visitor who began it. */
    private function find(?string $token, string $visitor, bool $test): ?AdviserConversation
    {
        if (!is_string($token) || $token === '' || strlen($token) > 32) {
            return null;
        }

        return AdviserConversation::query()
            ->where('token', $token)
            ->where('visitor', $visitor)
            ->where('is_test', $test)
            ->first();
    }

    private function continues(AdviserConversation $conversation): bool
    {
        $limits = (array) config('adviser.limits');

        return $conversation->closed_at === null
            && $conversation->pending === 0
            && $conversation->customer_messages < (int) ($limits['messages_per_conversation'] ?? 20)
            && $conversation->last_at !== null
            && $conversation->last_at->gte(now()->subHours((int) ($limits['conversation_hours'] ?? 24)))
            && $this->brain->fits($conversation);
    }

    /** The brain's result as the panel reads it: cards instead of ids. */
    private function told(AdviserConversation $conversation, array $result): array
    {
        $extra = array_intersect_key($result, array_flip(['usage', 'kind', 'error']));

        if ($result['state'] === 'ok') {
            return [
                'state'        => 'ok',
                'conversation' => $conversation->token,
                'reply'        => $result['reply'],
                'products'     => $this->tools->cards($result['products']),
                'mood'         => $result['mood'],
            ] + $extra;
        }

        return ['state' => $result['state'] === 'more' ? 'more' : 'fallback', 'conversation' => $conversation->token] + $extra;
    }

    /** A free slot, held; null when the shop is already asking the model as much as it may. */
    private function slot(): ?Lock
    {
        $slots = max(1, (int) config('adviser.limits.in_flight', 4));

        for ($number = 1; $number <= $slots; $number++) {
            $lock = Cache::lock(self::SLOT . $number, self::HOLD_SECONDS);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function hold(AdviserConversation $conversation): ?Lock
    {
        $lock = Cache::lock(self::CONVERSATION . $conversation->id, self::HOLD_SECONDS);

        return $lock->get() ? $lock : null;
    }

    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable) {
            // It runs out by itself after HOLD_SECONDS.
        }
    }
}
