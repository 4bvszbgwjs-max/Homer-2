<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\CallbackStatus;
use PHPUnit\Framework\TestCase;

final class CallbackStatusTest extends TestCase
{
    public function testLegacySendingAliasMapsToSent(): void
    {
        self::assertSame(3, CallbackStatus::map('sending'));
    }

    public function testKnownStatusesAreMapped(): void
    {
        self::assertSame(7, CallbackStatus::map('delivered'));
        self::assertSame(8, CallbackStatus::map('READ'));
    }

    public function testUnknownStatusIsRejected(): void
    {
        self::assertNull(CallbackStatus::map('bogus'));
    }
}
