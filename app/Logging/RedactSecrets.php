<?php

namespace App\Logging;

use Illuminate\Log\Logger as IlluminateLogger;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * Keeps secrets out of storage/logs.
 *
 * Log context is written as-is, so a `Log::warning('...', $request->all())`
 * anywhere - or a gateway's debug dump of its own request - would put
 * passwords, OTP codes, API keys and card data on disk, where backups,
 * support staff and anyone who ever reads the log would see them. Any
 * context key that looks like one of those is replaced before Monolog
 * writes the line. Tapped onto the single and daily channels in
 * config/logging.php.
 */
class RedactSecrets
{
    public const PATTERN = '/pass(word|wd)?|secret|token|api[_-]?key|otp|pin\b|pin_|authorization|cvv|card[_-]?(number|no)|private[_-]?key|credential/i';

    /** Keys that match the pattern by accident and hold nothing secret. */
    private const KEEP = ['number_suffix', 'tokenable_id', 'tokenable_type', 'token_name', 'token_transport', 'pinned'];

    public function __invoke(IlluminateLogger|Logger $logger): void
    {
        $monolog = $logger instanceof IlluminateLogger ? $logger->getLogger() : $logger;

        if (!$monolog instanceof Logger) {
            return;
        }

        $monolog->pushProcessor([$this, 'process']);
    }

    public function process(LogRecord $record): LogRecord
    {
        return $record->with(context: $this->redact($record->context), extra: $this->redact($record->extra));
    }

    public function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && !in_array($key, self::KEEP, true) && preg_match(self::PATTERN, $key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
