<?php

use App\Models\Setting;
use Carbon\Carbon;
use Carbon\CarbonInterface;

if (! function_exists('feature_enabled')) {
    function feature_enabled(string $name): bool
    {
        try {
            return Setting::bool('feature_'.$name, true);
        } catch (Throwable) {
            return true;
        }
    }
}

if (! function_exists('site_setting')) {
    function site_setting(string $key, mixed $default = null): mixed
    {
        try {
            $all = Setting::publicSettings();

            return $all[$key] ?? config('yazd.public_defaults.'.$key, $default);
        } catch (Throwable) {
            return config('yazd.public_defaults.'.$key, $default);
        }
    }
}

if (! function_exists('site_name')) {
    function site_name(): string
    {
        return app()->getLocale() === 'fa'
            ? (string) site_setting('site_name_fa', 'یزد زبان')
            : (string) site_setting('site_name_en', 'Yazd Zaban');
    }
}

if (! function_exists('money_format_toman')) {
    function money_format_toman(int $amount): string
    {
        if (app()->getLocale() === 'fa') {
            return number_format($amount).' تومان';
        }

        return number_format($amount).' Toman';
    }
}

if (! function_exists('fa_digits')) {
    function fa_digits(string|int $value): string
    {
        return strtr((string) $value, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}

if (! function_exists('locale_date')) {
    function locale_date($date, string $format = 'Y-m-d H:i'): string
    {
        if (! $date) {
            return '—';
        }
        $tz = site_setting('timezone', 'Asia/Tehran');
        $d = $date instanceof CarbonInterface ? $date->copy()->setTimezone($tz) : Carbon::parse($date)->setTimezone($tz);

        return $d->format($format);
    }
}

if (! function_exists('display_number')) {
    function display_number(string|int $value): string
    {
        return app()->getLocale() === 'fa' ? fa_digits($value) : (string) $value;
    }
}
