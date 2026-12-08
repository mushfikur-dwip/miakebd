<?php

namespace App\Support;

class HomepageIntro
{
    public const DEFAULTS = [
        'site_homepage_label' => 'Suglow · Beauty & everyday care',
        'site_homepage_title' => 'Find your everyday glow.',
        'site_homepage_description' => 'Explore skincare, makeup and beauty essentials in Bangladesh.',
    ];

    public static function settings(array $info): array
    {
        $settings = [];

        foreach (self::DEFAULTS as $key => $default) {
            $value = $info[$key] ?? null;
            $settings[$key] = is_string($value) && trim($value) !== '' ? $value : $default;
        }

        return $settings;
    }
}
