<?php

namespace App\Services;

use App\Enums\Ask;
use App\Http\Requests\SteadfastRequest;
use App\Libraries\QueryExceptionLibrary;
use Dipokhalder\Settings\Facades\Settings;
use Exception;
use Illuminate\Support\Facades\Log;

/**
 * Admin -> Settings -> Steadfast Courier: the on/off switch and the two keys
 * from the Steadfast merchant panel. The keys are stored encrypted and are
 * never sent back to the browser.
 */
class SteadfastSettingService
{
    public function list(): array
    {
        try {
            $stored = $this->stored();

            return [
                'steadfast_status' => $stored['steadfast_status'],
                'has_api_key'      => filled($stored['steadfast_api_key']),
                'has_secret_key'   => filled($stored['steadfast_secret_key']),
                // What to paste in the Steadfast panel (Webhook) so Steadfast
                // tells the shop each status change at once. The token is
                // made here the first time and shown to staff with the
                // settings permission only.
                'webhook_url'      => rtrim((string) config('app.url'), '/') . '/api/steadfast/webhook',
                'webhook_token'    => $this->webhookToken($stored),
            ];
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function update(SteadfastRequest $request): array
    {
        try {
            $input  = $request->validated();
            $stored = $this->stored();
            $values = ['steadfast_status' => (int) $input['steadfast_status']];

            foreach (['steadfast_api_key', 'steadfast_secret_key'] as $key) {
                $typed        = trim((string) ($input[$key] ?? ''));
                $values[$key] = $typed !== '' ? SteadfastCourier::seal($typed) : (string) $stored[$key];
            }

            // Switched on without both keys it would only fail every order.
            if ($values['steadfast_status'] === Ask::YES && (blank($values['steadfast_api_key']) || blank($values['steadfast_secret_key']))) {
                throw new Exception(trans('all.message.steadfast_keys_missing'), 422);
            }

            $values['steadfast_webhook_token'] = (string) $stored['steadfast_webhook_token'];
            Settings::group('steadfast')->set($values);

            return $this->list();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    private function stored(): array
    {
        return array_merge([
            'steadfast_status'        => Ask::NO,
            'steadfast_api_key'       => '',
            'steadfast_secret_key'    => '',
            'steadfast_webhook_token' => '',
        ], Settings::group('steadfast')->all());
    }

    /** The saved webhook token, made (40 random characters, stored encrypted) when there is none. */
    private function webhookToken(array $stored): string
    {
        $token = SteadfastCourier::open($stored['steadfast_webhook_token']);
        if ($token !== '') {
            return $token;
        }

        $token = \Illuminate\Support\Str::random(40);
        Settings::group('steadfast')->set([
            'steadfast_status'        => $stored['steadfast_status'],
            'steadfast_api_key'       => (string) $stored['steadfast_api_key'],
            'steadfast_secret_key'    => (string) $stored['steadfast_secret_key'],
            'steadfast_webhook_token' => SteadfastCourier::seal($token),
        ]);

        return $token;
    }
}
