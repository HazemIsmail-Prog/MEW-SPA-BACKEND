<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        RateLimiter::for('auth', function (Request $request): Limit {
            $identifier = (string) ($request->input('username') ?? $request->input('email') ?? '');

            return Limit::perMinute(5)->by(Str::lower($identifier).'|'.$request->ip());
        });

        Model::preventLazyLoading(! $this->app->isProduction());
    }
}
