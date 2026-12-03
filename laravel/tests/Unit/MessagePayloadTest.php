<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Notifications\InvalidMessagePayload;
use App\Notifications\MessagePayload;
use PHPUnit\Framework\TestCase;

final class MessagePayloadTest extends TestCase
{
    public function testChannelListIsAccepted(): void
    {
        self::assertSame(['sms', 'email'], MessagePayload::channels('["sms","email"]'));
    }

    public function testMetadataObjectIsAccepted(): void
    {
        self::assertSame(['campaignId' => 42], MessagePayload::metadata('{"campaignId":42}'));
    }

    public function testChannelsMustBeAList(): void
    {
        $this->expectException(InvalidMessagePayload::class);
        $this->expectExceptionMessage('invalid_message_payload_channels');

        MessagePayload::channels('{"sms":true}');
    }

    public function testMetadataMustBeAnObjectOrArray(): void
    {
        $this->expectException(InvalidMessagePayload::class);
        $this->expectExceptionMessage('invalid_message_payload_metadata');

        MessagePayload::metadata('"text"');
    }

    public function testInvalidJsonIsRejected(): void
    {
        $this->expectException(InvalidMessagePayload::class);

        MessagePayload::channels('{');
    }
}
