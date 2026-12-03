<?php

declare(strict_types=1);

namespace App\Admin;

final class SecurityPolicy
{
    public static function legacyAdminAllowed(string $environment, bool $explicitlyAllowed): bool
    {
        return $environment !== 'production' || $explicitlyAllowed;
    }

    public static function secureSessionCookie(?bool $configured, string $environment): bool
    {
        return $configured ?? $environment === 'production';
    }
}
