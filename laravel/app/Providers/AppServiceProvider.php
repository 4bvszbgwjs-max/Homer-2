<?php

declare(strict_types=1);

namespace App\Providers;

use App\Admin\SecurityPolicy;
use App\Http\ApiAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $configuredSecureCookie = config('session.secure');
        config(['session.secure' => SecurityPolicy::secureSessionCookie(
            $configuredSecureCookie === null ? null : filter_var($configuredSecureCookie, FILTER_VALIDATE_BOOLEAN),
            (string) app()->environment(),
        )]);

        RateLimiter::for('signal-api', function (Request $request): Limit {
            $bucket = $request->routeIs('sending.status') ? 'callback' : 'api';
            $authorized = ApiAccess::isAuthorized($request);
            $limit = config('homer.rate_limit_'.($authorized ? $bucket : 'unauthenticated'));
            $access = $authorized ? 'token:'.hash('sha256', (string) $request->bearerToken()) : 'rejected';

            return $limit === 0 ? Limit::none() : Limit::perMinute($limit)->by($bucket.':'.$access.':'.$request->ip());
        });
    }
}
