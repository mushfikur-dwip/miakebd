<?php

namespace App\Services\Adviser;

use App\Models\AdviserConversation;
use App\Models\AdviserLesson;
use App\Models\AdviserMessage;
use App\Models\AdviserPrompt;
use App\Support\Adviser\AdviserAi;
use App\Support\Adviser\AdviserInstructions;
use App\Support\Adviser\AdviserSettings;
use App\Support\Adviser\AdviserShow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * The AI adviser's thinking, one step at a time (2026-12-06).
 *
 * ask() stores the customer's message. step() then makes ONE request to
 * the model and answers one of:
 *
 *   more    she asked to look something up in the shop. What she said and
 *           what the lookups gave are stored; call step() again.
 *   ok      her answer: the text, the ids of the products to show, the
 *           mascot's mood.
 *   failed  no answer (the API refused or failed, she said nothing, she
 *           kept looking things up). The conversation is closed and the
 *           caller falls back to the shop's own search.
 *
 * One model request per browser request, because how long this hosting
 * lets a request run has not been measured. A customer message gets at
 * most `requests_per_message` requests, and the last one may not look
 * anything up (tool_choice none), so it always ends in an answer.
 *
 * THE REPLAY RULE. A new API account refuses a conversation whose earlier
 * messages, instructions or tools differ from what it saw before. So:
 *
 * - every message is stored as the JSON that was sent or received and goes
 *   back out as that very text (body() glues the stored strings together,
 *   it does not decode them);
 * - a conversation keeps the model, the instructions (adviser_prompts),
 *   the engine and the key it began with. When any of them changes, the
 *   old conversation is simply not continued (fits()); it is never edited.
 *
 * ENGINE: add one whenever the shape of the request changes (a field
 * added, the effort, the limits of the reply). The tool list is part of
 * the engine's name by itself, so a new product type needs nothing.
 */
final class AdviserBrain
{
    public const ENGINE = 1;

    /** Product ids one conversation remembers having been shown. */
    private const SEEN_MAX = 300;

    public function __construct(
        private readonly ClaudeClient $client,
        private readonly AdviserTools $tools,
        private readonly AdviserSpend $spend,
    ) {
    }

    /** This release's request shape and tool list, as a short name. */
    public static function engine(): string
    {
        return self::ENGINE . '-' . substr(sha1(ClaudeClient::encode(AdviserTools::definitions())), 0, 10);
    }

    /** Her instructions as they are right now: her name, the rules, the owner's notes and lessons. */
    public static function instructions(): string
    {
        $her     = AdviserSettings::all();
        $lessons = AdviserLesson::query()->orderBy('id')->get(['question', 'answer'])
            ->map(fn (AdviserLesson $lesson) => ['question' => (string) $lesson->question, 'answer' => (string) $lesson->answer])
            ->all();

        return AdviserInstructions::text(
            (string) ($her['adviser_name_en'] ?? ''),
            (string) ($her['adviser_name_bn'] ?? ''),
            AdviserAi::load()->notes(),
            $lessons
        );
    }

    /** A new conversation, fixed to today's model, instructions, engine and key. */
    public function begin(string $visitor, ?int $userId, string $locale, bool $test): AdviserConversation
    {
        $ai    = AdviserAi::load();
        $model = $ai->model();

        if ($model === null) {
            throw new LogicException('The AI adviser has no model.');
        }

        return AdviserConversation::create([
            'token'     => Str::random(32),
            'visitor'   => mb_substr($visitor, 0, 40),
            'user_id'   => $userId,
            'locale'    => mb_substr($locale, 0, 8),
            'model'     => $model,
            'engine'    => self::engine(),
            'key_epoch' => $ai->keyEpoch(),
            'prompt_id' => $this->prompt(self::instructions())->id,
            'is_test'   => $test,
            'last_at'   => now(),
        ]);
    }

    /** May this conversation be continued, or has something it was fixed to changed? */
    public function fits(AdviserConversation $conversation): bool
    {
        $ai = AdviserAi::load();

        return $conversation->model === $ai->model()
            && $conversation->engine === self::engine()
            && $conversation->key_epoch === $ai->keyEpoch()
            && $conversation->prompt !== null
            && hash_equals((string) $conversation->prompt->hash, hash('sha256', self::instructions()));
    }

    /** The customer's message. The next step() answers it. */
    public function ask(AdviserConversation $conversation, string $message): void
    {
        $message = trim($message);

        DB::transaction(function () use ($conversation, $message) {
            AdviserMessage::create([
                'conversation_id' => $conversation->id,
                'role'            => 'user',
                'kind'            => AdviserMessage::TEXT,
                'content'         => ClaudeClient::encode([['type' => 'text', 'text' => $message]]),
                'text'            => $message,
                'created_at'      => now(),
            ]);

            $conversation->forceFill([
                'customer_messages' => $conversation->customer_messages + 1,
                'pending'           => 1,
                'first_question'    => $conversation->first_question ?? mb_substr($message, 0, 200),
                'last_at'           => now(),
            ])->save();
        });

        if (!$conversation->is_test) {
            $this->spend->count('questions');
        }
    }

