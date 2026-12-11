<?php

namespace Tests\Feature\Adviser;

use App\Enums\Ask;
use App\Services\Adviser\AdviserSpend;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the AI costs, and the daily cap (2026-12-06).
 *
 * The owner pays for every answer, so the money is counted here from what
 * the API says each request used, in millionths of a dollar, rounded up.
 * Customer chats count against the daily cap; the owner's own tries in the
 * admin are shown apart and do not use the customers' budget up.
 */
class AdviserSpendTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        $this->bootShopSettings();
    }

    private function spend(): AdviserSpend
    {
        return app(AdviserSpend::class);
    }

    private function telegram(): void
    {
        Settings::group('telegram')->set([
            'telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /** @return string[] the text of every Telegram message sent so far */
    private function alerts(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->map(fn (array $pair) => (string) $pair[0]['text'])
            ->values()->all();
    }

    public function test_a_request_costs_what_its_tokens_cost_on_that_model(): void
    {
        $usage = fn (array $fields) => (object) $fields;

        // Dollars per million tokens are millionths of a dollar per token.
        $this->assertSame(350, AdviserSpend::cost('claude-haiku-5-5', $usage(['input_tokens' => 1000, 'output_tokens' => 500])));
        $this->assertSame(6000, AdviserSpend::cost('claude-opus-5-5', $usage(['input_tokens' => 1000, 'output_tokens' => 100])));
        $this->assertSame(12000, AdviserSpend::cost('claude-fable-5-2', $usage(['input_tokens' => 1000, 'output_tokens' => 100])));

        // Sonnet with a cached prompt: reading the cache is cheap, writing
        // it costs a quarter more than plain input.
        $this->assertSame(8200, AdviserSpend::cost('claude-sonnet-5-5', $usage([
            'input_tokens' => 1000, 'output_tokens' => 500, 'cache_read_input_tokens' => 2000, 'cache_creation_input_tokens' => 400,
        ])));
    }

    public function test_haiku_costs_five_times_more_above_a_hundred_thousand_prompt_tokens(): void
    {
        $this->assertSame(62500, AdviserSpend::cost('claude-haiku-5-5', (object) ['input_tokens' => 120000, 'output_tokens' => 1000]));
        // The whole prompt counts, cached parts included.
        $this->assertSame(
            (int) ceil(1000 * 0.5 + 100000 * 0.5 + 10 * 2.5),
            AdviserSpend::cost('claude-haiku-5-5', (object) ['input_tokens' => 1000, 'cache_read_input_tokens' => 100000, 'output_tokens' => 10])
        );
    }

    public function test_a_cost_is_rounded_up_and_missing_figures_count_as_nothing(): void
    {
        $this->assertSame(1, AdviserSpend::cost('claude-haiku-5-5', (object) ['input_tokens' => 1]));
        $this->assertSame(0, AdviserSpend::cost('claude-haiku-5-5', (object) []));
        $this->assertSame(0, AdviserSpend::cost('claude-haiku-5-5', (object) ['input_tokens' => 'many', 'output_tokens' => -5]));
        $this->assertSame(0, AdviserSpend::cost('some-other-model', (object) ['input_tokens' => 1000]));
    }

    public function test_the_days_spending_adds_up_customers_and_tests_apart(): void
    {
        $this->spend()->add(1200, false);
        $this->spend()->add(800, false);
        $this->spend()->add(5000, true);

        $this->assertSame(2000, $this->spend()->todayMicro());
        $this->assertSame(1, DB::table('adviser_ai_days')->count());
        $this->assertSame(5000, (int) DB::table('adviser_ai_days')->value('test_cost_micro'));
    }

    public function test_the_cap_closes_when_the_customers_spending_reaches_it(): void
    {
        $this->aiReady(['ai_budget' => '2']);

        $this->spend()->add(1_999_999, false);
        $this->spend()->add(9_000_000, true);
        $this->assertFalse($this->spend()->capReached());

        $this->spend()->add(1, false);
        $this->assertTrue($this->spend()->capReached());
    }

    public function test_without_a_cap_nothing_may_be_spent(): void
    {
        $this->aiReady(['ai_budget' => null]);

        $this->assertTrue($this->spend()->capReached());
    }

    public function test_yesterdays_spending_does_not_count_today(): void
    {
        $this->aiReady(['ai_budget' => '1']);
        DB::table('adviser_ai_days')->insert(['day' => now()->subDay()->toDateString(), 'cost_micro' => 5_000_000]);

        $this->assertSame(0, $this->spend()->todayMicro());
        $this->assertFalse($this->spend()->capReached());
    }

    public function test_telegram_hears_once_at_eighty_percent_and_once_at_the_cap(): void
    {
        $this->aiReady(['ai_budget' => '1']);
        $this->telegram();

        $this->spend()->add(700_000, false);
        $this->assertSame([], $this->alerts());

        $this->spend()->add(150_000, false);
        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('80%', $this->alerts()[0]);

        $this->spend()->add(50_000, false);
        $this->assertCount(1, $this->alerts(), 'still between 80% and the cap: no second message');

        $this->spend()->add(100_000, false);
        $this->assertCount(2, $this->alerts());
        $this->assertStringContainsString('cap', $this->alerts()[1]);

        $this->spend()->add(100_000, false);
        $this->assertCount(2, $this->alerts(), 'past the cap: no third message');
    }

    public function test_one_jump_past_the_cap_sends_only_the_cap_message(): void
    {
        $this->aiReady(['ai_budget' => '1']);
        $this->telegram();

        $this->spend()->add(1_200_000, false);

        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('cap', $this->alerts()[0]);
    }

    public function test_the_owners_own_tests_never_alert(): void
    {
        $this->aiReady(['ai_budget' => '1']);
        $this->telegram();

        $this->spend()->add(5_000_000, true);

        $this->assertSame([], $this->alerts());
    }

    public function test_spending_is_counted_even_when_telegram_fails(): void
    {
        $this->aiReady(['ai_budget' => '1']);
        Settings::group('telegram')->set([
            'telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
        Http::fake(['api.telegram.org/*' => fn () => throw new \RuntimeException('no network')]);

        $this->spend()->add(900_000, false);

        $this->assertSame(900_000, $this->spend()->todayMicro());
    }

    public function test_a_request_that_was_sent_and_never_answered_counts_as_the_most_it_can_have_cost(): void
    {
        config(['adviser.api.max_tokens' => 4000]);

        // Every 3 bytes of what was sent count as a token in (on the high
        // side), and a whole answer (max_tokens) as the tokens out.
        $this->assertSame(
            ['input' => 1000, 'output' => 4000, 'cost_micro' => 2100],
            AdviserSpend::abandoned('claude-haiku-5-5', str_repeat('a', 3000))
        );
        $this->assertSame(
            ['input' => 1000, 'output' => 4000, 'cost_micro' => 168_000],
            AdviserSpend::abandoned('claude-fable-5-2', str_repeat('a', 3000))
        );
        // Rounded up, never down.
        $this->assertSame(['input' => 1001, 'output' => 4000, 'cost_micro' => 2101], AdviserSpend::abandoned('claude-haiku-5-5', str_repeat('a', 3001)));
        // A model without a price cannot be chosen, so it cannot be counted.
        $this->assertSame(0, AdviserSpend::abandoned('claude-unknown-9', 'abc')['cost_micro']);
    }

    public function test_telegram_hears_once_a_day_why_she_has_stopped_answering_customers(): void
    {
        $this->aiReady();
        $this->telegram();

        $this->spend()->stopped('bad_key');
        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('refused the key', $this->alerts()[0]);
        $this->assertStringContainsString('shop search', $this->alerts()[0]);
        $this->assertStringNotContainsString(self::FAKE_KEY, $this->alerts()[0]);

        $this->spend()->stopped('bad_key');
        $this->assertCount(1, $this->alerts(), 'the same reason again today: no second message');

        $this->spend()->stopped('billing');
        $this->assertCount(2, $this->alerts());
        $this->assertStringContainsString('credit', $this->alerts()[1]);

        $this->spend()->stopped('no_model');
        $this->spend()->stopped('permission');
        $this->spend()->stopped('rate');
        $this->spend()->stopped('invalid');
        $this->assertCount(6, $this->alerts(), 'each reason is told once');

        // What passes by itself, or is hers to decline, is not an alarm.
        foreach (['busy', 'down', 'timeout', 'refusal', 'loop', 'empty', 'stopped', 'prompt', 'something new'] as $kind) {
            $this->spend()->stopped($kind);
        }
        $this->assertCount(6, $this->alerts());

        // Still broken tomorrow: told again.
        $this->travel(1)->days();
        $this->spend()->stopped('bad_key');
        $this->assertCount(7, $this->alerts());
    }

    public function test_a_stopped_message_that_cannot_be_sent_breaks_nothing(): void
    {
        $this->aiReady();
        Settings::group('telegram')->set([
            'telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
        Http::fake(['api.telegram.org/*' => fn () => throw new \RuntimeException('no network')]);

        $this->spend()->stopped('billing');

        $this->assertTrue(true, 'no exception reached the customer\'s request');
    }

    public function test_the_figures_cover_today_seven_days_and_thirty(): void
    {
        DB::table('adviser_ai_days')->insert([
            ['day' => now()->subDays(3)->toDateString(), 'cost_micro' => 400, 'test_cost_micro' => 10, 'questions' => 4, 'answered' => 3, 'fell_back' => 1, 'alerted' => 0],
            ['day' => now()->subDays(20)->toDateString(), 'cost_micro' => 9000, 'test_cost_micro' => 0, 'questions' => 9, 'answered' => 9, 'fell_back' => 0, 'alerted' => 0],
            ['day' => now()->subDays(45)->toDateString(), 'cost_micro' => 70000, 'test_cost_micro' => 0, 'questions' => 70, 'answered' => 70, 'fell_back' => 0, 'alerted' => 0],
        ]);
        $this->spend()->add(100, false);
        $this->spend()->count('questions');
        $this->spend()->count('questions');
        $this->spend()->count('answered');
        $this->spend()->count('fell_back');
        $this->spend()->count('cost_micro');   // not a counter: ignored
        $this->spend()->count('nonsense');

        $figures = $this->spend()->figures();

        $this->assertSame(['questions' => 2, 'answered' => 1, 'fell_back' => 1, 'cost_micro' => 100, 'test_cost_micro' => 0], $figures['today']);
        $this->assertSame(['questions' => 6, 'answered' => 4, 'fell_back' => 2, 'cost_micro' => 500, 'test_cost_micro' => 10], $figures['last_7']);
        $this->assertSame(['questions' => 15, 'answered' => 13, 'fell_back' => 2, 'cost_micro' => 9500, 'test_cost_micro' => 10], $figures['last_30']);
    }
}
