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

if (! function_exists('local_to_utc')) {
    /** Interpret a date/time entered in the site timezone and return a UTC 'Y-m-d H:i:s' string. */
    function local_to_utc($value, ?string $tz = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $tz = $tz ?: (string) site_setting('timezone', 'Asia/Tehran');
        if ($value instanceof CarbonInterface) {
            return $value->copy()->setTimezone($tz)->utc()->format('Y-m-d H:i:s');
        }

        return Carbon::parse((string) $value, $tz)->utc()->format('Y-m-d H:i:s');
    }
}

if (! function_exists('utc_to_local_input')) {
    /** Format a stored UTC timestamp for a datetime-local input in the site timezone. */
    function utc_to_local_input($value, ?string $tz = null): string
    {
        if (! $value) {
            return '';
        }
        $tz = $tz ?: (string) site_setting('timezone', 'Asia/Tehran');
        $d = $value instanceof CarbonInterface ? $value->copy() : Carbon::parse((string) $value);

        return $d->setTimezone($tz)->format('Y-m-d\\TH:i');
    }
}

if (! function_exists('display_number')) {
    function display_number(string|int $value): string
    {
        return app()->getLocale() === 'fa' ? fa_digits($value) : (string) $value;
    }
}

if (! function_exists('protected_attempt_media_url')) {
    /** Return the snapshot media URL for an attempt, or the external public URL when explicit. */
    function protected_attempt_media_url(int $attemptId, int $questionId, string $field, $media = null, ?string $value = null): ?string
    {
        if (is_array($media) && ! empty($media['external'])) {
            return (string) $media['external'];
        }
        if ($value && preg_match('#^(https?:)?//#i', trim((string) $value))) {
            return $value;
        }

        return route('media.attempt', ['attempt' => $attemptId, 'question' => $questionId, 'field' => $field]);
    }
}

if (! function_exists('protected_media_url')) {
    /** Return a private delivery URL for stored local media; external public URLs stay unchanged. */
    function protected_media_url(string $type, int $id, string $field, ?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        $value = trim((string) $value);
        if (preg_match('#^(https?:)?//#i', $value) || str_starts_with($value, 'data:')) {
            return $value;
        }

        return route('media.protected', ['type' => $type, 'id' => $id, 'field' => $field]);
    }
}

if (! function_exists('csp_nonce')) {
    function csp_nonce(): string
    {
        if (! app()->bound('csp_nonce')) {
            app()->instance('csp_nonce', base64_encode(random_bytes(16)));
        }

        return (string) app('csp_nonce');
    }
}

if (! function_exists('safe_embed_url')) {
    /** Allow iframe embedding only from known HTTPS media hosts. Other URLs stay as plain links. */
    function safe_embed_url(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowed = ['www.youtube.com', 'youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'player.vimeo.com', 'vimeo.com', 'www.aparat.com', 'aparat.com'];
        if ($scheme !== 'https' || ! in_array($host, $allowed, true)) {
            return null;
        }

        return $url;
    }
}