    /**
     * One request to the model.
     *
     * @return array{state: string, reply?: string, products?: array<int,int>, mood?: string, kind?: string, error?: string, usage?: array}
     */
    public function step(AdviserConversation $conversation, string $key): array
    {
        if ($conversation->pending < 1 || $conversation->closed_at !== null) {
            return ['state' => 'failed', 'kind' => 'idle'];
        }
        if ($conversation->prompt === null) {
            return $this->fail($conversation, 'prompt', 'prompt');
        }

        $last    = $conversation->pending >= max(1, (int) config('adviser.limits.requests_per_message', 3));
        $started = microtime(true);

        $json    = $this->body($conversation, $last);

        try {
            $answer = $this->client->sendRaw($key, $json);
        } catch (ClaudeError $error) {
            $paid = null;

            if ($error->sent) {
                // It went out and no answer came in time. Their side still
                // answers it, and bills it: counted as the most it can have
                // cost, so the daily cap and its warnings see it.
                $paid = AdviserSpend::abandoned($conversation->model, $json) + [
                    'cache_read'  => 0,
                    'cache_write' => 0,
                    'ms'          => (int) round((microtime(true) - $started) * 1000),
                    'model'       => $conversation->model,
                    'estimated'   => true,
                ];

                $this->spend->add($paid['cost_micro'], $conversation->is_test);
                $conversation->cost_micro += $paid['cost_micro'];
            }

            // The owner sees their own failed try in the try-box; a
            // customer's failure they would never see.
            if (!$conversation->is_test) {
                $this->spend->stopped($error->kind);
            }

            return $this->fail($conversation, 'error:' . $error->kind, $error->kind, $error->getMessage(), $paid);
        }

        $usage = is_object($answer->usage ?? null) ? $answer->usage : new stdClass();
        $count = fn (string $field) => is_numeric($usage->{$field} ?? null) ? max(0, (int) $usage->{$field}) : 0;
        $paid  = [
            'input'       => $count('input_tokens'),
            'output'      => $count('output_tokens'),
            'cache_read'  => $count('cache_read_input_tokens'),
            'cache_write' => $count('cache_creation_input_tokens'),
            'cost_micro'  => AdviserSpend::cost($conversation->model, $usage),
            'ms'          => (int) round((microtime(true) - $started) * 1000),
            'model'       => $conversation->model,
        ];

        $this->spend->add($paid['cost_micro'], $conversation->is_test);
        $conversation->cost_micro += $paid['cost_micro'];

        $blocks = is_array($answer->content ?? null) ? $answer->content : [];
        $stop   = is_string($answer->stop_reason ?? null) ? $answer->stop_reason : '';
        $calls  = array_values(array_filter($blocks, fn ($block) => is_object($block) && ($block->type ?? null) === 'tool_use'));

        // A refusal's content is not to be acted on: none of its lookups run.
        if ($stop === 'refusal') {
            return $this->fail($conversation, 'refusal', 'refusal', null, $paid);
        }

        if ($stop === 'tool_use') {
            return $last || $calls === []
                ? $this->fail($conversation, 'loop', 'loop', null, $paid)
                : $this->lookedUp($conversation, $blocks, $calls, $paid);
        }

        // Her answer. One that was cut short (max_tokens) is still shown,
        // unless what was cut is a lookup she had started to ask for.
        if (!in_array($stop, ['end_turn', 'stop_sequence', 'max_tokens'], true) || $calls !== []) {
            return $this->fail($conversation, 'stop:' . ($stop !== '' ? $stop : 'none'), 'stopped', null, $paid);
        }

        $said = [];
        foreach ($blocks as $block) {
            if (is_object($block) && ($block->type ?? null) === 'text' && is_string($block->text ?? null)) {
                $said[] = $block->text;
            }
        }

        $read = AdviserShow::read(implode("\n", $said));

        if ($read['text'] === '') {
            return $this->fail($conversation, 'empty', 'empty', null, $paid);
        }

        // Cards only for what a lookup of this conversation really showed
        // her, and only for what is still on sale this minute.
        $seen     = array_map('intval', $conversation->seen ?? []);
        $products = $this->tools->onSale(array_values(array_intersect($read['ids'], $seen)));
        $mood     = $read['mood'] === AdviserShow::FOUND && $products === [] ? AdviserShow::CARING : $read['mood'];

        DB::transaction(function () use ($conversation, $blocks, $read, $products, $paid) {
            $this->store($conversation, 'assistant', AdviserMessage::ANSWER, $blocks, $paid, $read['text'], $products);

            $conversation->forceFill(['pending' => 0, 'last_at' => now()])->save();
        });

        if (!$conversation->is_test) {
            $this->spend->count('answered');
        }

        return ['state' => 'ok', 'reply' => $read['text'], 'products' => $products, 'mood' => $mood, 'usage' => $paid];
    }

