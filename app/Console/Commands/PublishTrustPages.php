<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Support\TrustPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Publishes the one-policy-per-page trust pages (seo-ai-9): /page/return-policy,
 * /page/delivery-charges-and-time and /page/authenticity-guarantee.
 *
 * Asked "what is Suglow's return policy" or "is Suglow genuine", an answer
 * engine needs one short address that states that one policy. The shop had
 * only /page/legal, which lumps the terms, the returns and the privacy notice
 * into one body, so the engines answered from somewhere else.
 *
 * Run once after the release. It is safe to repeat: a page that exists and has
 * a body is never touched, a blank one is filled, and after it has run the
 * pages are ordinary CMS pages - editable in Admin -> Pages, listed in the
 * footer, the sitemap and llms.txt like the others.
 */
class PublishTrustPages extends Command
{
    protected $signature = 'seo:trust-pages';

    protected $description = 'Publish the return policy, delivery and authenticity pages (skips pages written by hand)';

    public function handle(): int
    {
        $written = TrustPages::publishGenerated();

        if ($written === []) {
            $this->info('Nothing to write: every policy page already has a body of its own.');

            return self::SUCCESS;
        }

        foreach ($written as $slug) {
            $this->line('wrote /page/' . $slug);
        }

        Cache::forget('trust-pages:links');
        CachePublicResponse::flush();

        $this->info(count($written) . ' policy page(s) published. Run seo:llms and sitemap:generate next.');

        return self::SUCCESS;
    }
}
