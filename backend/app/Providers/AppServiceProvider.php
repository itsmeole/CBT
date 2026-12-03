<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pesan validasi berbahasa Indonesia (lang/id), tidak bergantung pada APP_LOCALE di server.
        app()->setLocale('id');
        app()->setFallbackLocale('id');

        // FR-BE-02: maks 5 percobaan per menit per username + IP.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(strtolower((string) $request->input('username')).'|'.$request->ip()));

        RateLimiter::for('exam-lock', fn (Request $request) => Limit::perMinute(60)
            ->by('exam-lock|'.($request->user()?->id ?? $request->ip())));
    }
}
