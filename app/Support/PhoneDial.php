<?php

namespace App\Support;

/**
 * Country code and local number as one digit string for dialling/WhatsApp
 * links - e.g. `+880` and `017-09 786330` become `8801709786330`.
 *
 * A leading zero is dropped once a country code is present: Bangladeshi
 * numbers are stored both as "01711..." and "1711...", and without this the
 * same person resolves to two different dial strings. Lifted out of
 * SmsCampaignService::normalisePhone() so the SMS de-duplication rule and the
 * follow-up page's tel:/wa.me links can never disagree about what "the same
 * number" means.
 */
class PhoneDial
{
    public static function digits(?string $countryCode, ?string $phone): string
    {
        if ($phone === null || trim($phone) === '') {
            return '';
        }

        $code   = preg_replace('/[^0-9]/', '', (string) $countryCode);
        $number = preg_replace('/[^0-9]/', '', $phone);

        if ($code !== '') {
            $number = ltrim($number, '0');
        }

        return $code . $number;
    }
}
