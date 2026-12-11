<?php

namespace Tests\Feature\Adviser;

use App\Services\Adviser\ClaudeClient;
use App\Services\Adviser\ClaudeError;
use App\Support\Adviser\AdviserAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The one class that talks to the Claude API (2026-12-06), and the admin's
 * "Check key" button.
 *
 * Raw HTTP, because the server cannot take a new Composer package. Every
 * call here is faked: no test, and nobody but the owner, ever holds a real
 * key. What is pinned is what goes over the wire (the address, the three
 * headers, the body exactly as built) and what each failure is called, so
 * the admin page can say "the key is wrong" or "no credit" in plain words.
 */
class ClaudeClientTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    private function client(): ClaudeClient
    {
        return app(ClaudeClient::class);
    }

    private function answer(array $over = []): array
    {
        return $over + [
            'id' => 'msg_01', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Hello.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
        ];
    }

    private function error(string $type, string $message): array
    {
        return ['type' => 'error', 'error' => ['type' => $type, 'message' => $message], 'request_id' => 'req_01'];
    }

    public function test_a_message_goes_to_the_messages_address_with_the_three_headers(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer())]);

        $reply = $this->client()->send(self::FAKE_KEY, [
            'model' => 'claude-haiku-5-5', 'max_tokens' => 4000,
            'messages' => [['role' => 'user', 'content' => 'ত্বক তৈলাক্ত, কী নেব?']],
        ]);

        $this->assertSame('end_turn', $reply->stop_reason);
        $this->assertSame('Hello.', $reply->content[0]->text);
        $this->assertSame(12, $reply->usage->input_tokens);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', self::FAKE_KEY)
                && $request->hasHeader('anthropic-version', '2026-10-21')
                && str_starts_with($request->header('Content-Type')[0], 'application/json')
                // Bangla goes out as Bangla, not as \u escapes.
                && str_contains($request->body(), 'ত্বক তৈলাক্ত')
                && $request->data()['model'] === 'claude-haiku-5-5';
        });
    }

    public function test_an_empty_tool_input_stays_an_object_on_the_way_back_out(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer([
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'shop_info', 'input' => new \stdClass()]],
            'stop_reason' => 'tool_use',
        ]))]);

        $reply = $this->client()->send(self::FAKE_KEY, ['model' => 'claude-haiku-5-5', 'max_tokens' => 10, 'messages' => []]);

        // What was received is what gets replayed: {} must not become [].
        $this->assertStringContainsString('"input":{}', ClaudeClient::encode($reply->content));
        $this->assertSame(ClaudeClient::encode($reply->content), ClaudeClient::encode(json_decode(ClaudeClient::encode($reply->content))));
    }

    public function test_each_failure_has_a_name_the_admin_page_can_explain(): void
    {
        $cases = [
            [401, 'authentication_error', 'bad_key'],
            [402, 'billing_error', 'billing'],
            [403, 'permission_error', 'permission'],
            [404, 'not_found_error', 'no_model'],
            [400, 'invalid_request_error', 'invalid'],
            [413, 'request_too_large', 'invalid'],
            [429, 'rate_limit_error', 'rate'],
            [500, 'api_error', 'down'],
            [504, 'timeout_error', 'down'],
            [529, 'overloaded_error', 'busy'],
        ];

        $answers = Http::sequence();
        foreach ($cases as [$status, $type]) {
            $answers->push($this->error($type, "the API's own words for $status"), $status);
        }
        Http::fake(['api.anthropic.com/*' => $answers]);

        foreach ($cases as [$status, $type, $kind]) {
            try {
                $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
                $this->fail("status $status did not raise");
            } catch (ClaudeError $error) {
                $this->assertSame($kind, $error->kind, "status $status");
                $this->assertSame($status, $error->status);
                $this->assertSame("the API's own words for $status", $error->getMessage());
            }
        }
    }

    public function test_no_answer_in_time_is_a_timeout(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        try {
            $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
            $this->fail('a timeout did not raise');
        } catch (ClaudeError $error) {
            $this->assertSame('timeout', $error->kind);
            $this->assertSame(0, $error->status);
        }
    }

    public function test_a_request_that_went_out_and_was_never_answered_is_marked_as_sent(): void
    {
        // Their side still answers it, and bills it: the caller must be able to count it.
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://api.anthropic.com/v1/messages'
        ));

        try {
            $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
            $this->fail('a timeout did not raise');
        } catch (ClaudeError $error) {
            $this->assertSame('timeout', $error->kind);
            $this->assertTrue($error->sent);
            $this->assertStringNotContainsString('curl', strtolower($error->getMessage()));
        }
    }

    public function test_a_connection_that_was_never_made_is_not_marked_as_sent(): void
    {
        foreach ([
            'cURL error 6: Could not resolve host: api.anthropic.com',
            'cURL error 7: Failed to connect to api.anthropic.com port 443 after 5002 ms: Timeout was reached',
            'cURL error 28: Connection timed out after 5001 milliseconds',
            'cURL error 28: Resolving timed out after 5000 milliseconds',
            'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to api.anthropic.com:443',
        ] as $message) {
            Http::fake(fn () => throw new ConnectionException($message));

            try {
                $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
                $this->fail('no connection did not raise');
            } catch (ClaudeError $error) {
                $this->assertSame('timeout', $error->kind, $message);
                $this->assertFalse($error->sent, $message);
            }
        }

        // An answer that came back, whatever it says, is not an abandoned request either.
        Http::fake(['api.anthropic.com/*' => Http::response($this->error('overloaded_error', 'Overloaded'), 529)]);

        try {
            $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
            $this->fail('an overloaded service did not raise');
        } catch (ClaudeError $error) {
            $this->assertFalse($error->sent);
        }
    }

    public function test_an_answer_that_is_not_json_is_the_service_being_down(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response('<html>Bad gateway</html>', 502)]);

        try {
            $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
            $this->fail('a broken answer did not raise');
        } catch (ClaudeError $error) {
            $this->assertSame('down', $error->kind);
            $this->assertStringNotContainsString('<html>', $error->getMessage());
        }
    }

    public function test_the_key_is_never_part_of_an_error(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->error('authentication_error', 'invalid x-api-key: ' . self::FAKE_KEY), 401)]);

        try {
            $this->client()->send(self::FAKE_KEY, ['model' => 'x', 'max_tokens' => 1, 'messages' => []]);
            $this->fail('a refused key did not raise');
        } catch (ClaudeError $error) {
            $this->assertStringNotContainsString(self::FAKE_KEY, $error->getMessage());
            $this->assertStringNotContainsString(self::FAKE_KEY, (string) $error);
        }
    }

    public function test_the_models_a_key_can_use_are_listed(): void
    {
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [
            ['type' => 'model', 'id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5'],
            ['type' => 'model', 'id' => 'claude-haiku-5-5', 'display_name' => 'Claude Haiku 5.5'],
        ], 'has_more' => false])]);

        $this->assertSame(['claude-opus-5-5', 'claude-haiku-5-5'], $this->client()->models(self::FAKE_KEY));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.anthropic.com/v1/models')
            && $request->hasHeader('x-api-key', self::FAKE_KEY)
            && $request->hasHeader('anthropic-version', '2026-10-21'));
    }

    public function test_check_key_says_which_models_the_key_can_use(): void
    {
        $this->bootShopSettings();
        $this->staff();
        AdviserAi::setKey(self::FAKE_KEY);
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [
            ['id' => 'claude-haiku-5-5'], ['id' => 'claude-sonnet-5-5'], ['id' => 'claude-something-else'],
        ]])]);

        $response = $this->postJson('/api/admin/adviser/ai/check')->assertOk()
            ->assertJsonPath('data.check.ok', true);

        $usable = collect($response->json('data.ai.models'))->pluck('usable', 'id')->all();
        $this->assertSame([
            'claude-haiku-5-5' => true, 'claude-sonnet-5-5' => true, 'claude-opus-5-5' => false, 'claude-fable-5-2' => false,
        ], $usable);
        $this->assertNotNull($response->json('data.ai.checked_at'));
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());
    }

    public function test_check_key_reports_a_refused_key_in_the_apis_own_words(): void
    {
        $this->bootShopSettings();
        $this->staff();
        AdviserAi::setKey(self::FAKE_KEY);
        Http::fake(['api.anthropic.com/*' => Http::response($this->error('authentication_error', 'invalid x-api-key'), 401)]);

        $this->postJson('/api/admin/adviser/ai/check')->assertOk()
            ->assertJsonPath('data.check.ok', false)
            ->assertJsonPath('data.check.kind', 'bad_key')
            ->assertJsonPath('data.check.message', 'invalid x-api-key')
            ->assertJsonPath('data.ai.has_key', true);
    }

    public function test_check_key_without_a_key_or_without_permission_calls_nobody(): void
    {
        $this->bootShopSettings();
        Http::fake();

        $this->staff();
        $this->postJson('/api/admin/adviser/ai/check')->assertStatus(422);

        AdviserAi::setKey(self::FAKE_KEY);
        $this->staff('products');
        $this->postJson('/api/admin/adviser/ai/check')->assertStatus(403);

        Http::assertNothingSent();
    }
}
