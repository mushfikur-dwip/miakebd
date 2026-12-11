<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Support\HomeBootApi;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * Keeps the storefront's first-load answers ready (every minute, from the
 * scheduler).
 *
 * The home page hands the answers for its sections - and every page those for
 * its header and menus - over with the HTML, but only the copies the API holds
 * at that moment (App\Support\HomeBootApi): it never builds them itself, so a
 * page costs no queries. The copies last one to five minutes, and at night
 * nobody keeps them warm: PageSpeed at 00:18 on 13 Nov found 1 of the home
 * page's 12, every section waited for its own request, and Speed Index stayed
 * at 4.9 s.
 *
 * This asks the API for each of them the way a visitor's browser does - a GET
 * through the same routes and middleware, so the copy filed is exactly the
 * one a visitor would have caused - after dropping the old copy, so the new
 * one always has its full lifetime ahead. About twenty cached queries a
 * minute.
 */
class WarmStorefront extends Command
{
    protected $signature = 'storefront:warm';

    protected $description = "Refresh the API's copies of the storefront's first-load answers";

    public function handle(Kernel $kernel): int
    {
        // The shop's own address: an answer that builds a link from the
        // request would otherwise be filed with a console default in it, and
        // handed to every visitor.
        $root     = rtrim((string) config('app.url'), '/');
        $language = (int) Settings::group('site')->get('site_default_language');
        $warmed   = 0;

        foreach (HomeBootApi::warmKeys($language) as $key) {
            $uri = '/api/' . $key;

            CachePublicResponse::forget([$uri]);

            try {
                $request  = Request::create($root . $uri, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);

                if ($response->getStatusCode() === 200) {
                    $warmed++;
                } else {
                    $this->warn($key . ': ' . $response->getStatusCode());
                }
            } catch (\Throwable $e) {
                $this->warn($key . ': ' . $e->getMessage());
            }
        }

        $this->info("Warmed {$warmed} storefront answers.");

        return self::SUCCESS;
    }
}
