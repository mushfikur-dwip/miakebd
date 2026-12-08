<?php

namespace App\Http\Middleware;

use App\Support\LandingEvents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores the server's copy of a landing page's PageView/ViewContent, after the
 * visitor already has the page - see App\Support\LandingEvents.
 */
class QueueLandingEvents
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        LandingEvents::queue($request, $response);
    }
}
