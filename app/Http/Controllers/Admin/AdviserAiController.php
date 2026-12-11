<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\AdviserAiRequest;
use App\Models\AdviserLesson;
use App\Services\Adviser\AdviserChatLog;
use App\Services\Adviser\AdviserSpend;
use App\Services\Adviser\AdviserTalk;
use App\Services\Adviser\ClaudeClient;
use App\Services\Adviser\ClaudeError;
use App\Support\Adviser\AdviserAi;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Validator;

/**
 * Admin -> AI Helper, the AI part (2026-12-06): the Claude API key the owner
 * pastes, the model, the daily cap, the notes and lessons that teach her,
 * the try-box ("Ask her"), what she costs and the chat log.
 *
 * Behind the `settings` permission: this page holds a billing key and
 * spending controls. The key goes in and never comes out: every answer of
 * this controller is AdviserAi::page(), which does not have it.
 */
class AdviserAiController extends AdminController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:settings'),
        ];
    }

    public function index(): JsonResponse
    {
        return $this->page();
    }

    public function update(AdviserAiRequest $request): JsonResponse
    {
        try {
            $values              = $request->validated();
            $values['ai_notes']  = trim((string) ($values['ai_notes'] ?? ''));
            $values['ai_budget'] = is_numeric($values['ai_budget'] ?? null) ? (string) $values['ai_budget'] : null;

            AdviserAi::write($values);

            return $this->page();
        } catch (Exception $exception) {
            return response()->json(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Saves the pasted key. A key copied from a page often carries a space
     * or a line break: those are dropped. Anything that does not look like
     * a Claude key is refused before it is stored, and the refusal never
     * repeats what was typed.
     */
    public function key(Request $request): JsonResponse
    {
        $key = $request->input('key');
        $key = is_string($key) ? trim($key) : '';

        if (!AdviserAi::validKey($key)) {
            return response()->json([
                'status'  => false,
                'message' => 'That does not look like a Claude API key. It starts with sk-ant- and has no spaces.',
                'errors'  => ['key' => ['That does not look like a Claude API key. It starts with sk-ant- and has no spaces.']],
            ], 422);
        }

        try {
            AdviserAi::setKey($key);

            return $this->page();
        } catch (Exception) {
            // Not the exception's own text: a storage error could quote the row.
            return response()->json(['status' => false, 'message' => 'The key could not be saved. Please try again.'], 422);
        }
    }

    /** Removes the key; the AI goes off with it. */
    public function forget(): JsonResponse
    {
        try {
            AdviserAi::forgetKey();

            return $this->page();
        } catch (Exception) {
            return response()->json(['status' => false, 'message' => 'The key could not be removed. Please try again.'], 422);
        }
    }

    /**
     * "Check key": asks the API which models this key can use. It spends
     * nothing. A refused key answers 200 with the reason in `check`, in the
     * API's own words, so the page can show it beside the key.
     */
    public function check(ClaudeClient $client): JsonResponse
    {
        $key = AdviserAi::load()->key();

        if ($key === null) {
            return response()->json(['status' => false, 'message' => 'Save a key first.'], 422);
        }

        try {
            $ids = $client->models($key);
            AdviserAi::usable($ids);

            return $this->page(['check' => ['ok' => true]]);
        } catch (ClaudeError $error) {
            return $this->page(['check' => ['ok' => false, 'kind' => $error->kind, 'message' => $error->getMessage()]]);
        }
    }

    /**
     * Improve her brain: a new lesson, "when a customer asks this, answer
     * like this". Saved in the shop's own database; she reads every lesson
     * before each answer, and a quick one is also a frequent question in
     * the customer's panel.
     */
    public function teach(Request $request): JsonResponse
    {
        $lesson = $this->lesson($request);

        if (AdviserLesson::query()->count() >= AdviserLesson::MAX) {
            return $this->refused('She can hold ' . AdviserLesson::MAX . ' lessons. Remove or combine one first.');
        }
        if ($lesson['quick'] && $this->quickIsFull()) {
            return $this->refused('Only ' . AdviserLesson::QUICK_MAX . ' lessons can be quick questions. Untick one first.');
        }

        AdviserLesson::create($lesson);

        return $this->page();
    }

    public function reteach(Request $request, int $lesson): JsonResponse
    {
        $saved  = AdviserLesson::query()->findOrFail($lesson);
        $lesson = $this->lesson($request);

        if ($lesson['quick'] && !$saved->quick && $this->quickIsFull()) {
            return $this->refused('Only ' . AdviserLesson::QUICK_MAX . ' lessons can be quick questions. Untick one first.');
        }

        $saved->update($lesson);

        return $this->page();
    }

    public function unteach(int $lesson): JsonResponse
    {
        AdviserLesson::query()->findOrFail($lesson)->delete();

        return $this->page();
    }

    /**
     * "Ask her": the owner's try-box. It needs a key and a model and
     * nothing else: it works while customers cannot see her yet, and the
     * daily cap does not stop it (its cost is counted apart, as a test).
     * The answer carries what the question cost and, when she could not
     * answer, why, in the API's own words.
     */
    public function ask(Request $request, AdviserTalk $talk, AdviserChatLog $log): JsonResponse
    {
        $ai  = AdviserAi::load();
        $key = $ai->key();

        if ($key === null || $ai->model() === null) {
            return $this->refused('Save a key and choose a model first.');
        }

        $message = $request->input('message');
        $message = is_string($message) ? trim($message) : '';

        if (mb_strlen($message) < 2) {
            return $this->refused('Type a question for her first.');
        }

        $conversation = $request->input('conversation');
        $lang         = $request->input('lang');
        $staff        = (int) $request->user()->id;

        return $this->tried($log, $talk->say(
            is_string($conversation) ? $conversation : null,
            'staff-' . $staff,
            $staff,
            in_array($lang, ['bn', 'en'], true) ? $lang : 'en',
            true,
            // Cut like a customer's message, so a try shows what they would get.
            mb_substr($message, 0, (int) config('adviser.limits.message_chars', 500)),
            $key
        ));
    }

    /** She is looking something up for the try-box: its next request. */
    public function askMore(Request $request, AdviserTalk $talk, AdviserChatLog $log): JsonResponse
    {
        $key          = AdviserAi::load()->key();
        $conversation = $request->input('conversation');

        if ($key === null) {
            return $this->refused('Save a key first.');
        }

        // Only a try of this staff member: a customer's chat is not theirs to push along.
        return $this->tried($log, $talk->more(
            is_string($conversation) ? $conversation : null,
            'staff-' . (int) $request->user()->id,
            true,
            $key
        ));
    }

    /** The chat log, newest first. `unanswered=1`: only what she could not answer for a customer. */
    public function chats(Request $request, AdviserChatLog $log): JsonResponse
    {
        $page = $request->query('page');

        return response()->json(['data' => $log->page(
            is_string($page) && ctype_digit($page) ? (int) min((int) $page, 100000) : 1,
            $request->boolean('unanswered')
        )]);
    }

    /** One chat as it was said. */
    public function chat(string $token, AdviserChatLog $log): JsonResponse
    {
        $chat = $log->transcript($token);

        return $chat === null
            ? response()->json(['status' => false, 'message' => 'That chat is no longer kept.'], 404)
            : response()->json(['data' => $chat]);
    }

    /** A try's answer: the chat, why it failed if it did, and what the question has cost. */
    private function tried(AdviserChatLog $log, array $told): JsonResponse
    {
        $state = $told['state'];
        $ok    = $state === 'ok';

        return response()->json(['data' => ['chat' => [
            'state'        => $state,
            'conversation' => $told['conversation'] ?? null,
            'reply'        => $ok ? $told['reply'] : null,
            'products'     => $ok ? $told['products'] : [],
            'mood'         => $ok ? $told['mood'] : null,
            'kind'         => $told['kind'] ?? null,
            'error'        => $told['error'] ?? null,
            'total'        => $state === 'busy'
                ? $log->total(null)
                : $log->total($told['conversation'] ?? null, $state === 'fallback' ? ($told['usage'] ?? null) : null),
        ]]]);
    }

    /** @return array{question: string, answer: string, quick: bool} */
    private function lesson(Request $request): array
    {
        $trimmed = fn (string $field) => is_string($request->input($field)) ? trim($request->input($field)) : $request->input($field);

        $lesson = Validator::make(
            ['question' => $trimmed('question'), 'answer' => $trimmed('answer'), 'quick' => $request->input('quick', false)],
            [
                'question' => ['required', 'string', 'min:2', 'max:' . AdviserLesson::QUESTION_MAX],
                'answer'   => ['required', 'string', 'min:2', 'max:' . AdviserLesson::ANSWER_MAX],
                'quick'    => ['nullable', 'boolean'],
            ]
        )->validate();

        return [
            'question' => $lesson['question'],
            'answer'   => $lesson['answer'],
            'quick'    => filter_var($lesson['quick'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function quickIsFull(): bool
    {
        return AdviserLesson::query()->where('quick', true)->count() >= AdviserLesson::QUICK_MAX;
    }

    private function refused(string $why): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $why], 422);
    }

    private function page(array $with = []): JsonResponse
    {
        $ai      = AdviserAi::load();
        $spend   = app(AdviserSpend::class);
        $lessons = AdviserLesson::query()->orderBy('id')->get(['id', 'question', 'answer', 'quick']);
        $chars   = mb_strlen($ai->notes());

        foreach ($lessons as $lesson) {
            $chars += mb_strlen((string) $lesson->question) + mb_strlen((string) $lesson->answer);
        }

        return response()->json(['data' => $with + [
            'ai'      => $ai->page(),
            'lessons' => $lessons->map(fn (AdviserLesson $lesson) => [
                'id'       => (int) $lesson->id,
                'question' => (string) $lesson->question,
                'answer'   => (string) $lesson->answer,
                'quick'    => (bool) $lesson->quick,
            ])->all(),
            // How much she has been taught: every character is read before
            // each answer, so the page shows it beside the cost.
            'brain'   => [
                'lessons'     => $lessons->count(),
                'lessons_max' => AdviserLesson::MAX,
                'quick'       => $lessons->where('quick', true)->count(),
                'quick_max'   => AdviserLesson::QUICK_MAX,
                'chars'       => $chars,
            ],
            // Customers' questions and what they cost; the owner's own
            // tries are in test_cost_micro and nowhere else.
            'figures' => $spend->figures(),
            'today'   => ['spent_micro' => $spend->todayMicro(), 'budget_micro' => $ai->budgetMicro()],
        ]]);
    }
}
