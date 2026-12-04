<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Api\ApiClientIdentity;
use PHPUnit\Framework\TestCase;

final class ApiClientIdentityTest extends TestCase
{
    public function testReadOnlyClientCannotWrite(): void
    {
        $client = new ApiClientIdentity(1, 'reader', ['read']);
        self::assertTrue($client->allows('read'));
        self::assertFalse($client->allows('write'));
    }

    public function testWildcardAllowsEveryScope(): void
    {
        $client = new ApiClientIdentity(1, 'legacy', ['*']);
        self::assertTrue($client->allows('read'));
        self::assertTrue($client->allows('write'));
    }

    public function testActorNameIsBounded(): void
    {
        $client = new ApiClientIdentity(1, str_repeat('a', 100), ['read']);
        self::assertLessThanOrEqual(64, strlen($client->actor()));
    }
}
