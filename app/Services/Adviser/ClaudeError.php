<?php

namespace App\Services\Adviser;

use RuntimeException;

/**
 * A call to the Claude API that did not give an answer (2026-12-06).
 *
 * `kind` is what the admin page explains in plain words:
 *   bad_key     the key is wrong, revoked or deleted (401)
 *   billing     the account has no credit or a payment problem (402)
 *   permission  the account may not do this (403)
 *   no_model    the model does not exist for this account (404)
 *   invalid     the request itself was refused (400, 413): a bug here
 *   rate        too many requests, or the account's own spend limit (429)
 *   busy        the service is overloaded right now (529)
 *   down        the service failed or answered nonsense (5xx)
 *   timeout     no answer in time, or no connection
 *
 * `sent`: the request went out and no answer came back in time. Their side
 * still answers such a request, and bills it, so the caller counts it.
 *
 * The message is the API's own text when it gave one. It never holds the
 * key: ClaudeClient removes it before the error is made.
 */
final class ClaudeError extends RuntimeException
{
    public function __construct(
        public readonly string $kind,
        public readonly int $status,
        string $message,
        public readonly bool $sent = false,
    ) {
        parent::__construct($message);
    }
}
