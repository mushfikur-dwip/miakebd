<?php

namespace App\Services;

use Dipokhalder\Settings\Facades\Settings;
use App\Models\WalletSetting;

class SettingService
{
    public function list(): array
    {
        $array = [];
        $array = array_merge($array, Settings::group('company')->all());
        $array = array_merge($array, Settings::group('site')->all());
        $array = array_merge($array, Settings::group('shipping_setup')->all());
        $array = array_merge($array, Settings::group('theme')->all());
        $array = array_merge($array, Settings::group('otp')->all());
        $array = array_merge($array, Settings::group('social_media')->all());
        $array = array_merge($array, Settings::group('notification')->all());
        $array = array_merge($array, Settings::group('cookies')->all());
        // The mascot's switch, name and greeting: off, with starting values,
        // on a store that never saved them (AdviserSettings).
        $array = array_merge($array, \App\Support\Adviser\AdviserSettings::all());
        // Her AI: two flags only, "it is on" and "sign in first". The rest of
        // that group (the key, the model, the notes) never comes this way.
        $array = array_merge($array, \App\Support\Adviser\AdviserAi::forStorefront());
        
        // Add wallet settings
        $walletSetting = WalletSetting::first();
        if ($walletSetting) {
            $array['wallet_status'] = $walletSetting->wallet_status;
        } else {
            $array['wallet_status'] = true;
        }
        
        return $array;
    }
}
