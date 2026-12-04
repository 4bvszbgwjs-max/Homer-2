<?php

declare(strict_types=1);

namespace App\Providers;

use App\Admin\ConfigurationGuard;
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
        ConfigurationGuard::validate([
            'api_token' => config('homer.api_token'),
            'callback_api_token' => config('homer.callback_api_token'),
            'callback_secret' => config('homer.callback_secret'),
            'session_secure' => config('session.secure'),
        ], app()->environment() === 'production');

        RateLimiter::for('signal-api', function (Request $request): Limit {
            $bucket = $request->routeIs('sending.status') ? 'callback' : 'api';
            $authorized = ApiAccess::isAuthorized($request);
            $limit = config('homer.rate_limit_'.($authorized ? $bucket : 'unauthenticated'));
            $access = $authorized ? 'token:'.hash('sha256', (string) $request->bearerToken()) : 'rejected';

            return $limit === 0 ? Limit::none() : Limit::perMinute($limit)->by($bucket.':'.$access.':'.$request->ip());
        });
        RateLimiter::for('admin-export', function (Request $request): Limit {
            $limit = max(0, (int) config('homer.admin_export_rate_limit', 10));

            return $limit === 0
                ? Limit::none()
                : Limit::perMinute($limit)->by('admin-export:'.$request->session()->getId());
        });
    }
}
