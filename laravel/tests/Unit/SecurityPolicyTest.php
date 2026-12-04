<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Admin\SecurityPolicy;
use PHPUnit\Framework\TestCase;

final class SecurityPolicyTest extends TestCase
{
    public function testLegacyAdminIsDeniedInProduction(): void
    {
        self::assertFalse(SecurityPolicy::legacyAdminAllowed('production', false));
    }

    public function testLegacyAdminCannotBeEnabledInProduction(): void
    {
        self::assertFalse(SecurityPolicy::legacyAdminAllowed('production', true));
    }

    public function testLegacyAdminRemainsAvailableLocally(): void
    {
        self::assertTrue(SecurityPolicy::legacyAdminAllowed('local', false));
    }

    public function testSecureCookieDefaultsOnInProduction(): void
    {
        self::assertTrue(SecurityPolicy::secureSessionCookie(null, 'production'));
    }

    public function testExplicitInsecureCookieIsPreserved(): void
    {
        self::assertFalse(SecurityPolicy::secureSessionCookie(false, 'production'));
    }
}
