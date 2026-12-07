<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip() ?: 'unknown');
        });

        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(120)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        RateLimiter::for('generate', function (Request $request): Limit {
            return Limit::perMinute(30)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });

        RateLimiter::for('topup', function (Request $request): Limit {
            return Limit::perHour(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'));
        });
    }
}
