<?php

namespace App\Services;


use Exception;
use GuzzleHttp\Client;
use App\Models\NotificationSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Dipokhalder\Settings\Facades\Settings;
use Google\Auth\Credentials\ServiceAccountCredentials;

class FirebaseService
{
    public $filePath;

    public function sendNotification($data, $fcmTokens, $topicName)
    {

        try {
            $notification = Settings::group('notification')->all();

            $url = 'https://fcm.googleapis.com/v1/projects/' . $notification['notification_fcm_project_id'] . '/messages:send';
            $accessToken = $this->getAccessToken();

            $client  = new Client();
            $headers = [
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type'  => 'application/json',
            ];
            foreach ($fcmTokens as $fcmToken) {

                $payload = [
                    'message' => [
                        'token' => $fcmToken,
                        'notification' => [
                            'title' => $data->title,
                            'body' => $data->description,
                            'image' => $data->image ?? null,
                        ],
                        'data' => [
                            'title' => $data->title,
                            'body' => $data->description,
                            'sound' => 'default',
                            'image' => $data->image ?? null,
                            'topicName' => $topicName,
                        ],
                        'webpush' => [
                            "headers" => [
                                "Urgency" => "high"
                            ]
                        ],
                    ],
                ];

                try {
                    $client->post($url, [
                    'headers' => $headers,
                    "body"    => json_encode($payload)
                ]);
                } catch (\Throwable $th) {
                   
                }
            }
        } catch (Exception $e) {
            Log::info($e->getMessage());
            return $e->getMessage();
        }
    }

    function getAccessToken()
    {
        $this->filePath = $this->keyFilePath();

        $SCOPES = ['https://www.googleapis.com/auth/cloud-platform'];

        if ($this->filePath === null || !file_exists($this->filePath)) {
            throw new Exception('Service account key file not found');
        }

        $credentials = new ServiceAccountCredentials($SCOPES, $this->filePath);
        $token = $credentials->fetchAuthToken();

        if (isset($token['access_token'])) {
            return $token['access_token'];
        } else {
            throw new Exception('Failed to fetch access token');
        }
    }

    /**
     * The service-account key on whichever disk holds it: the private one
     * (NotificationService::storeServiceAccountKey), or the public one until
     * the migration that moves it has run. It used to be worked out from the
     * file's public URL.
     */
    public function keyFilePath(): ?string
    {
        $media = NotificationSetting::where(['key' => 'notification_fcm_json_file'])->first()?->getFirstMedia('notification-file');

        return $media ? Storage::disk($media->disk)->path($media->getPathRelativeToRoot()) : null;
    }
}
