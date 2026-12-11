<?php

namespace Tests\Unit;

use App\Http\SmsGateways\Gateways\Bulksmsbd;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

class BulksmsbdTest extends TestCase
{
    #[DataProvider('bangladeshPhoneNumbers')]
    public function test_it_normalizes_bangladesh_phone_numbers(
        string $countryCode,
        string $phone,
        string $expected
    ): void {
        $reflection = new ReflectionClass(Bulksmsbd::class);
        $gateway = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('normalizeBangladeshNumber');

        $this->assertSame($expected, $method->invoke($gateway, $countryCode, $phone));
    }

    public static function bangladeshPhoneNumbers(): array
    {
        return [
            'local number with plus country code' => ['+880', '01903812566', '8801903812566'],
            'local number without leading zero' => ['880', '1903812566', '8801903812566'],
            'already international' => ['+880', '8801903812566', '8801903812566'],
            'default Bangladesh country code' => ['', '01903812566', '8801903812566'],
        ];
    }

    /**
     * BulkSMSBD answers HTTP 200 whether or not it took the message; what
     * it decided is the code in the body. 202 is "SMS Submitted
     * Successfully" and 1001-1032 are its refusals (its API page lists them).
     */
    #[DataProvider('answers')]
    public function test_it_reads_a_refusal_out_of_the_sms_companys_answer_and_nothing_else(string $body, ?string $refusal): void
    {
        $this->assertSame($refusal, Bulksmsbd::refusalIn($body));
    }

    public static function answers(): array
    {
        return [
            'accepted'                           => ['{"response_code":202,"message_id":7412589,"success_message":"SMS Submitted Successfully","error_message":""}', null],
            'accepted, code as text'             => ['{"response_code":"202","success_message":"SMS Submitted Successfully"}', null],
            'no balance'                         => ['{"response_code":1007,"success_message":"","error_message":"Balance Insufficient"}', '1007: Balance Insufficient'],
            'code as text'                       => ['{"response_code":"1032","error_message":"ip Not whitelisted"}', '1032: ip Not whitelisted'],
            // Without its own words, the meaning its API page gives the code.
            'a code with no words'               => ['{"response_code":1002,"success_message":"","error_message":""}', '1002: sender id not correct/sender id is disabled'],
            'the other name integrations read'   => ['{"code":1007}', '1007: Balance Insufficient'],
            'a bare code'                        => ["1007\n", '1007: Balance Insufficient'],
            'a refusal code this list lacks'     => ['{"response_code":1099}', '1099: refused by the SMS company'],
            // Anything that is not one of its refusal codes is left alone:
            // calling a delivered SMS failed would destroy a link the
            // customer is holding.
            'another success code'               => ['{"response_code":200}', null],
            'no code at all'                     => ['{"status":"success"}', null],
            'plain words'                        => ['OK', null],
            'nothing'                            => ['', null],
            'a web page'                         => ['<html><body>Service unavailable</body></html>', null],
            'a number that is not a refusal'     => ['8801712345678', null],
        ];
    }

    public function test_sending_remembers_whether_the_sms_company_refused_the_message(): void
    {
        $reflection = new ReflectionClass(Bulksmsbd::class);
        /** @var Bulksmsbd $gateway */
        $gateway = $reflection->newInstanceWithoutConstructor();
        $gateway->baseUrl  = 'https://bulksmsbd.net/api/smsapi';
        $gateway->apiKey   = 'test-key';
        $gateway->senderId = 'SUGLOW';
        $gateway->gateway  = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"response_code":1007,"success_message":"","error_message":"Balance Insufficient"}'),
            new \GuzzleHttp\Psr7\Response(200, [], '{"response_code":202,"message_id":1,"success_message":"SMS Submitted Successfully","error_message":""}'),
        ]))]);

        $this->assertNull($gateway->lastRefusal(), 'nothing has been sent yet');

        $gateway->send('+880', '1712345678', 'Thanks for shopping');
        $this->assertSame('1007: Balance Insufficient', $gateway->lastRefusal());

        // The verdict is about the last message only.
        $gateway->send('+880', '1712345678', 'Thanks for shopping');
        $this->assertNull($gateway->lastRefusal());
    }
}
