<?php

namespace App\Support\Adviser;

use App\Enums\Activity;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The storefront adviser's settings (Admin -> AI Helper, 2026-12-05): the
 * mascot's On/Off switch, her name and her greeting, each in Bangla and
 * English. Kept in the `adviser` settings group.
 *
 * Off until someone saves it on. A store that deploys the adviser and never
 * opens that page has no `adviser` rows at all, and must look exactly as it
 * did the day before. Her name is the owner's to choose: the values below
 * are only what the form starts with.
 */
final class AdviserSettings
{
    public const GROUP = 'adviser';

    /**
     * She says what she is in her first line: an AI adviser. She is never
     * called a doctor or a dermatologist, here or anywhere.
     */
    public const DEFAULTS = [
        'adviser_status'      => Activity::DISABLE,
        'adviser_name_bn'     => 'আভা',
        'adviser_name_en'     => 'Abha',
        'adviser_greeting_bn' => 'হ্যালো! আমি Suglow-এর AI স্কিনকেয়ার অ্যাডভাইজার। আপনার ত্বক বা চুলের জন্য কী খুঁজছেন?',
        'adviser_greeting_en' => "Hi! I'm Suglow's AI skincare adviser. What are you looking for today?",
    ];

    /**
     * What is saved, over the starting values. One read of the group per
     * call: a settings group handle answers once (reusing it reads null).
     */
    public static function all(): array
    {
        try {
            $saved = Settings::group(self::GROUP)->all();
        } catch (Throwable $exception) {
            Log::info('Adviser settings not read: ' . $exception->getMessage());

            $saved = [];
        }

        return self::forStorefront(is_array($saved) ? $saved : []);
    }

    public static function status(array $info): int
    {
        return (int) ($info['adviser_status'] ?? Activity::DISABLE) === Activity::ENABLE
            ? Activity::ENABLE
            : Activity::DISABLE;
    }

    /**
     * The five values, whatever the array holds: a missing key, a null (a
     * settings row never filled) or a blank string becomes its starting
     * value, and the switch is always exactly On or Off.
     *
     * @return array{adviser_status: int, adviser_name_bn: string, adviser_name_en: string, adviser_greeting_bn: string, adviser_greeting_en: string}
     */
    public static function forStorefront(array $info): array
    {
        $out = ['adviser_status' => self::status($info)];

        foreach (self::DEFAULTS as $key => $default) {
            if ($key === 'adviser_status') {
                continue;
            }

            $value     = is_scalar($info[$key] ?? null) ? trim((string) $info[$key]) : '';
            $out[$key] = $value === '' ? $default : $value;
        }

        return $out;
    }
}