    /** She asked for lookups: run them, store both sides, one request used. */
    private function lookedUp(AdviserConversation $conversation, array $blocks, array $calls, array $paid): array
    {
        $results = [];
        $seen    = array_map('intval', $conversation->seen ?? []);

        foreach ($calls as $call) {
            $ran    = $this->tools->run(is_string($call->name ?? null) ? $call->name : '', $call->input ?? null);
            $result = [
                'type'        => 'tool_result',
                'tool_use_id' => is_string($call->id ?? null) ? $call->id : '',
                'content'     => $ran['content'],
            ];

            if ($ran['error']) {
                $result['is_error'] = true;
            }

            $results[] = $result;
            $seen      = array_merge($seen, $ran['ids']);
        }

        DB::transaction(function () use ($conversation, $blocks, $results, $seen, $paid) {
            $this->store($conversation, 'assistant', AdviserMessage::TOOLS, $blocks, $paid);
            $this->store($conversation, 'user', AdviserMessage::RESULTS, $results);

            $conversation->forceFill([
                'seen'    => array_slice(array_values(array_unique($seen)), -self::SEEN_MAX),
                'pending' => $conversation->pending + 1,
                'last_at' => now(),
            ])->save();
        });

        return ['state' => 'more', 'usage' => $paid];
    }

    private function store(
        AdviserConversation $conversation,
        string $role,
        string $kind,
        array $content,
        ?array $paid = null,
        ?string $text = null,
        ?array $products = null,
    ): void {
        AdviserMessage::create([
            'conversation_id' => $conversation->id,
            'role'            => $role,
            'kind'            => $kind,
            // As received: decoded into objects and written back with the
            // same flags, {} stays {} and nothing is escaped differently.
            'content'         => ClaudeClient::encode($content),
            'text'            => $text,
            'products'        => $products === null ? null : json_encode(array_values($products)),
            'input_tokens'    => $paid['input'] ?? 0,
            'output_tokens'   => $paid['output'] ?? 0,
            'cache_read'      => $paid['cache_read'] ?? 0,
            'cache_write'     => $paid['cache_write'] ?? 0,
            'cost_micro'      => $paid['cost_micro'] ?? 0,
            'ms'              => $paid['ms'] ?? 0,
            'created_at'      => now(),
        ]);
    }

    /**
     * The request, as JSON text. The stored messages are put in as they
     * were stored; only the parts that never change are encoded here.
     */
    private function body(AdviserConversation $conversation, bool $last): string
    {
        $api      = (array) config('adviser.api');
        $messages = [];

        foreach ($conversation->messages()->get(['role', 'content']) as $message) {
            $messages[] = '{"role":' . ClaudeClient::encode((string) $message->role) . ',"content":' . $message->content . '}';
        }

        $parts = [
            '"model":' . ClaudeClient::encode($conversation->model),
            '"max_tokens":' . (int) $api['max_tokens'],
            '"output_config":' . ClaudeClient::encode(['effort' => (string) $api['effort']]),
            // Marked for the cache: the tools and these instructions are
            // the same for every request of every conversation.
            '"system":' . ClaudeClient::encode([[
                'type'          => 'text',
                'text'          => (string) $conversation->prompt->text,
                'cache_control' => ['type' => 'ephemeral'],
            ]]),
            '"tools":' . ClaudeClient::encode(AdviserTools::definitions()),
            '"messages":[' . implode(',', $messages) . ']',
        ];

        if ($last) {
            // The tools stay listed (the request must match the earlier
            // ones); she just may not call one, so this request answers.
            $parts[] = '"tool_choice":{"type":"none"}';
        }

        return '{' . implode(',', $parts) . '}';
    }

    /** The stored copy of these instructions; stored now if this is a new version. */
    private function prompt(string $text): AdviserPrompt
    {
        $hash = hash('sha256', $text);

        try {
            return AdviserPrompt::query()->firstOrCreate(['hash' => $hash], ['text' => $text, 'created_at' => now()]);
        } catch (QueryException) {
            // Two conversations began with a new version at the same moment.
            return AdviserPrompt::query()->where('hash', $hash)->firstOrFail();
        }
    }

    /**
     * No answer. The conversation ends here: its last message has no reply,
     * and the API will not take another customer message after it.
     */
    private function fail(AdviserConversation $conversation, string $flag, string $kind, ?string $error = null, ?array $paid = null): array
    {
        $conversation->forceFill([
            'pending'   => 0,
            'closed_at' => now(),
            'flags'     => mb_substr($flag, 0, 40),
            'last_at'   => now(),
        ])->save();

        if (!$conversation->is_test) {
            $this->spend->count('fell_back');
        }

        return array_filter(
            ['state' => 'failed', 'kind' => $kind, 'error' => $error, 'usage' => $paid],
            fn ($value) => $value !== null
        );
    }
}
