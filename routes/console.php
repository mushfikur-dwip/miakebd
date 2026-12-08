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

Schedule::command('sitemap:generate')->dailyAt('02:00')->withoutOverlapping();

// /llms.txt for answer engines, from the live catalogue. See GenerateLlmsTxt.
Schedule::command('seo:llms')->dailyAt('02:10')->withoutOverlapping();

// Generated SEO text, type and concerns for products nobody wrote SEO for;
// refreshes generated rows as prices change. See GenerateProductSeo.
Schedule::command('seo:generate')->dailyAt('02:20')->withoutOverlapping();

// Meta Conversions API: the storefront only stores events; this sends them in
// one batch a minute. See App\Services\MetaConversionsService.
Schedule::command('meta:send-events')->everyMinute()->withoutOverlapping(5);

// The same for TikTok's Events API. See App\Services\TikTokEventsService.
Schedule::command('tiktok:send-events')->everyMinute()->withoutOverlapping(5);

// The catalogue for Meta product ads and Google's free Shopping listings.
Schedule::command('feeds:products')->hourly()->withoutOverlapping();

// Tells Bing, Yandex, Seznam and Naver which pages changed. See App\Support\IndexNow.
Schedule::command('indexnow:submit')->hourly()->withoutOverlapping();

// Keeps search_logs bounded. See App\Services\SearchLogService.
Schedule::command('search-log:prune')->dailyAt('02:30')->withoutOverlapping();

// One review nudge per delivered order, 3-14 days after delivery. See
// App\Services\ReviewReminderService. The overlap lock lasts 60 minutes, not
// the default 24 hours, so a run that is killed pauses reminders for an hour.
Schedule::command('reviews:remind')->hourly()->withoutOverlapping(60);
