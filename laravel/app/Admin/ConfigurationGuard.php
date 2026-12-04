<?php

declare(strict_types=1);

namespace App\Admin;

use RuntimeException;

final class ConfigurationGuard
{
    /**
     * Production must fail closed when a security-critical value is absent.
     * Local and test environments may intentionally run without external secrets.
     *
     * @param array<string, mixed> $config
     */
    public static function validate(array $config, bool $production): void
    {
        if (! $production) {
            return;
        }

        foreach ([
            'api_token' => 'HOMER_API_TOKEN',
            'callback_api_token' => 'HOMER_CALLBACK_API_TOKEN',
            'callback_secret' => 'HOMER_CALLBACK_SECRET',
        ] as $key => $environment) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new RuntimeException($environment.' must be set in production.');
            }
        }

        if (hash_equals((string) $config['api_token'], (string) $config['callback_api_token'])) {
            throw new RuntimeException('HOMER_CALLBACK_API_TOKEN must differ from HOMER_API_TOKEN.');
        }

        if (($config['session_secure'] ?? false) !== true) {
            throw new RuntimeException('SESSION_SECURE_COOKIE must be true in production.');
        }
    }
}
