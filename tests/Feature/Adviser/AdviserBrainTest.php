<?php

namespace Tests\Feature\Adviser;

use App\Models\AdviserConversation;
use App\Models\AdviserLesson;
use App\Models\AdviserMessage;
use App\Models\AdviserPrompt;
use App\Models\Stock;
use App\Services\Adviser\AdviserBrain;
use App\Services\Adviser\AdviserTools;
use App\Services\Adviser\ClaudeClient;
use App\Support\Adviser\AdviserAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * One step of the AI's thinking (2026-12-06).
 *
 * A browser request makes at most ONE request to the model. When she wants
 * to look something up in the shop, the step stores what she said, runs
 * the lookup, stores the result and answers "more"; the browser asks
 * again and the next step sends everything back to her. So nothing here
 * waits on the model twice in one request, on hosting whose request limit
 * is not known.
 *
 * What is pinned hardest is the replay. A new API account refuses a
 * conversation whose earlier messages, instructions or tools differ from
 * what it saw before, so the next request must carry every stored block
 * exactly as stored, with the instructions the conversation began with,
 * whatever the owner changed in the admin meanwhile.
 */
class AdviserBrainTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        $this->bootShopSettings();
        $this->aiReady();
    }

    private function brain(): AdviserBrain
    {
        return app(AdviserBrain::class);
    }

    private function begin(bool $test = false): AdviserConversation
    {
        return $this->brain()->begin('visitor-1', null, 'bn', $test);
    }

    public function test_a_plain_answer_takes_one_request_and_is_stored(): void
    {
        $this->modelAnswers($this->reply([$this->says("Retinol is for the night.\n<show ids=\"\" mood=\"caring\">")]));
        $conversation = $this->begin();

        $this->brain()->ask($conversation, 'retinol kokhon use korbo?');
        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('ok', $result['state']);
        $this->assertSame('Retinol is for the night.', $result['reply']);
        $this->assertSame([], $result['products']);
        $this->assertSame('caring', $result['mood']);

        $conversation->refresh();
        $this->assertSame(0, $conversation->pending);
        $this->assertSame(1, $conversation->customer_messages);
        $this->assertSame('retinol kokhon use korbo?', $conversation->first_question);
        $this->assertNull($conversation->closed_at);

        $rows = AdviserMessage::query()->orderBy('id')->get();
        $this->assertSame([['user', 'text'], ['assistant', 'answer']], $rows->map(fn ($row) => [$row->role, $row->kind])->all());
        $this->assertSame('retinol kokhon use korbo?', $rows[0]->text);
        $this->assertSame('Retinol is for the night.', $rows[1]->text);
        // What the model said is kept whole, show line included: it is replayed.
        $this->assertStringContainsString('<show ids=', $rows[1]->content);
    }

    public function test_the_request_is_what_the_api_reference_says(): void
    {
        $this->modelAnswers($this->reply([$this->says('Hello.')]));
        $conversation = $this->begin();

        $this->brain()->ask($conversation, 'ত্বক তৈলাক্ত');
        $this->brain()->step($conversation, self::FAKE_KEY);

        $body = $this->sent()[0];

        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(4000, $body['max_tokens']);
        $this->assertSame(['effort' => 'low'], $body['output_config']);
        $this->assertSame(AdviserBrain::instructions(), $body['system'][0]['text']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertSame(json_decode(ClaudeClient::encode(AdviserTools::definitions()), true), $body['tools']);
        $this->assertSame([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'ত্বক তৈলাক্ত']]]], $body['messages']);

        // Refused by the current models: never sent.
        foreach (['thinking', 'temperature', 'top_p', 'top_k', 'tool_choice', 'stop_sequences'] as $never) {
            $this->assertArrayNotHasKey($never, $body);
        }
        $this->assertStringContainsString('ত্বক তৈলাক্ত', $this->sentRaw()[0]);
    }

    public function test_a_lookup_answers_more_and_the_next_request_replays_it_exactly(): void
    {
        $snail = $this->shelfProduct('serum', 1450, ['name' => 'Cosrx Advanced Snail 96 Mucin Essence']);

        $this->modelAnswers(
            $this->reply([
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-ABC/123+=='],
                $this->says('একটু দেখে নিই।'),
                $this->looksUp('toolu_01', 'shop_info', new \stdClass()),
                $this->looksUp('toolu_02', 'search_products', ['query' => 'snail mucin', 'max_price' => 2000]),
            ], 'tool_use'),
            $this->reply([$this->says("এটা নিতে পারেন।\n<show ids=\"{$snail->id}\" mood=\"found\">")]),
        );
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'snail mucin ache?');

        $first = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('more', $first['state']);
        $this->assertArrayNotHasKey('reply', $first);
        $this->assertSame(2, $conversation->refresh()->pending);

        $rows = AdviserMessage::query()->orderBy('id')->get();
        $this->assertSame(
            [['user', 'text'], ['assistant', 'tools'], ['user', 'results']],
            $rows->map(fn ($row) => [$row->role, $row->kind])->all()
        );
        // Stored as received: {} stays {}, Bangla and slashes are not escaped.
        $this->assertStringContainsString('"input":{}', $rows[1]->content);
        $this->assertStringContainsString('"signature":"sig-ABC/123+=="', $rows[1]->content);
        $this->assertStringContainsString('একটু দেখে নিই।', $rows[1]->content);

        $results = json_decode($rows[2]->content, true);
        $this->assertSame(['toolu_01', 'toolu_02'], array_column($results, 'tool_use_id'));
        $this->assertSame(['tool_result', 'tool_result'], array_column($results, 'type'));
        $this->assertStringContainsString('delivery_charge', $results[0]['content']);
        $this->assertStringContainsString('Cosrx Advanced Snail 96 Mucin Essence', $results[1]['content']);

        $second = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('ok', $second['state']);
        $this->assertSame('এটা নিতে পারেন।', $second['reply']);
        $this->assertSame([$snail->id], $second['products']);
        $this->assertSame('found', $second['mood']);

        [$one, $two] = $this->sentRaw();
        $this->assertStringContainsString('{"role":"assistant","content":' . $rows[1]->content . '}', $two);
        $this->assertStringContainsString('{"role":"user","content":' . $rows[2]->content . '}', $two);
        $this->assertStringContainsString('{"role":"user","content":' . $rows[0]->content . '}', $two);

        // Instructions and tools: the very bytes of the first request.
        [$a, $b] = $this->sent();
        $this->assertSame($a['system'], $b['system']);
        $this->assertSame($a['tools'], $b['tools']);
        $this->assertSame($a['model'], $b['model']);
        $this->assertCount(3, $b['messages']);
    }

    public function test_a_lookup_that_failed_is_reported_to_her_as_an_error(): void
    {
        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'product_details', ['id' => 424242])], 'tool_use'),
            $this->reply([$this->says('Sorry, I could not find that one.')]),
        );
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'tell me about product 424242');

        $this->brain()->step($conversation, self::FAKE_KEY);

        $results = json_decode(AdviserMessage::query()->where('kind', 'results')->value('content'), true);
        $this->assertTrue($results[0]['is_error']);
        $this->assertSame('ok', $this->brain()->step($conversation, self::FAKE_KEY)['state']);
    }

    public function test_the_last_request_of_a_message_may_not_look_anything_up(): void
    {
        $this->shelfProduct('serum', 700);
        $lookup = fn (string $id) => $this->reply([$this->looksUp($id, 'search_products', ['type' => 'serum'])], 'tool_use');

        $this->modelAnswers($lookup('toolu_01'), $lookup('toolu_02'), $this->reply([$this->says('Here is what I found.')]));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'serum?');

        $this->assertSame('more', $this->brain()->step($conversation, self::FAKE_KEY)['state']);
        $this->assertSame('more', $this->brain()->step($conversation, self::FAKE_KEY)['state']);
        $this->assertSame('ok', $this->brain()->step($conversation, self::FAKE_KEY)['state']);

        $bodies = $this->sent();
        $this->assertCount(3, $bodies);
        $this->assertArrayNotHasKey('tool_choice', $bodies[0]);
        $this->assertArrayNotHasKey('tool_choice', $bodies[1]);
        $this->assertSame(['type' => 'none'], $bodies[2]['tool_choice']);
        // The tools are still listed: the request must match the earlier ones.
        $this->assertSame($bodies[0]['tools'], $bodies[2]['tools']);
    }

    public function test_a_lookup_on_the_last_request_ends_the_conversation(): void
    {
        $this->shelfProduct('serum', 700);
        $lookup = fn (string $id) => $this->reply([$this->looksUp($id, 'search_products', ['type' => 'serum'])], 'tool_use');

        $this->modelAnswers($lookup('toolu_01'), $lookup('toolu_02'), $lookup('toolu_03'));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'serum?');
        $this->brain()->step($conversation, self::FAKE_KEY);
        $this->brain()->step($conversation, self::FAKE_KEY);

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('failed', $result['state']);
        $this->assertNotNull($conversation->refresh()->closed_at);
        $this->assertSame(0, $conversation->pending);
        $this->assertNotNull($conversation->flags);
    }

    public function test_only_products_she_looked_up_and_that_are_still_on_sale_are_shown(): void
    {
        $lookedUp   = $this->shelfProduct('serum', 700);
        $soldSince  = $this->shelfProduct('serum', 800);
        $neverSeen  = $this->shelfProduct('face-wash', 500);

        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'search_products', ['type' => 'serum'])], 'tool_use'),
            $this->reply([$this->says("These.\n<show ids=\"{$soldSince->id},{$neverSeen->id},{$lookedUp->id},999999\" mood=\"found\">")]),
        );
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'serum?');
        $this->brain()->step($conversation, self::FAKE_KEY);

        Stock::query()->where('product_id', $soldSince->id)->update(['quantity' => 0]);

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame([$lookedUp->id], $result['products']);
        $this->assertSame('found', $result['mood']);
        $this->assertSame([$lookedUp->id], json_decode(AdviserMessage::query()->where('kind', 'answer')->value('products'), true));
    }

    public function test_found_with_nothing_left_to_show_is_not_found(): void
    {
        $this->modelAnswers($this->reply([$this->says("Try this one.\n<show ids=\"31337\" mood=\"found\">")]));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'anything');

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame([], $result['products']);
        $this->assertSame('caring', $result['mood']);
    }

    public function test_a_refusal_ends_the_conversation_and_runs_no_lookup(): void
    {
        $product = $this->shelfProduct('serum', 700);
        $this->modelAnswers($this->reply([$this->looksUp('toolu_01', 'product_details', ['id' => $product->id])], 'refusal'));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'something refused');

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('failed', $result['state']);
        $this->assertSame('refusal', $result['kind']);
        $this->assertNotNull($conversation->refresh()->closed_at);
        $this->assertSame('refusal', $conversation->flags);
        $this->assertSame(0, AdviserMessage::query()->where('kind', 'results')->count());
    }

    public function test_an_api_error_ends_the_conversation_and_says_why(): void
    {
        $this->modelAnswers(['__status' => 429, 'body' => ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Your account has hit its spend limit.']]]);
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'hello');

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('failed', $result['state']);
        $this->assertSame('rate', $result['kind']);
        $this->assertSame('Your account has hit its spend limit.', $result['error']);
        $this->assertNotNull($conversation->refresh()->closed_at);
        $this->assertSame('error:rate', $conversation->flags);
        $this->assertSame(0, $conversation->pending);
    }

    public function test_an_answer_with_no_words_is_a_failure(): void
    {
        foreach ([
            $this->reply([], 'max_tokens'),
            $this->reply([$this->says('<show ids="3" mood="found">')]),
            $this->reply([['type' => 'thinking', 'thinking' => '', 'signature' => 'x']]),
            $this->reply([$this->says('Half an ans')], 'pause_turn'),
        ] as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::preventStrayRequests();
            $this->modelAnswers($answer);
            $conversation = $this->begin();
            $this->brain()->ask($conversation, 'hello');

            $result = $this->brain()->step($conversation, self::FAKE_KEY);

            $this->assertSame('failed', $result['state']);
            $this->assertNotNull($conversation->refresh()->closed_at);
        }
    }

    public function test_an_answer_cut_short_is_still_shown(): void
    {
        $this->modelAnswers($this->reply([$this->says('A long explanation that ran out of room')], 'max_tokens'));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'explain everything');

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('ok', $result['state']);
        $this->assertSame('A long explanation that ran out of room', $result['reply']);
    }

    public function test_a_step_with_nothing_to_answer_calls_nobody(): void
    {
        Http::fake();
        $conversation = $this->begin();

        $result = $this->brain()->step($conversation, self::FAKE_KEY);

        $this->assertSame('failed', $result['state']);
        $this->assertSame('idle', $result['kind']);
        $this->assertNull($conversation->refresh()->closed_at);
        Http::assertNothingSent();
    }

    public function test_a_conversation_keeps_the_instructions_it_began_with(): void
    {
        $this->shelfProduct('serum', 700);
        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'search_products', ['type' => 'serum'])], 'tool_use'),
            $this->reply([$this->says('Done.')]),
        );
        AdviserAi::write(['ai_notes' => 'We close at ten.']);
        $conversation = $this->begin();
        $before = AdviserBrain::instructions();

        $this->brain()->ask($conversation, 'serum?');
        $this->brain()->step($conversation, self::FAKE_KEY);

        // The owner edits her brain and changes the model in the middle.
        AdviserAi::write(['ai_notes' => 'We close at eleven now.', 'ai_model' => 'claude-sonnet-5-5']);
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.', 'quick' => false]);
        $this->assertNotSame($before, AdviserBrain::instructions());

        $this->brain()->step($conversation->fresh(), self::FAKE_KEY);

        [$one, $two] = $this->sent();
        $this->assertSame($before, $two['system'][0]['text']);
        $this->assertSame($one['system'], $two['system']);
        $this->assertSame('claude-haiku-5-5', $two['model']);

        // ... and it is no longer the conversation to continue.
        $this->assertFalse($this->brain()->fits($conversation->fresh()));
    }

    public function test_a_conversation_fits_until_the_model_the_brain_or_the_tools_change(): void
    {
        $conversation = $this->begin();
        $this->assertTrue($this->brain()->fits($conversation));

        AdviserAi::write(['ai_model' => 'claude-sonnet-5-5']);
        $this->assertFalse($this->brain()->fits($conversation));
        AdviserAi::write(['ai_model' => 'claude-haiku-5-5']);
        $this->assertTrue($this->brain()->fits($conversation));

        $lesson = AdviserLesson::create(['question' => 'Q?', 'answer' => 'A.', 'quick' => false]);
        $this->assertFalse($this->brain()->fits($conversation));
        $lesson->delete();
        $this->assertTrue($this->brain()->fits($conversation));

        $conversation->update(['engine' => 'older-release']);
        $this->assertFalse($this->brain()->fits($conversation));
    }

    public function test_a_conversation_begun_with_an_earlier_key_is_not_continued(): void
    {
        $conversation = $this->begin();

        // Another key may be another account, which cannot read what the
        // first account's conversation holds.
        AdviserAi::setKey('sk-ant-api03-ANOTHERanotherANOTHERanotherANOTHER-7777');

        $this->assertFalse($this->brain()->fits($conversation));
        $this->assertTrue($this->brain()->fits($this->begin()));
    }

    public function test_replacing_or_removing_the_key_keeps_her_brain_and_the_chats(): void
    {
        AdviserAi::write(['ai_notes' => 'We close at ten.']);
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.', 'quick' => true]);
        $this->modelAnswers($this->reply([$this->says('Hello.')]));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'hello');
        $this->brain()->step($conversation, self::FAKE_KEY);
        $taught = AdviserBrain::instructions();

        $kept = function () use ($taught) {
            $this->assertSame('We close at ten.', AdviserAi::load()->notes());
            $this->assertSame(1, AdviserLesson::query()->count());
            $this->assertSame(2, AdviserMessage::query()->count());
            $this->assertSame($taught, AdviserBrain::instructions());
        };

        AdviserAi::setKey('sk-ant-api03-ANOTHERanotherANOTHERanotherANOTHER-7777');
        $kept();

        AdviserAi::write(['ai_model' => 'claude-opus-5-5']);
        $kept();

        AdviserAi::forgetKey();
        $kept();
    }

    public function test_the_engine_names_the_release_and_the_tool_list(): void
    {
        $this->assertSame(
            AdviserBrain::ENGINE . '-' . substr(sha1(ClaudeClient::encode(AdviserTools::definitions())), 0, 10),
            AdviserBrain::engine()
        );
        $this->assertSame(AdviserBrain::engine(), $this->begin()->engine);
    }

    public function test_the_same_instructions_are_stored_once(): void
    {
        $a = $this->begin();
        $b = $this->begin();

        $this->assertSame($a->prompt_id, $b->prompt_id);
        $this->assertSame(1, AdviserPrompt::query()->count());
        $this->assertSame(AdviserBrain::instructions(), $a->prompt->text);

        AdviserAi::write(['ai_notes' => 'Something new.']);
        $this->assertNotSame($a->prompt_id, $this->begin()->prompt_id);
        $this->assertSame(2, AdviserPrompt::query()->count());
    }

    public function test_her_instructions_hold_the_name_the_notes_and_the_lessons(): void
    {
        AdviserAi::write(['ai_notes' => 'Free delivery over 3000 taka.']);
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free of charge.', 'quick' => true]);

        $text = AdviserBrain::instructions();

        $this->assertStringContainsString('Abha', $text);
        $this->assertStringContainsString('Free delivery over 3000 taka.', $text);
        $this->assertStringContainsString('Do you gift wrap?', $text);
        $this->assertStringContainsString('Yes, free of charge.', $text);
    }

    public function test_every_request_is_paid_for_in_the_conversation_and_the_day(): void
    {
        $this->shelfProduct('serum', 700);
        $this->modelAnswers(
            $this->reply([$this->looksUp('toolu_01', 'search_products', ['type' => 'serum'])], 'tool_use', ['input_tokens' => 900, 'output_tokens' => 120]),
            $this->reply([$this->says('Done.')], 'end_turn', ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 1000]),
        );
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'serum?');

        $first  = $this->brain()->step($conversation, self::FAKE_KEY);
        $second = $this->brain()->step($conversation, self::FAKE_KEY);

        // Haiku: 900 x 0.10 + 120 x 0.50 = 150; then 100 x 0.10 + 1000 x 0.10 + 20 x 0.50 = 120.
        $this->assertSame(150, $first['usage']['cost_micro']);
        $this->assertSame(120, $second['usage']['cost_micro']);
        $this->assertSame('claude-haiku-5-5', $second['usage']['model']);
        $this->assertSame(270, $conversation->refresh()->cost_micro);

        $day = DB::table('adviser_ai_days')->first();
        $this->assertSame(270, (int) $day->cost_micro);
        $this->assertSame(0, (int) $day->test_cost_micro);
        $this->assertSame([1, 1, 0], [(int) $day->questions, (int) $day->answered, (int) $day->fell_back]);

        $answer = AdviserMessage::query()->where('kind', 'answer')->first();
        $this->assertSame([100, 20, 1000, 120], [$answer->input_tokens, $answer->output_tokens, $answer->cache_read, $answer->cost_micro]);
    }

    public function test_the_owners_own_tries_are_counted_apart(): void
    {
        $this->modelAnswers($this->reply([$this->says('Hello.')]), ['__status' => 529, 'body' => ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]]);

        $conversation = $this->begin(true);
        $this->brain()->ask($conversation, 'test');
        $this->brain()->step($conversation, self::FAKE_KEY);

        $failing = $this->begin(true);
        $this->brain()->ask($failing, 'test');
        $this->brain()->step($failing, self::FAKE_KEY);

        $day = DB::table('adviser_ai_days')->first();
        $this->assertSame(0, (int) $day->cost_micro);
        $this->assertSame(150, (int) $day->test_cost_micro);
        $this->assertSame([0, 0, 0], [(int) $day->questions, (int) $day->answered, (int) $day->fell_back]);
        $this->assertTrue($conversation->refresh()->is_test);
    }

    public function test_a_customers_failed_question_is_counted_as_fallen_back(): void
    {
        $this->modelAnswers(['__status' => 500, 'body' => ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']]]);
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'hello');

        $this->brain()->step($conversation, self::FAKE_KEY);

        $day = DB::table('adviser_ai_days')->first();
        $this->assertSame([1, 0, 1], [(int) $day->questions, (int) $day->answered, (int) $day->fell_back]);
    }

    public function test_the_second_question_of_a_conversation_carries_the_first(): void
    {
        $this->modelAnswers($this->reply([$this->says('First answer.')]), $this->reply([$this->says('Second answer.')]));
        $conversation = $this->begin();

        $this->brain()->ask($conversation, 'first question');
        $this->brain()->step($conversation, self::FAKE_KEY);
        $this->brain()->ask($conversation, 'second question');
        $this->brain()->step($conversation, self::FAKE_KEY);

        $body = $this->sent()[1];
        $this->assertSame(['user', 'assistant', 'user'], array_column($body['messages'], 'role'));
        $this->assertSame('First answer.', $body['messages'][1]['content'][0]['text']);
        $this->assertSame(2, $conversation->refresh()->customer_messages);
        $this->assertSame('first question', $conversation->first_question);
    }

    public function test_the_key_is_in_the_header_and_nowhere_in_what_is_stored(): void
    {
        $this->modelAnswers($this->reply([$this->says('Hello.')]));
        $conversation = $this->begin();
        $this->brain()->ask($conversation, 'hello');
        $this->brain()->step($conversation, self::FAKE_KEY);

        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', self::FAKE_KEY)
            && !str_contains($request->body(), self::FAKE_KEY));

        foreach (['adviser_conversations', 'adviser_messages', 'adviser_prompts'] as $table) {
            $this->assertStringNotContainsString(self::FAKE_KEY, json_encode(DB::table($table)->get()));
        }
    }
}
