<?php

use App\Models\NotificationSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The Firebase service-account key used to be stored on the public disk, at
 * a guessable /storage/{media id}/ path that LiteSpeed serves straight from
 * disk. It moves to the private disk, where new uploads now go
 * (NotificationService::storeServiceAccountKey). Never stops a deploy: a key
 * that cannot be moved is logged and stays where it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $setting = NotificationSetting::where('key', 'notification_fcm_json_file')->first();
            $media   = $setting?->getFirstMedia('notification-file');

            if ($media && $media->disk !== NotificationSetting::KEY_DISK) {
                $moved = $media->move($setting, 'notification-file', NotificationSetting::KEY_DISK, NotificationSetting::KEY_FILE);
                Log::info("Firebase service-account key moved off the public disk (media {$media->id} is now {$moved->id}).");
            }
        } catch (\Throwable $exception) {
            Log::warning('Firebase service-account key not moved off the public disk: ' . $exception->getMessage());
        }
    }

    public function down(): void
    {
        // Left on the private disk: moving it back would publish it again.
    }
};
