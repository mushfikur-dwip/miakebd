<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Proof of life for App\Support\ScheduleFallback: while this is fresh, the
// storefront leaves the jobs below to the cron.
Schedule::call(fn () => \App\Support\ScheduleFallback::heartbeat())->name('schedule-heartbeat')->everyMinute();

// The sitemap index and its section files (see GenerateSitemap). Every quarter
// of an hour a few COUNT/MAX queries ask whether anything listed in it changed
// - a product, category, brand, page or blog post - and only then is it
// rebuilt, so a new product reaches Google's sitemap within fifteen minutes,
// not at the next 02:00. The full rebuild after seo:generate (02:20) catches
// product-type and concern pages that it publishes without touching any row's
// date.
Schedule::command('sitemap:generate --if-changed')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('sitemap:generate')->dailyAt('02:40')->withoutOverlapping(10);

// /llms.txt for answer engines, from the live catalogue. See GenerateLlmsTxt.
Schedule::command('seo:llms')->dailyAt('02:10')->withoutOverlapping();

// Generated SEO text, type and concerns for products nobody wrote SEO for;
// refreshes generated rows as prices change. See GenerateProductSeo.
Schedule::command('seo:generate')->dailyAt('02:20')->withoutOverlapping();

// Recover committed order confirmations left by interrupted requests.
Schedule::call(fn () => \App\Services\PlacedOrderNotifications::deliver())->name('placed-order-notifications')->everyMinute()->withoutOverlapping(10);

// Meta Conversions API: the storefront only stores events; this sends them in
// one batch a minute. See App\Services\MetaConversionsService.
Schedule::command('meta:send-events')->everyMinute()->withoutOverlapping(5);

// The same for TikTok's Events API. See App\Services\TikTokEventsService.
Schedule::command('tiktok:send-events')->everyMinute()->withoutOverlapping(5);

// Fresh copies of the storefront's first-load answers, so every page can hand
// them over with its HTML even when nobody has visited for a while. See
// App\Console\Commands\WarmStorefront.
Schedule::command('storefront:warm')->everyMinute()->withoutOverlapping(2);

// The catalogue for Meta product ads and Google's free Shopping listings.
Schedule::command('feeds:products')->hourly()->withoutOverlapping();

// Tells Bing, Yandex, Seznam and Naver which pages changed. See App\Support\IndexNow.
Schedule::command('indexnow:submit')->hourly()->withoutOverlapping();

// Keeps the MySQL `cache` table bounded: the database store only drops an
// expired row when that key is read again, and an admin write moves every
// public-API copy to a new version, so the old rows are never read. See
// App\Support\CachePrune.
Schedule::call(fn () => \App\Support\CachePrune::expired())->name('cache-prune')->dailyAt('03:00');

// Keeps search_logs bounded. See App\Services\SearchLogService.
Schedule::command('search-log:prune')->dailyAt('02:30')->withoutOverlapping();

// Abandoned website drafts: inactive, unpaid, no money ever moved on them,
// older than three days. Checkout only clears the shopper's OWN drafts, and
// only on their next checkout. See App\Console\Commands\SweepAbandonedDrafts.
Schedule::command('orders:sweep-drafts')->name('orders-sweep-drafts')->dailyAt('03:20')->withoutOverlapping();

// One review nudge per delivered order, 3-14 days after delivery. See
// App\Services\ReviewReminderService. The overlap lock lasts 60 minutes, not
// the default 24 hours, so a run that is killed pauses reminders for an hour.
Schedule::command('reviews:remind')->hourly()->withoutOverlapping(60);

// Where each Steadfast parcel is now (in review, on hold, delivered,
// cancelled ...), for the Online Orders list. See SyncSteadfastStatus.
Schedule::command('steadfast:sync-status')->everyTenMinutes()->withoutOverlapping(10);

// A till sale's receipt link stops opening after three days on its own; this
// erases what is left of the ones nobody tried again. See App\Support\PosReceipt.
Schedule::command('receipts:destroy-expired')->hourly();

// "Incomplete order" Telegram alert for a checkout saved mid-way (see
// App\Models\CheckoutLead); withoutOverlapping(5) so a slow run never piles
// up behind the next one.
Schedule::command('checkout-leads:notify')->name('checkout-leads-notify')->everyFiveMinutes()->withoutOverlapping(5);

// The "your order is waiting" text to a shopper who left checkout unfinished
// five minutes ago, with a link back to the basket. Every minute, because the
// five minutes are counted here: the queue is `sync`, so there is no delayed
// job to do it. See App\Services\CheckoutLeadReminder.
Schedule::command('checkout-leads:sms')->name('checkout-leads-sms')->everyMinute()->withoutOverlapping(5);

// Clears out checkout_leads rows nobody has touched in 90 days.
Schedule::command('checkout-leads:prune')->name('checkout-leads-prune')->dailyAt('03:40')->withoutOverlapping();

// The AI adviser's chats older than 60 days, with their messages. What the
// owner taught her is not a chat and stays. See PruneAdviserChats.
Schedule::command('adviser:prune')->name('adviser-prune')->dailyAt('03:30')->withoutOverlapping();
