<?php

namespace App\Services\Adviser;

use App\Models\AdviserConversation;
use App\Models\AdviserMessage;
use App\Models\Product;

/**
 * What the owner reads about the AI adviser's chats (Admin -> AI Helper,
 * 2026-12-06): the list of chats, one chat as it was said, and what one
 * question cost.
 *
 * Only what a person typed or read leaves this class: a message's `text`
 * and the products shown with it. The stored API content (her lookups, the
 * model's own blocks) and her instructions are never part of it.
 */
final class AdviserChatLog
{
    public const PER_PAGE = 20;

    /**
     * The chats, newest first. A conversation nobody asked anything in (the
     * shop was busy when it began) is not a chat and is left out.
     *
     * $unanswered: only customers' chats she could not answer. The owner's
     * own failed tries are not in it: they saw those fail in the try-box.
     *
     * @return array{rows: array<int,array>, total: int, page: int, pages: int}
     */
    public function page(int $page, bool $unanswered): array
    {
        $page  = max(1, $page);
        $query = AdviserConversation::query()->where('customer_messages', '>', 0);

        if ($unanswered) {
            $query->whereNotNull('flags')->where('is_test', false);
        }

        $total = (clone $query)->count();
        $rows  = $query->orderByDesc('id')->forPage($page, self::PER_PAGE)
            ->get(['id', 'token', 'last_at', 'first_question', 'customer_messages', 'cost_micro', 'flags', 'is_test']);

        return [
            'rows'  => $rows->map(fn (AdviserConversation $chat) => [
                'token'          => (string) $chat->token,
                'at'             => $chat->last_at?->toIso8601String(),
                'first_question' => (string) $chat->first_question,
                'messages'       => (int) $chat->customer_messages,
                'cost_micro'     => (int) $chat->cost_micro,
                'flags'          => $chat->flags,
                'test'           => (bool) $chat->is_test,
            ])->all(),
            'total' => $total,
            'page'  => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ];
    }

    /**
     * One chat as it was said: the customer's words and her answers, each
     * answer with the products it showed and what it cost (its lookups
     * included). Null when there is no such chat.
     */
    public function transcript(string $token): ?array
    {
        $chat = $this->find($token);

        if ($chat === null) {
            return null;
        }

        $rows = AdviserMessage::query()->where('conversation_id', $chat->id)->orderBy('id')
            ->get(['id', 'role', 'kind', 'text', 'products', 'cost_micro', 'created_at']);

        $shown = [];
        foreach ($rows as $row) {
            $shown[$row->id] = $row->kind === AdviserMessage::ANSWER ? $this->ids($row->products) : [];
        }

        $ids   = array_values(array_unique(array_merge([], ...array_values($shown))));
        // A product deleted since is still named: the chat showed it.
        $names = $ids === [] ? [] : Product::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $messages = [];
        $lookups  = 0;

        foreach ($rows as $row) {
            if ($row->kind === AdviserMessage::TOOLS) {
                $lookups += (int) $row->cost_micro;
                continue;
            }
            if ($row->kind !== AdviserMessage::TEXT && $row->kind !== AdviserMessage::ANSWER) {
                continue;
            }

            $answer     = $row->kind === AdviserMessage::ANSWER;
            $messages[] = [
                'role'       => $answer ? 'assistant' : 'user',
                'text'       => (string) $row->text,
                'products'   => array_map(
                    fn (int $id) => ['id' => $id, 'name' => isset($names[$id]) ? (string) $names[$id] : null],
                    $shown[$row->id]
                ),
                'cost_micro' => $answer ? $lookups + (int) $row->cost_micro : 0,
                'at'         => $row->created_at?->toIso8601String(),
            ];
            $lookups = 0;
        }

        return [
            'token'      => (string) $chat->token,
            'at'         => $chat->last_at?->toIso8601String(),
            'model'      => (string) $chat->model,
            'cost_micro' => (int) $chat->cost_micro,
            'flags'      => $chat->flags,
            'test'       => (bool) $chat->is_test,
            'messages'   => $messages,
        ];
    }

    /**
     * What the chat's latest question has cost so far: every model request
     * since the last thing the person typed.
     *
     * $unstored: the usage of a request whose answer was thrown away (she
     * refused, said nothing, kept looking things up). It was paid for but
     * left no message to count.
     *
     * @return array{requests: int, cost_micro: int, input: int, output: int, cache_read: int, cache_write: int, ms: int, model: ?string}
     */
    public function total(?string $token, ?array $unstored = null): array
    {
        $total = ['requests' => 0, 'cost_micro' => 0, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, 'ms' => 0, 'model' => null];
        $chat  = $this->find($token);

        if ($chat === null) {
            return $total;
        }

        $total['model'] = (string) $chat->model;

        $asked = (int) AdviserMessage::query()->where('conversation_id', $chat->id)
            ->where('kind', AdviserMessage::TEXT)->max('id');
        $rows  = AdviserMessage::query()->where('conversation_id', $chat->id)->where('id', '>', $asked)
            ->where('role', 'assistant')
            ->get(['input_tokens', 'output_tokens', 'cache_read', 'cache_write', 'cost_micro', 'ms']);

        foreach ($rows as $row) {
            $total['requests']++;
            $total['cost_micro']  += (int) $row->cost_micro;
            $total['input']       += (int) $row->input_tokens;
            $total['output']      += (int) $row->output_tokens;
            $total['cache_read']  += (int) $row->cache_read;
            $total['cache_write'] += (int) $row->cache_write;
            $total['ms']          += (int) $row->ms;
        }

        if ($unstored !== null) {
            $total['requests']++;
            foreach (['cost_micro', 'input', 'output', 'cache_read', 'cache_write', 'ms'] as $field) {
                $total[$field] += (int) ($unstored[$field] ?? 0);
            }
        }

        return $total;
    }

    private function find(mixed $token): ?AdviserConversation
    {
        if (!is_string($token) || $token === '' || strlen($token) > 32) {
            return null;
        }

        return AdviserConversation::query()->where('token', $token)->first();
    }

    /** @return array<int,int> */
    private function ids(mixed $stored): array
    {
        $ids = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($ids) ? array_values(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)) : [];
    }
}
