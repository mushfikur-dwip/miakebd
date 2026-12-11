<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\AdviserLesson;
use App\Services\Adviser\AdviserPicker;
use App\Support\Adviser\AdviserEvents;
use App\Support\Adviser\AdviserQuiz;
use App\Support\Adviser\AdviserReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The storefront adviser: the mascot's chat panel asks these (2026-12-05).
 *
 * Stage 1 has no AI behind it. A routine or a product is picked by
 * AdviserPicker from the quiz answers, which arrive as query parameters and
 * are read through AdviserQuiz - so nothing a visitor sends can fail
 * validation, and the same question is the same cacheable URL for everyone.
 *
 * Two rules for anything added here: never answer 401 (the storefront signs
 * the shopper out on one), and never return anything about the visitor (the
 * answers are cached and shared).
 */
class AdviserController extends Controller
{
    public function __construct(private readonly AdviserPicker $picker)
    {
    }

    public function routine(Request $request): JsonResponse
    {
        $kind = AdviserQuiz::kind($request->query('kind'));

        return $this->answer(fn () => AdviserReply::routine($this->picker->routine(
            $kind,
            AdviserQuiz::skin($request->query('skin')),
            AdviserQuiz::concerns($request->query('concern'), $kind),
            AdviserQuiz::budget($request->query('budget'))
        )));
    }

    public function find(Request $request): JsonResponse
    {
        $type = AdviserQuiz::type($request->query('type'));

        if ($type === null) {
            return response()->json(['data' => AdviserReply::nothing()]);
        }

        return $this->answer(fn () => AdviserReply::find($this->picker->find(
            $type,
            AdviserQuiz::concerns($request->query('concern'), null),
            AdviserQuiz::budget($request->query('budget'))
        )));
    }

    /**
     * The frequent questions (2026-12-06): the owner's lessons marked quick,
     * with their answers. The panel shows them as buttons and answers from
     * this list itself, so they cost nothing and work with the AI off. Only
     * quick lessons leave the server: the rest of what she was taught is
     * for her alone.
     */
    public function faq(): JsonResponse
    {
        return $this->answer(fn () => AdviserLesson::query()
            ->where('quick', true)
            ->orderBy('id')
            ->limit(AdviserLesson::QUICK_MAX)
            ->get(['id', 'question', 'answer'])
            ->map(fn (AdviserLesson $lesson) => [
                'id'       => (int) $lesson->id,
                'question' => (string) $lesson->question,
                'answer'   => (string) $lesson->answer,
            ])
            ->all());
    }

    /**
     * The panel's counters (AdviserEvents): opened, quiz finished, card
     * opened ... Only the event's name is read, whatever else is posted, and
     * the answer is always an empty 204.
     */
    public function event(Request $request): Response
    {
        $event = $request->input('event');

        if (is_string($event)) {
            AdviserEvents::record($event);
        }

        return response()->noContent();
    }

    /**
     * A database hiccup is a 503 the panel shows as "try again": not a 200,
     * which the public cache would keep and serve to everyone for two
     * minutes.
     */
    private function answer(callable $build): JsonResponse
    {
        try {
            return response()->json(['data' => $build()]);
        } catch (Throwable $exception) {
            Log::warning('Adviser answer failed: ' . $exception->getMessage());

            return response()->json(['status' => false, 'message' => 'unavailable'], 503);
        }
    }
}
