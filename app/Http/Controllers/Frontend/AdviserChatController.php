<?php

namespace App\Http\Controllers\Frontend;

use App\Enums\Activity;
use App\Http\Controllers\Controller;
use App\Services\Adviser\AdviserSpend;
use App\Services\Adviser\AdviserTalk;
use App\Support\Adviser\AdviserAi;
use App\Support\Adviser\AdviserSettings;
use App\Support\Adviser\AdviserVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The customer's chat with the AI adviser (2026-12-06).
 *
 * Both actions always answer 200 with a `state` the panel acts on (ok,
 * more, off, signin, limit, busy, fallback). Never a 401: the storefront
 * signs a customer out on one. Never a 422: whatever is wrong with the
 * request, the panel's answer is to run the shop's own search instead.
 *
 * All the browser may say is its message, its visitor token and which
 * conversation. Earlier turns, her instructions and the model are the
 * server's and are not read from the request. The answer carries the same
 * six fields whatever happened: no cost, no error text, nothing about the
 * key.
 */
class AdviserChatController extends Controller
{
    public function __construct(
        private readonly AdviserTalk $talk,
        private readonly AdviserSpend $spend,
    ) {
    }

    /** A new message. */
    public function say(Request $request): JsonResponse
    {
        $ai = AdviserAi::load();

        if (!$this->open($ai)) {
            return $this->answer('off');
        }

        $userId = $this->customerId();

        if ($ai->signinOnly() && $userId === null) {
            return $this->answer('signin');
        }

        $limits  = (array) config('adviser.limits');
        $message = $request->input('message');
        $message = is_string($message) ? mb_substr(trim($message), 0, (int) ($limits['message_chars'] ?? 500)) : '';

        if (mb_strlen($message) < 2) {
            return $this->answer('fallback');
        }

        $token   = $request->input('visitor');
        $visitor = AdviserVisitor::id($token);

        if ($visitor === null) {
            // A browser without a token gets one, but one address cannot
            // collect them without end to get round the daily count.
            $newKey = 'adviser-ai:new:' . sha1((string) $request->ip()) . ':' . now()->toDateString();

            if (RateLimiter::tooManyAttempts($newKey, (int) ($limits['new_visitors_per_ip_day'] ?? 100))) {
                return $this->answer('limit');
            }

            RateLimiter::hit($newKey, 86400);

            $token   = AdviserVisitor::issue();
            $visitor = AdviserVisitor::id($token);
        }

        $dayKey = 'adviser-ai:visitor:' . $visitor . ':' . now()->toDateString();

        if ($this->spend->capReached() || RateLimiter::tooManyAttempts($dayKey, (int) ($limits['messages_per_visitor_day'] ?? 30))) {
            return $this->answer('limit', ['visitor' => $token]);
        }

        $conversation = $request->input('conversation');
        $lang         = $request->input('lang');

        $told = $this->talk->say(
            is_string($conversation) ? $conversation : null,
            $visitor,
            $userId,
            in_array($lang, ['bn', 'en'], true) ? $lang : 'en',
            false,
            $message,
            (string) $ai->key()
        );

        if ($told['state'] !== 'busy') {
            RateLimiter::hit($dayKey, 86400);
        }

        return $this->answer($told['state'], ['visitor' => $token] + $told);
    }

    /** She is looking something up: the next request of the open message. */
    public function more(Request $request): JsonResponse
    {
        $ai = AdviserAi::load();

        if (!$this->open($ai)) {
            return $this->answer('off');
        }
        if ($ai->signinOnly() && $this->customerId() === null) {
            return $this->answer('signin');
        }

        $token        = $request->input('visitor');
        $visitor      = AdviserVisitor::id($token);
        $conversation = $request->input('conversation');

        if ($visitor === null || !is_string($conversation)) {
            return $this->answer('fallback');
        }

        // No cap check here: a question that was begun is finished.
        $told = $this->talk->more($conversation, $visitor, false, (string) $ai->key());

        return $this->answer($told['state'], ['visitor' => $token] + $told);
    }

    /**
     * She answers customers only while the mascot is shown on the shop AND
     * the AI is switched on and ready. "Show the mascot on the shop" is the
     * master switch: with her hidden nobody can see the panel, so nobody may
     * reach the model (and the owner's money) by posting here either.
     */
    private function open(AdviserAi $ai): bool
    {
        return $ai->enabled() && AdviserSettings::all()['adviser_status'] === Activity::ENABLE;
    }

    /** The signed-in customer's id, or null. A stale token is "not signed in", never an error. */
    private function customerId(): ?int
    {
        try {
            $user = auth('sanctum')->user();

            return $user === null ? null : (int) $user->id;
        } catch (Throwable) {
            return null;
        }
    }

    private function answer(string $state, array $with = []): JsonResponse
    {
        $ok = $state === 'ok';

        return response()->json(['data' => [
            'state'        => $state,
            'conversation' => $with['conversation'] ?? null,
            'visitor'      => $with['visitor'] ?? null,
            'reply'        => $ok ? ($with['reply'] ?? null) : null,
            'products'     => $ok ? ($with['products'] ?? []) : [],
            'mood'         => $ok ? ($with['mood'] ?? null) : null,
        ]]);
    }
}
