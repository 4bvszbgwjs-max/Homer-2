<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Admin\ConfigurationGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfigurationGuardTest extends TestCase
{
    public function testProductionRequiresCallbackSecret(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HOMER_CALLBACK_SECRET');

        ConfigurationGuard::validate($this->validProductionConfig([
            'callback_secret' => '',
        ]), true);
    }

    public function testProductionRequiresDistinctTokens(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must differ');

        ConfigurationGuard::validate($this->validProductionConfig([
            'callback_api_token' => 'api-token',
        ]), true);
    }

    public function testProductionRequiresSecureSessionCookie(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SESSION_SECURE_COOKIE');

        ConfigurationGuard::validate($this->validProductionConfig([
            'session_secure' => false,
        ]), true);
    }

    public function testNonProductionConfigurationIsNotBlocked(): void
    {
        ConfigurationGuard::validate([], false);
        self::assertTrue(true);
    }

    public function testValidProductionConfigurationPasses(): void
    {
        ConfigurationGuard::validate($this->validProductionConfig(), true);
        self::assertTrue(true);
    }

    /** @return array<string, mixed> */
    private function validProductionConfig(array $overrides = []): array
    {
        return [
            'api_token' => 'api-token',
            'callback_api_token' => 'callback-token',
            'callback_secret' => 'callback-secret',
            'session_secure' => true,
            ...$overrides,
        ];
    }
}
