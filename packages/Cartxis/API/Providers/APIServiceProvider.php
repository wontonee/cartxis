<?php

namespace Cartxis\API\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class APIServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Keep the API package self-contained: register the same Laravel 13
        // named limiter used by throttle:api in the package boot method.
        $this->configureRateLimiting();

        // Load migrations
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        // Load API routes
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');

        // Load config
        $this->publishes([
            __DIR__.'/../Config/api.php' => config_path('cartxis-api.php'),
        ], 'cartxis-api-config');

        $this->mergeConfigFrom(
            __DIR__.'/../Config/api.php',
            'cartxis-api'
        );
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        // Register API helper
        require_once __DIR__.'/../Helpers/ApiResponse.php';
    }

    /**
     * Register the named "api" rate limiter used by authenticated mobile routes.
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
