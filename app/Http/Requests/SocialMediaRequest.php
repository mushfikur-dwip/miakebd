<?php

namespace App\Http\Requests;

use App\Support\SocialProfiles;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Admin -> Settings -> Social Media. Each field is the profile's own address:
 * a share link (facebook.com/share/...) is refused, because a crawler cannot
 * follow it and the page then never gets tied to the shop (SocialProfiles).
 */
class SocialMediaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize() : bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules() : array
    {
        $profile = ['nullable', 'url', 'max:190', self::notAShareLink()];

        return [
            'social_media_facebook'  => $profile,
            'social_media_youtube'   => $profile,
            'social_media_instagram' => $profile,
            'social_media_twitter'   => $profile,
            'social_media_tiktok'    => $profile,
        ];
    }

    private static function notAShareLink(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && SocialProfiles::isShareLink($value)) {
                $fail('Use the page\'s own address, such as https://www.facebook.com/suglow01, not a share link: search engines and AI assistants cannot follow share links, so the page would not be connected to the shop.');
            }
        };
    }
}
