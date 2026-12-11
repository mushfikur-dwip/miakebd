<?php

namespace App\Services\Adviser;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The one class that talks to the Claude API (2026-12-06).
 *
 * Raw HTTP through Laravel's Http facade, not the official PHP SDK: the
 * server keeps its own vendor/ and a deploy never runs `composer install`,
 * so a new package cannot be shipped. Everything else calls this class, so
 * the SDK can replace it in one place later.
 *
 * Two things about the wire, both from the claude-api reference:
 *
 * - An answer is decoded into objects, never arrays, and sent back with
 *   encode(). A conversation replays the model's own blocks, and a new
 *   account's requests are refused when a replayed block differs from what
 *   was received: `"input": {}` must not come back as `"input": []`.
 * - The key travels in the x-api-key header and nowhere else. It is taken
 *   out of any error text before the error is raised.
 */
final class ClaudeClient
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private const KINDS = [
        400 => 'invalid', 401 => 'bad_key', 402 => 'billing', 403 => 'permission', 404 => 'no_model',
        413 => 'invalid', 429 => 'rate', 529 => 'busy',
    ];

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::JSON);
    }

    /**
     * The ids of the models this key can use.
     *
     * @return array<int,string>
     */
    public function models(string $key): array
    {
        $answer = $this->call($key, fn (PendingRequest $http, string $url) => $http->get($url . '/models', ['limit' => 100]));
        $ids    = [];

        foreach (is_array($answer->data ?? null) ? $answer->data : [] as $model) {
            if (is_object($model) && is_string($model->id ?? null)) {
                $ids[] = $model->id;
            }
        }

        return $ids;
    }

    /**
     * One Messages request. $body goes out exactly as encode() writes it.
     *
     * @return object the API's answer: content, stop_reason, usage
     */
    public function send(string $key, array|object $body): object
    {
        return $this->sendRaw($key, self::encode($body));
    }

    /**
     * One Messages request whose body is already JSON. A conversation is
     * sent this way: its stored messages go out as the very text that was
     * stored, not decoded and encoded again.
     */
    public function sendRaw(string $key, string $json): object
    {
        return $this->call($key, fn (PendingRequest $http, string $url) => $http
            ->withBody($json, 'application/json')
            ->post($url . '/messages'));
    }

    private function call(string $key, callable $request): object
    {
        $api = (array) config('adviser.api');

        try {
            /** @var Response $response */
            $response = $request(
                Http::withHeaders([
                    'x-api-key'         => $key,
                    'anthropic-version' => (string) $api['version'],
                ])->acceptJson()
                    ->connectTimeout((int) $api['connect_timeout'])
                    ->timeout((int) $api['timeout']),
                rtrim((string) $api['url'], '/')
            );
        } catch (Throwable $exception) {
            // No connection or no answer in time. The exception's own text
            // is not passed on: it describes the request. One thing is kept
            // from it: cURL says "Operation timed out" only once the
            // connection is made and the request has gone out (a host that
            // cannot be found or reached fails with other words). A request
            // that went out is answered, and billed, whether we wait or not.
            $sent = (bool) preg_match('/Operation timed out/i', $exception->getMessage());

            throw new ClaudeError('timeout', 0, 'The AI service did not answer in time.', $sent);
        }

        $status = $response->status();
        $answer = json_decode($response->body());

        if ($status >= 200 && $status < 300 && is_object($answer) && ($answer->type ?? null) !== 'error') {
            return $answer;
        }

        $kind = self::KINDS[$status] ?? 'down';
        $said = is_object($answer) && is_object($answer->error ?? null) && is_string($answer->error->message ?? null)
            ? $answer->error->message
            : 'The AI service answered with code ' . $status . '.';

        throw new ClaudeError($kind, $status, mb_substr(str_replace($key, '[key]', $said), 0, 500));
    }
}
