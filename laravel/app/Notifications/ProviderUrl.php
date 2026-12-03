<?php

declare(strict_types=1);

namespace App\Notifications;

final class ProviderUrl
{
    /**
     * Provider credentials and message bodies must never travel over cleartext HTTP.
     */
    public static function assertSecure(string $url): void
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! is_string($scheme) || strtolower($scheme) !== 'https') {
            throw new DeliveryFailure('insecure_provider_url');
        }
    }
}
