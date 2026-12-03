<?php

declare(strict_types=1);

namespace App\Notifications;

final class ProviderRetryAfter
{
    public static function seconds(?string $header, ?int $now = null): ?int
    {
        $value = trim((string) $header);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^[0-9]+$/D', $value) === 1) {
            return min(3600, max(1, (int) $value));
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        return min(3600, max(1, $timestamp - ($now ?? time())));
    }
}
