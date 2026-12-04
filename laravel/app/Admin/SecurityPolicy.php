<?php

declare(strict_types=1);

namespace App\Admin;

final class SecurityPolicy
{
    public static function legacyAdminAllowed(string $environment, bool $explicitlyAllowed): bool
    {
        // The shared legacy password is a development bootstrap only. A production
        // deployment must use a personal administrator account.
        return $environment !== 'production';
    }

    public static function secureSessionCookie(?bool $configured, string $environment): bool
    {
        return $configured ?? $environment === 'production';
    }
}
