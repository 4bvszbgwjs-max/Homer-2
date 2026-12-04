<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Admin\AdminSessionPolicy;
use PHPUnit\Framework\TestCase;

final class AdminSessionPolicyTest extends TestCase
{
    public function testSessionWithMissingTimestampsIsExpired(): void
    {
        self::assertTrue(AdminSessionPolicy::expired([], 1000, 60, 600));
    }

    public function testIdleSessionIsExpired(): void
    {
        self::assertTrue(AdminSessionPolicy::expired(
            ['createdAt' => 100, 'lastActivity' => 200],
            300,
            60,
            600,
        ));
    }

    public function testAbsoluteLifetimeWinsEvenWithRecentActivity(): void
    {
        self::assertTrue(AdminSessionPolicy::expired(
            ['createdAt' => 100, 'lastActivity' => 650],
            800,
            600,
            600,
        ));
    }

    public function testActiveSessionIsAllowed(): void
    {
        self::assertFalse(AdminSessionPolicy::expired(
            ['createdAt' => 100, 'lastActivity' => 900],
            950,
            60,
            1000,
        ));
    }
}
