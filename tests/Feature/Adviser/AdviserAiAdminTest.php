<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Models\AdviserConversation;
use App\Models\AdviserLesson;
use App\Models\AdviserMessage;
use App\Models\AdviserPrompt;
use App\Services\Adviser\AdviserBrain;
use App\Support\Adviser\AdviserAi;
use App\Support\ScheduleFallback;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Admin -> AI Helper, the working part (2026-12-06): "Ask her" (the
 * owner's try-box), what she costs, the chat log, and the clean-up.
 *
 * The try-box is how the owner finds out whether the key, the model and
 * her teaching work before any customer sees her, so it runs with the
 * customer switch off, shows what each answer cost, and says in the API's
 * own words why an answer failed. Its chats are marked as tests and stay
 * out of the customers' figures and the daily cap.
 */
class AdviserAiAdminTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    private const BASE = '/api/admin/adviser/ai';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        $this->bootShopSettings();
    }

    private function ask(array $body)
    {
        return $this->postJson(self::BASE . '/ask', $body);
    }

    /** A customer's finished chat, made directly. */
    private function customerChat(string $question, array $with = []): AdviserConversation
    {
        $brain        = app(AdviserBrain::class);
        $conversation = $brain->begin('visitor-' . substr(sha1($question), 0, 8), null, 'en', (bool) ($with['is_test'] ?? false));
        unset($with['is_test']);

        AdviserMessage::create([
            'conversation_id' => $conversation->id, 'role' => 'user', 'kind' => 'text',
            'content' => json_encode([['type' => 'text', 'text' => $question]]), 'text' => $question, 'created_at' => now(),
        ]);
        $conversation->forceFill($with + ['customer_messages' => 1, 'first_question' => $question, 'last_at' => now()])->save();

        return $conversation;
    }

    public function test_ask_her_works_while_customers_cannot_see_her(): void
    {
        $this->aiReady(['ai_status' => Activity::DISABLE]);
        $staff = $this->staff();
        $snail = $this->shelfProduct('serum', 1450, ['name' => 'Cosrx Advanced Snail 96 Mucin Essence']);
        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'search_products', ['query' => 'snail mucin'])], 'tool_use'),
            $this->reply([$this->says("This one.\n<show ids=\"{$snail->id}\" mood=\"found\">")], 'end_turn', ['input_tokens' => 100, 'output_tokens' => 20]),
        );

        $first = $this->ask(['message' => 'do you have snail mucin?'])->assertOk()
            ->assertJsonPath('data.chat.state', 'more');

        $done = $this->postJson(self::BASE . '/ask/more', ['conversation' => $first->json('data.chat.conversation')])->assertOk()
            ->assertJsonPath('data.chat.state', 'ok')
            ->assertJsonPath('data.chat.reply', 'This one.')
            ->assertJsonPath('data.chat.mood', 'found')
            ->assertJsonPath('data.chat.products.0.id', $snail->id)
            // The whole question: both requests, 150 + 20 millionths.
            ->assertJsonPath('data.chat.total.requests', 2)
            ->assertJsonPath('data.chat.total.cost_micro', 170)
            ->assertJsonPath('data.chat.total.input', 1000)
            ->assertJsonPath('data.chat.total.output', 140)
            ->assertJsonPath('data.chat.total.model', 'claude-haiku-5-5');

        $this->assertStringNotContainsString(self::FAKE_KEY, $done->getContent());

        $conversation = AdviserConversation::query()->firstOrFail();
        $this->assertTrue($conversation->is_test);
        $this->assertSame('staff-' . $staff->id, $conversation->visitor);
        $this->assertSame($staff->id, $conversation->user_id);
    }

    public function test_the_try_box_continues_its_own_conversation(): void
    {
        $this->aiReady();
        $this->staff();
        $this->modelAnswers($this->reply([$this->says('First.')]), $this->reply([$this->says('Second.')]));

        $one = $this->ask(['message' => 'first question'])->json('data.chat');
        $two = $this->ask(['message' => 'second question', 'conversation' => $one['conversation']])->json('data.chat');

        $this->assertSame('ok', $two['state']);
        $this->assertSame($one['conversation'], $two['conversation']);
        $this->assertSame(1, $two['total']['requests']);
    }

    public function test_ask_her_needs_a_key_and_a_model_and_calls_nobody_without_them(): void
    {
        $this->staff();
        Http::fake();

        $this->ask(['message' => 'hello there'])->assertStatus(422);

        AdviserAi::setKey(self::FAKE_KEY);
        $this->ask(['message' => 'hello there'])->assertStatus(422);

        AdviserAi::write(['ai_model' => 'claude-haiku-5-5']);
        foreach (['', ' a ', null, ['x']] as $nothing) {
            $this->ask(['message' => $nothing])->assertStatus(422);
        }

        Http::assertNothingSent();
        $this->assertSame(0, AdviserConversation::query()->count());
    }

    public function test_ask_her_needs_no_daily_cap_and_is_not_stopped_by_one(): void
    {
        $this->aiReady(['ai_budget' => '1', 'ai_status' => Activity::DISABLE]);
        $this->staff();
        DB::table('adviser_ai_days')->insert(['day' => now()->toDateString(), 'cost_micro' => 5_000_000]);
        $this->modelAnswers($this->reply([$this->says('Hello.')]), $this->reply([$this->says('Hello again.')]));

        $this->ask(['message' => 'hello there'])->assertOk()->assertJsonPath('data.chat.state', 'ok');

        AdviserAi::write(['ai_budget' => null]);
        $this->ask(['message' => 'hello there'])->assertOk()->assertJsonPath('data.chat.state', 'ok');
    }

    public function test_a_failed_try_says_why_in_the_apis_own_words(): void
    {
        $this->aiReady();
        $this->staff();
        $this->modelAnswers(['__status' => 404, 'body' => ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: claude-haiku-5-5 is not available to this key ' . self::FAKE_KEY]]]);

        $response = $this->ask(['message' => 'hello there'])->assertOk()
            ->assertJsonPath('data.chat.state', 'fallback')
            ->assertJsonPath('data.chat.kind', 'no_model')
            ->assertJsonPath('data.chat.reply', null);

        $this->assertStringContainsString('is not available to this key', $response->json('data.chat.error'));
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());
    }

    public function test_a_long_try_is_cut_like_a_customers_message(): void
    {
        $this->aiReady();
        $this->staff();
        $this->modelAnswers($this->reply([$this->says('Hello.')]));

        $this->ask(['message' => str_repeat('a', 900)])->assertOk();

        $this->assertSame(500, mb_strlen(AdviserMessage::query()->where('kind', 'text')->value('text')));
    }

    public function test_the_owners_tries_stay_out_of_the_customers_figures(): void
    {
        $this->aiReady();
        $this->staff();
        $this->modelAnswers($this->reply([$this->says('Hello.')]));

        $this->ask(['message' => 'hello there'])->assertOk();

        $page = $this->getJson(self::BASE)->assertOk()->json('data');
        $this->assertSame(0, $page['figures']['today']['questions']);
        $this->assertSame(0, $page['figures']['today']['answered']);
        $this->assertSame(0, $page['figures']['today']['cost_micro']);
        $this->assertSame(150, $page['figures']['today']['test_cost_micro']);
        $this->assertSame(['spent_micro' => 0, 'budget_micro' => 2_000_000], $page['today']);
    }

    public function test_the_page_shows_what_customers_cost_today(): void
    {
        $this->aiReady(['ai_budget' => '1.5']);
        $this->staff();
        DB::table('adviser_ai_days')->insert(['day' => now()->toDateString(), 'cost_micro' => 420_000, 'questions' => 12, 'answered' => 11, 'fell_back' => 1]);

        $page = $this->getJson(self::BASE)->assertOk()->json('data');

        $this->assertSame(['spent_micro' => 420_000, 'budget_micro' => 1_500_000], $page['today']);
        $this->assertSame(12, $page['figures']['today']['questions']);
        $this->assertSame(1, $page['figures']['last_30']['fell_back']);
    }

    public function test_the_chat_log_is_newest_first_in_pages_of_twenty(): void
    {
        $this->aiReady();
        $this->staff();

        for ($i = 1; $i <= 23; $i++) {
            $this->customerChat("question number $i", ['cost_micro' => $i]);
        }
        // Begun but never asked anything (the shop was busy): not a chat.
        app(AdviserBrain::class)->begin('visitor-empty', null, 'en', false);

        $first = $this->getJson(self::BASE . '/chats')->assertOk()->json('data');

        $this->assertSame(23, $first['total']);
        $this->assertSame(2, $first['pages']);
        $this->assertSame(1, $first['page']);
        $this->assertCount(20, $first['rows']);
        $this->assertSame('question number 23', $first['rows'][0]['first_question']);
        $this->assertSame(23, $first['rows'][0]['cost_micro']);
        $this->assertSame(1, $first['rows'][0]['messages']);
        $this->assertFalse($first['rows'][0]['test']);
        $this->assertNull($first['rows'][0]['flags']);
        $this->assertSame(32, strlen($first['rows'][0]['token']));
        $this->assertNotNull($first['rows'][0]['at']);

        $second = $this->getJson(self::BASE . '/chats?page=2')->assertOk()->json('data');
        $this->assertCount(3, $second['rows']);
        $this->assertSame('question number 1', $second['rows'][2]['first_question']);

        // Nonsense for a page number is the first page.
        $this->assertSame(1, $this->getJson(self::BASE . '/chats?page=abc')->assertOk()->json('data.page'));
        $this->assertSame([], $this->getJson(self::BASE . '/chats?page=99')->assertOk()->json('data.rows'));
    }

    public function test_the_log_can_show_only_what_she_could_not_answer(): void
    {
        $this->aiReady();
        $this->staff();
        $this->customerChat('answered fine');
        $this->customerChat('she failed here', ['flags' => 'error:rate', 'closed_at' => now()]);
        $this->customerChat('a staff test', ['is_test' => true]);
        // The owner saw this one fail in the try-box already: not a customer left without an answer.
        $this->customerChat('a failed staff test', ['is_test' => true, 'flags' => 'error:bad_key', 'closed_at' => now()]);

        $all = $this->getJson(self::BASE . '/chats')->json('data.rows');
        $this->assertCount(4, $all);
        $this->assertSame([true, true, false, false], array_column($all, 'test'));

        $failed = $this->getJson(self::BASE . '/chats?unanswered=1')->assertOk()->json('data');
        $this->assertSame(1, $failed['total']);
        $this->assertSame('she failed here', $failed['rows'][0]['first_question']);
        $this->assertSame('error:rate', $failed['rows'][0]['flags']);
    }

    public function test_a_transcript_shows_what_was_said_and_the_products_by_name(): void
    {
        $this->aiReady();
        $this->staff();
        $snail = $this->shelfProduct('serum', 1450, ['name' => 'Cosrx Advanced Snail 96 Mucin Essence']);
        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'search_products', ['query' => 'snail mucin'])], 'tool_use'),
            $this->reply([$this->says("This one.\n<show ids=\"{$snail->id}\" mood=\"found\">")]),
        );
        $brain        = app(AdviserBrain::class);
        $conversation = $brain->begin('visitor-1', null, 'en', false);
        $brain->ask($conversation, 'do you have snail mucin?');
        $brain->step($conversation, self::FAKE_KEY);
        $brain->step($conversation, self::FAKE_KEY);

        $response = $this->getJson(self::BASE . '/chats/' . $conversation->token)->assertOk();
        $messages = $response->json('data.messages');

        // The customer's words and her answer; the lookups in between are not shown.
        $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
        $this->assertSame('do you have snail mucin?', $messages[0]['text']);
        $this->assertSame('This one.', $messages[1]['text']);
        $this->assertSame([['id' => $snail->id, 'name' => 'Cosrx Advanced Snail 96 Mucin Essence']], $messages[1]['products']);
        $this->assertSame([], $messages[0]['products']);
        // What the whole answer cost: the lookup request and the answer.
        $this->assertSame(300, $messages[1]['cost_micro']);
        $this->assertNotNull($messages[1]['at']);

        // Her instructions, the tool calls and the key are not in a transcript.
        $this->assertStringNotContainsString('search_products', $response->getContent());
        $this->assertStringNotContainsString('You are an AI', $response->getContent());
        $this->assertStringNotContainsString('<show', $response->getContent());
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());

        $this->getJson(self::BASE . '/chats/no-such-chat')->assertStatus(404);
    }

    public function test_old_chats_are_deleted_with_their_messages_and_her_brain_is_kept(): void
    {
        $this->aiReady();
        AdviserAi::write(['ai_notes' => 'We close at ten.']);
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes.', 'quick' => true]);

        $old = $this->customerChat('an old question', ['last_at' => now()->subDays(61)]);
        AdviserAi::write(['ai_notes' => 'We close at eleven.']);
        $recent = $this->customerChat('a recent question', ['last_at' => now()->subDays(59)]);
        $empty  = app(AdviserBrain::class)->begin('visitor-empty', null, 'en', false);
        $empty->forceFill(['last_at' => now()->subDays(2)])->save();

        $this->assertSame(2, AdviserPrompt::query()->count());
        AdviserPrompt::query()->whereKey($old->prompt_id)->update(['created_at' => now()->subDays(61)]);
        // Stored a moment ago for a chat that is about to begin: not to be pulled from under it.
        $fresh = AdviserPrompt::create(['hash' => str_repeat('a', 64), 'text' => 'Just written.', 'created_at' => now()]);

        $this->artisan('adviser:prune')->assertSuccessful();

        $this->assertNull(AdviserConversation::query()->find($old->id));
        $this->assertNull(AdviserConversation::query()->find($empty->id));
        $this->assertNotNull(AdviserConversation::query()->find($recent->id));
        $this->assertSame(0, AdviserMessage::query()->where('conversation_id', $old->id)->count());
        $this->assertSame(1, AdviserMessage::query()->where('conversation_id', $recent->id)->count());
        // Instructions no chat uses any more go with the chats.
        $this->assertEqualsCanonicalizing([$recent->prompt_id, $fresh->id], AdviserPrompt::query()->pluck('id')->all());

        // What she was taught is not a chat: it stays.
        $this->assertSame('We close at eleven.', AdviserAi::load()->notes());
        $this->assertSame(1, AdviserLesson::query()->count());
        $this->assertTrue(AdviserAi::load()->hasKey());
    }

    public function test_the_clean_up_runs_every_day_with_or_without_a_cron(): void
    {
        $this->assertSame(60, (int) config('adviser.limits.keep_days'));

        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'adviser:prune'));
        $this->assertCount(1, $events);
        $this->assertSame('30 3 * * *', $events->first()->expression);

        $this->assertArrayHasKey('adviser-prune', ScheduleFallback::tasks());
        $this->assertSame(86400, ScheduleFallback::tasks()['adviser-prune'][0]);
    }

    public function test_every_part_of_the_page_needs_the_settings_permission(): void
    {
        $this->aiReady();
        $conversation = $this->customerChat('a private question');
        $this->staff('products');
        Http::fake();

        $this->ask(['message' => 'hello there'])->assertStatus(403);
        $this->postJson(self::BASE . '/ask/more', ['conversation' => $conversation->token])->assertStatus(403);
        $this->getJson(self::BASE . '/chats')->assertStatus(403);
        $this->getJson(self::BASE . '/chats/' . $conversation->token)->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_a_staff_member_cannot_push_a_customers_chat_along(): void
    {
        $this->aiReady();
        $this->staff();
        Http::fake();
        $conversation = $this->customerChat('a private question', ['pending' => 1]);

        $this->postJson(self::BASE . '/ask/more', ['conversation' => $conversation->token])->assertOk()
            ->assertJsonPath('data.chat.state', 'fallback');

        Http::assertNothingSent();
    }
}
