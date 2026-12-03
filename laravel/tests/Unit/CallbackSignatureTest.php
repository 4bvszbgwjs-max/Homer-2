<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\CallbackSignature;
use PHPUnit\Framework\TestCase;

final class CallbackSignatureTest extends TestCase
{
    public function testExpectedSignatureIsHmacSha256(): void
    {
        $signature = CallbackSignature::expected('fixture-secret', '1700000000', '{"items":[]}');

        self::assertSame(
            'sha256='.hash_hmac('sha256', '1700000000.{"items":[]}', 'fixture-secret'),
            $signature,
        );
    }

    public function testValidSignatureIsAccepted(): void
    {
        $signature = CallbackSignature::expected('fixture-secret', '1700000000', '{"items":[]}');

        self::assertTrue(CallbackSignature::verify(
            'fixture-secret',
            '1700000000',
            '{"items":[]}',
            $signature,
            1_700_000_010,
        ));
    }

    public function testTamperedBodyIsRejected(): void
    {
        $signature = CallbackSignature::expected('fixture-secret', '1700000000', '{"items":[]}');

        self::assertFalse(CallbackSignature::verify(
            'fixture-secret',
            '1700000000',
            '{"items":[]}x',
            $signature,
            1_700_000_010,
        ));
    }

    public function testStaleTimestampIsRejected(): void
    {
        $signature = CallbackSignature::expected('fixture-secret', '1700000000', '{"items":[]}');

        self::assertFalse(CallbackSignature::verify(
            'fixture-secret',
            '1700000000',
            '{"items":[]}',
            $signature,
            1_700_000_400,
        ));
    }
}
