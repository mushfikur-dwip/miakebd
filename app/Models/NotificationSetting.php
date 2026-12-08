<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class NotificationSetting extends Model implements HasMedia
{
    use InteractsWithMedia;

    /**
     * The Firebase service-account file is a private key: it is kept on the
     * private disk under this fixed name (NotificationService).
     */
    public const KEY_DISK = 'local';
    public const KEY_FILE = 'service-account-file.json';

    protected $table = "settings";

    // The stored key's file name, for the settings page. Never a URL: the
    // key has none since it left the public disk.
    public function getFileAttribute(): string
    {
        return $this->getFirstMedia('notification-file')?->file_name ?? '';
    }
}
