<?php

namespace App\Providers;

use App\Support\MerchantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        RateLimiter::for('usage', fn (Request $request) => Limit::perMinute(config('billing.usage_rate_limit_per_minute'))
            ->by('merchant:'.$request->attributes->get(MerchantContext::class)->id));
    }
}
