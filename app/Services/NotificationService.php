<?php

namespace App\Services;

use App\Http\Requests\NotificationRequest;
use App\Libraries\AppLibrary;
use App\Libraries\QueryExceptionLibrary;
use App\Models\NotificationSetting;
use Dipokhalder\EnvEditor\EnvEditor;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Dipokhalder\Settings\Facades\Settings;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class NotificationService
{
    public $envService;

    public function __construct(EnvEditor $envEditor)
    {
        $this->envService = $envEditor;
    }

    /**
     * @throws Exception
     */
    public function list()
    {
        try {
            return Settings::group('notification')->all();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @param NotificationRequest $request
     * @return
     * @throws Exception
     */
    public function update(NotificationRequest $request)
    {
        try {
            if (!$this->envService->getValue('DEMO')) {
                AppLibrary::fcmDataBind($request);
                Settings::group('notification')->set($request->validated());

                if ($request->notification_fcm_json_file) {
                    $this->storeServiceAccountKey($request->file('notification_fcm_json_file'));
                }
                return $this->list();
            } else {
                throw new Exception(trans('all.message.feature_disable'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * The Firebase service-account file is a private key. It used to sit on
     * the public disk - at a guessable /storage/{media id}/ path that
     * LiteSpeed serves straight from disk - under the client's extension. It
     * is kept on the private disk under a fixed name; the old one goes only
     * once the new one is in.
     */
    public function storeServiceAccountKey(UploadedFile $file): Media
    {
        $setting = NotificationSetting::where('key', 'notification_fcm_json_file')->firstOrFail();

        $media = $setting->addMedia($file)
            ->usingFileName(NotificationSetting::KEY_FILE)
            ->toMediaCollection('notification-file', NotificationSetting::KEY_DISK);
        $setting->clearMediaCollectionExcept('notification-file', [$media]);

        return $media;
    }
}
