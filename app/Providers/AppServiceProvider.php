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
        $this->configureRateLimiting();
    }

    /**
     * Define the named "api" limiter used by throttle:api.
     *
     * Laravel 13 documents this in AppServiceProvider::boot() so it is
     * registered even when routes are cached.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $guestLimit = (int) config('cartxis-api.rate_limits.guest', 60);
            $authLimit = (int) config('cartxis-api.rate_limits.authenticated', 300);

            return $request->user()
                ? Limit::perMinute($authLimit)->by($request->user()->id)
                : Limit::perMinute($guestLimit)->by($request->ip());
        });
    }
}
