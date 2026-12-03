<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Notifications\ProviderRetryAfter;
use PHPUnit\Framework\TestCase;

final class ProviderRetryAfterTest extends TestCase
{
    public function testNumericHeaderIsParsed(): void
    {
        self::assertSame(120, ProviderRetryAfter::seconds('120'));
    }

    public function testHeaderIsCappedAtOneHour(): void
    {
        self::assertSame(3600, ProviderRetryAfter::seconds('99999'));
    }

    public function testHttpDateIsParsed(): void
    {
        self::assertSame(60, ProviderRetryAfter::seconds(
            gmdate('D, d M Y H:i:s \G\M\T', 1_700_000_060),
            1_700_000_000,
        ));
    }

    public function testInvalidHeaderIsIgnored(): void
    {
        self::assertNull(ProviderRetryAfter::seconds('not-a-date'));
    }
}
