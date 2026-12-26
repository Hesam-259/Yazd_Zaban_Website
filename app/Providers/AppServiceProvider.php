<?php

namespace App\Providers;

use App\Models\Page;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\KavenegarSmsDriver;
use App\Services\Sms\NullSmsDriver;
use App\Services\Sms\SmsDriver;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsDriver::class, function ($app) {
            if ($app->environment('testing') && config('yazd.sms.driver') === 'array') {
                return new ArraySmsDriver;
            }
            $driver = config('yazd.sms.driver', 'null');
            if ($driver === 'kavenegar') {
                return new KavenegarSmsDriver(
                    (string) config('yazd.sms.kavenegar.api_key'),
                    (string) config('yazd.sms.kavenegar.sender'),
                    (string) config('yazd.sms.kavenegar.base_url'),
                );
            }

            return new NullSmsDriver;
        });
    }

    public function boot(): void
    {
        Paginator::defaultView('pagination.default');
        Paginator::defaultSimpleView('pagination.default');

        View::composer('layouts.app', function ($view) {
            $pages = [];
            $categories = [];
            try {
                $pages = Page::query()->where('is_published', true)->where('show_in_footer', true)->orderBy('position')->get();
            } catch (\Throwable) {
            }
            $view->with('footerPages', $pages);
            $view->with('siteName', site_name());
        });
    }
}
