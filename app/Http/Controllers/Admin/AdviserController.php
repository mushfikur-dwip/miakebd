<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\AdviserRequest;
use App\Support\Adviser\AdviserEvents;
use App\Support\Adviser\AdviserSettings;
use App\Support\Adviser\Waiter;
use Dipokhalder\Settings\Facades\Settings;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Admin -> AI Helper (2026-12-05): the storefront mascot's switch, name and
 * greeting, and the daily counters of how her panel is used.
 *
 * Behind the `settings` permission, like the other shop settings: stage 2
 * adds spending controls and customer chats to this page.
 */
class AdviserController extends AdminController implements HasMiddleware
{
    /** The longest the probe will hold a request open. */
    private const PROBE_MAX_SECONDS = 40;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:settings'),
        ];
    }

    public function index(): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        try {
            return $this->page();
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function update(AdviserRequest $request): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        try {
            Settings::group(AdviserSettings::GROUP)->set($request->validated());

            return $this->page();
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * How long may one request run on this host? Nobody has measured what
     * the CDN, LiteSpeed and PHP allow, and stage 2 (the AI chat) answers
     * inside the shopper's request. This waits the seconds asked, 40 at
     * most, and answers; the page times it from the browser, so a request
     * the host cuts off shows as a failure after however long it lasted.
     * Kept in the stage-2 release (2026-12-06): the owner has not run it on
     * the live host yet, and a slow AI answer is the first thing it explains.
     */
    public function probe(Request $request, Waiter $waiter): \Illuminate\Http\JsonResponse
    {
        $asked   = $request->query('seconds');
        $seconds = is_numeric($asked) ? max(0, min(self::PROBE_MAX_SECONDS, (int) $asked)) : 0;

        $started = microtime(true);
        $waiter->wait($seconds);

        return response()->json(['data' => [
            'asked'     => $seconds,
            'waited_ms' => (int) round((microtime(true) - $started) * 1000),
        ]]);
    }

    private function page(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['data' => [
            'settings' => AdviserSettings::all(),
            'figures'  => AdviserEvents::figures(),
        ]]);
    }
}
