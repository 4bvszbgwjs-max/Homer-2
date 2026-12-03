<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class ProviderCircuitBreaker
{
    public function isOpen(string $channel): bool
    {
        return Cache::has($this->key('open', $channel));
    }

    public function retryAt(string $channel): ?CarbonImmutable
    {
        $until = Cache::get($this->key('open', $channel));

        return is_numeric($until) ? CarbonImmutable::createFromTimestamp((int) $until) : null;
    }

    public function failure(string $channel): void
    {
        $threshold = max(1, (int) config('homer.provider_breaker_threshold', 5));
        $cooldown = max(1, (int) config('homer.provider_breaker_cooldown', 60));
        $failures = $this->key('failures', $channel);
        $count = (int) Cache::get($failures, 0) + 1;
        Cache::put($failures, $count, $cooldown);
        if ($count >= $threshold) {
            Cache::put($this->key('open', $channel), now()->addSeconds($cooldown)->getTimestamp(), $cooldown);
        }
    }

    public function success(string $channel): void
    {
        Cache::forget($this->key('failures', $channel));
        Cache::forget($this->key('open', $channel));
    }

    private function key(string $kind, string $channel): string
    {
        return 'homer:breaker:'.$kind.':'.$channel;
    }
}
