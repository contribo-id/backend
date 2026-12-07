<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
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
        // Menangkap query N+1 saat development dan test.
        Model::preventLazyLoading(! $this->app->isProduction());

        RateLimiter::for('api', fn (Request $request) => $request->user()
            ? Limit::perMinute(120)->by('u:'.$request->user()->id)
            : Limit::perMinute(60)->by('ip:'.$request->ip()));
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('claim', fn (Request $request) => Limit::perHour(10)->by('u:'.$request->user()->id));
        RateLimiter::for('post', fn (Request $request) => Limit::perMinute(10)->by('u:'.$request->user()->id));
        RateLimiter::for('webhook', fn () => Limit::perMinute(300)->by('github-webhook'));
    }
}
