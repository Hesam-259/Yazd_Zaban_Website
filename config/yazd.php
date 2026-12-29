<?php

return [
    'levels' => ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'],
    'public_levels' => ['B1', 'B2', 'C1', 'C2'],
    'locales' => ['fa' => 'فارسی', 'en' => 'English'],
    'themes' => ['system' => 'System', 'light' => 'Light', 'dark' => 'Dark', 'brand' => 'Brand'],

    'brand' => [
        'name_fa' => 'یزد زبان',
        'name_en' => 'Yazd Zaban',
        'tagline_fa' => 'انگلیسی را جدی‌تر یاد بگیرید',
        'tagline_en' => 'Take your English further',
    ],

    /*
     * Only keys in this list can be read from the database into public views.
     * Sensitive settings (SMTP passwords, SMS keys, merchant IDs) are never listed here.
     */
    'public_defaults' => [
        'site_name_fa' => 'یزد زبان',
        'site_name_en' => 'Yazd Zaban',
        'site_description' => 'پلتفرم یادگیری انگلیسی برای زبان‌آموزان فارسی‌زبان در سطح‌های B1 تا C2',
        'contact_email' => 'info@yazdzaban.example',
        'contact_phone' => '۰۳۵-۰۰۰۰۰۰۰۰',
        'address' => 'یزد، ایران',
        'social_instagram' => '',
        'social_telegram' => '',
        'social_youtube' => '',
        'social_linkedin' => '',
        'brand_primary' => '#0f5c5c',
        'brand_accent' => '#c05a2e',
        'brand_surface' => '#f6efe3',
        'brand_ink' => '#22303a',
        'default_locale' => 'fa',
        'timezone' => 'Asia/Tehran',
        'seo_title' => 'یزد زبان | یادگیری انگلیسی در سطح‌های B1 تا C2',
        'seo_description' => 'دوره‌های انگلیسی، تمرین تعاملی، لغت و مکالمه آزاد برای فارسی‌زبانان.',
        'footer_note' => 'محتوای نمایشی این نسخه برای توسعه و آزمایش است.',
        'booking_cancellation_hours' => '24',
        'booking_waitlist_enabled' => '1',
        'order_payment_ttl_minutes' => '30',
        'waitlist_payment_deadline_minutes' => '60',
        'community_require_approval' => '1',
        'certificate_disclaimer' => 'گواهی‌های یزد زبان گواهی پایان دوره داخلی هستند و اعتبار رسمی IELTS، TOEFL یا دانشگاهی ندارند.',
        'registration_open' => '1',
        'referral_enabled' => '0',
        'referral_reward_note' => 'پاداش معرفی پس از تأیید مدیر و اولین خرید موفق ثبت می‌شود.',
        'payment_note' => 'پرداخت آنلاین پس از پیکربندی درگاه فعال می‌شود.',
        'feature_courses' => '1',
        'feature_resources' => '1',
        'feature_blog' => '1',
        'feature_discussion' => '1',
        'feature_classes' => '1',
        'feature_placement' => '1',
        'feature_community' => '1',
        'feature_vocabulary' => '1',
        'feature_messaging' => '1',
        'feature_certificates' => '1',
        'feature_newsletter' => '1',
        'feature_referrals' => '0',
        'maintenance_mode' => '0',
    ],

    'features' => [
        'courses', 'resources', 'blog', 'discussion', 'classes', 'placement',
        'community', 'vocabulary', 'messaging', 'certificates', 'newsletter', 'referrals',
    ],

    'otp' => [
        'length' => 6,
        'ttl_seconds' => (int) env('OTP_TTL_SECONDS', 120),
        // Must exceed the SMS HTTP timeout plus database work.
        'lock_seconds' => (int) env('OTP_LOCK_SECONDS', 60),
        'delivery_max_attempts' => 3,
        'delivery_retry_delay_seconds' => 30,
        'max_attempts' => 5,
        'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN', 60),
        'sends_per_hour' => (int) env('OTP_SENDS_PER_HOUR', 5),
        'verify_attempts_per_minute' => 10,
        // A fixed test code is honoured only when APP_ENV is local or testing.
        'dev_code' => env('OTP_DEV_CODE'),
    ],

    'sms' => [
        // null | kavenegar | array (array is for tests only)
        'driver' => env('SMS_DRIVER', 'null'),
        'kavenegar' => [
            'api_key' => env('KAVENEGAR_API_KEY'),
            'sender' => env('KAVENEGAR_SENDER'),
            'base_url' => env('KAVENEGAR_BASE_URL', 'https://api.kavenegar.com/v1'),
        ],
    ],

    'payment' => [
        // unconfigured | zarinpal  (test is forced automatically only in the testing environment)
        'gateway' => env('PAYMENT_GATEWAY', 'unconfigured'),
        // All database prices, orders, discounts and refunds are stored in Toman (IRT).
        'base_currency' => 'IRT',
        'toman_to_rial' => 10,
        // Currency unit sent to the gateway API. Zarinpal REST v4 expects Rial (IRR).
        'currency' => 'IRR',
        'zarinpal' => [
            'merchant_id' => env('ZARINPAL_MERCHANT_ID'),
            'sandbox' => (bool) env('ZARINPAL_SANDBOX', false),
            'callback_url' => env('ZARINPAL_CALLBACK_URL'),
        ],
        // Recoverable verification lease. A crashed callback becomes recoverable after this window.
        'verification_lease_seconds' => (int) env('PAYMENT_VERIFICATION_LEASE_SECONDS', 120),
        'verification_retry_delay_seconds' => (int) env('PAYMENT_VERIFICATION_RETRY_DELAY_SECONDS', 30),
        'verification_max_attempts' => (int) env('PAYMENT_VERIFICATION_MAX_ATTEMPTS', 5),
    ],

    'uploads' => [
        'max_kb' => 10240,
        'image_mimes' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
        'audio_mimes' => ['mp3', 'wav', 'ogg', 'm4a', 'webm'],
        'document_mimes' => ['pdf'],
        'video_mimes' => ['mp4', 'webm'],
        'submission_audio_kb' => 20480,
    ],

    'placement' => [
        // minimum percentage => recommended level, highest first
        'boundaries' => ['C2' => 85, 'C1' => 70, 'B2' => 50, 'B1' => 30, 'A2' => 15, 'A1' => 0],
    ],

    'progress' => [
        // One-time grace on the first report of a cycle. Later reports get no extra grace.
        'grace_seconds' => 5,
    ],
];
