<?php

namespace Tests\Unit;

use App\Logging\RedactSecrets;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

class RedactSecretsTest extends TestCase
{
    public function test_secret_looking_context_keys_are_masked_before_writing(): void
    {
        $logger  = new Logger('test');
        $handler = new TestHandler();
        $logger->pushHandler($handler);
        (new RedactSecrets())($logger);

        $logger->warning('Gateway request', [
            'password'      => 'hunter2',
            'api_key'       => 'live_123',
            'Authorization' => 'Bearer abc',
            'otp'           => '4821',
            'pin'           => '51920',
            'cvv'           => '123',
            'card_number'   => '4111111111111111',
            'user_id'       => 7,
            'number_suffix' => '1234',
            'nested'        => ['bkash_app_secret' => 's', 'amount' => 500, 'deeper' => ['access_token' => 't']],
        ]);

        $context = $handler->getRecords()[0]->context;

        foreach (['password', 'api_key', 'Authorization', 'otp', 'pin', 'cvv', 'card_number'] as $key) {
            $this->assertSame('[redacted]', $context[$key], $key);
        }
        $this->assertSame(7, $context['user_id']);
        $this->assertSame('1234', $context['number_suffix']);
        $this->assertSame('[redacted]', $context['nested']['bkash_app_secret']);
        $this->assertSame(500, $context['nested']['amount']);
        $this->assertSame('[redacted]', $context['nested']['deeper']['access_token']);
    }
}
