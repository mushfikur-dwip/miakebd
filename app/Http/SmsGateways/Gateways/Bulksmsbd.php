<?php

namespace App\Http\SmsGateways\Gateways;

use App\Enums\Activity;
use App\Models\SmsGateway;
use App\Services\SmsAbstract;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;

class Bulksmsbd extends SmsAbstract
{
    public string $apiKey;

    public string $senderId;

    public string $baseUrl;

    /**
     * What BulkSMSBD's API page says its refusal codes mean, for an answer
     * that carries a code and no words of its own. 202 is "SMS Submitted
     * Successfully"; everything here is a message it did not take.
     */
    private const REFUSALS = [
        1001 => 'Invalid Number',
        1002 => 'sender id not correct/sender id is disabled',
        1003 => 'Please Required all fields/Contact Your System Administrator',
        1005 => 'Internal Error',
        1006 => 'Balance Validity Not Available',
        1007 => 'Balance Insufficient',
        1011 => 'User Id not found',
        1012 => 'Masking SMS must be sent in Bengali',
        1013 => 'Sender Id has not found Gateway by api key',
        1014 => 'Sender Type Name not found using this sender by api key',
        1015 => 'Sender Id has not found Any Valid Gateway by api key',
        1016 => 'Sender Type Name Active Price Info not found by this sender id',
        1017 => 'Sender Type Name Price Info not found by this sender id',
        1018 => 'The Owner of this (username) Account is disabled',
        1019 => 'The (sender type name) Price of this (username) Account is disabled',
        1020 => 'The parent of this account is not found',
        1021 => 'The parent active (sender type name) price of this account is not found',
        1031 => 'Your Account Not Verified, Please Contact Administrator',
        1032 => 'ip Not whitelisted',
    ];

    /** Why the last message was refused, or null: see lastRefusal(). */
    private ?string $refusal = null;

    public function __construct()
    {
        parent::__construct();
        $this->smsGateway = SmsGateway::with('gatewayOptions')->where(['slug' => 'bulksmsbd'])->first();
        if (! blank($this->smsGateway)) {
            $this->smsGatewayOption = $this->smsGateway->gatewayOptions->pluck('value', 'option');
            $this->gateway = new Client([
                'connect_timeout' => 10,
                'timeout' => 20,
                'verify' => true,
            ]);
            $this->baseUrl = 'https://bulksmsbd.net/api/smsapi';
            $this->apiKey = (string) $this->smsGatewayOption['bulksmsbd_api_key'];
            $this->senderId = (string) $this->smsGatewayOption['bulksmsbd_sender_id'];
        }
    }

    public function status(): bool
    {
        $paymentGateways = SmsGateway::where(['slug' => 'bulksmsbd', 'status' => Activity::ENABLE])->first();

        return (bool) $paymentGateways;
    }

    public function send($code, $phone, $message): void
    {
        $this->refusal = null;

        try {
            $number = $this->normalizeBangladeshNumber((string) $code, (string) $phone);
            $response = $this->gateway->post($this->baseUrl, [
                'form_params' => [
                    'api_key' => $this->apiKey,
                    'type' => 'text',
                    'number' => $number,
                    'senderid' => $this->senderId,
                    'message' => (string) $message,
                ],
            ]);
            $body = trim((string) $response->getBody());

            $this->refusal = self::refusalIn($body);

            Log::info('BulkSMSBD SMS request completed.', [
                'number_suffix' => substr($number, -4),
                'http_status' => $response->getStatusCode(),
                'response' => $body,
            ]);
        } catch (GuzzleException|Exception $exception) {
            Log::error('BulkSMSBD SMS request failed.', [
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /**
     * Why BulkSMSBD refused the message send() last handed it - "1007:
     * Balance Insufficient" - or null when it took it, or when its answer
     * could not be read as a refusal.
     *
     * send() itself does not fail on a refusal, as it never has: sign-in
     * codes, order messages and campaigns all pass through it, and none of
     * them expects that. A caller that needs to know asks here, straight
     * after send() (the till's receipt link does, to destroy a link whose
     * message nobody received).
     */
    public function lastRefusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * The refusal in one of BulkSMSBD's answers, or null.
     *
     * It answers HTTP 200 either way; what it decided is a code in the
     * body. Only its own refusal codes - the 1001-1032 its API page lists,
     * read here as 1000-1099 - count. Anything else, including an answer in
     * a shape this does not know, is NOT a refusal: calling a delivered
     * message refused would destroy a link its customer is holding, while
     * missing a refusal only leaves things as they were before this existed.
     */
    public static function refusalIn(string $body): ?string
    {
        $body   = trim($body);
        $answer = json_decode($body, true);

        if (is_array($answer)) {
            $code = $answer['response_code'] ?? $answer['code'] ?? null;
        } else {
            $code   = ctype_digit($body) ? $body : null;
            $answer = [];
        }

        if (!is_scalar($code) || !ctype_digit((string) $code) || (int) $code < 1000 || (int) $code > 1099) {
            return null;
        }

        $said = $answer['error_message'] ?? '';
        $said = is_scalar($said) ? trim((string) $said) : '';

        return (int) $code . ': ' . ($said !== '' ? $said : (self::REFUSALS[(int) $code] ?? 'refused by the SMS company'));
    }

    private function normalizeBangladeshNumber(string $countryCode, string $phone): string
    {
        $countryCode = ltrim(preg_replace('/\D+/', '', $countryCode), '0');
        $phone = preg_replace('/\D+/', '', $phone);

        if (str_starts_with($phone, '880')) {
            return $phone;
        }

        $phone = ltrim($phone, '0');

        if ($countryCode === '') {
            $countryCode = '880';
        }

        return $countryCode.$phone;
    }
}
