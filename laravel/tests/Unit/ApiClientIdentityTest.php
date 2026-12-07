<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Api\ApiClientIdentity;
use PHPUnit\Framework\TestCase;

final class ApiClientIdentityTest extends TestCase
{
    public function testReadOnlyClientCannotWrite(): void
    {
        $client = new ApiClientIdentity(1, 'reader', ['messages:read']);
        self::assertTrue($client->allows('messages:read'));
        self::assertFalse($client->allows('messages:write'));
        self::assertFalse($client->allows('channels:admin'));
    }

    public function testLegacyWildcardIsNotAcceptedByADatabaseClient(): void
    {
        $client = new ApiClientIdentity(1, 'reader', ['*']);
        self::assertFalse($client->allows('messages:read'));
        self::assertFalse($client->allows('messages:write'));
    }

    public function testActorNameIsBounded(): void
    {
        $client = new ApiClientIdentity(1, str_repeat('a', 100), ['read']);
        self::assertLessThanOrEqual(64, strlen($client->actor()));
    }
}
