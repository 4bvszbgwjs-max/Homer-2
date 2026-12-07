<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Notifications\DeliveryFailure;
use App\Notifications\ProviderDestination;
use App\Notifications\SensitiveData;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SensitiveDataTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $key = random_bytes(32);
        $this->container = new Container;
        $this->container->instance('config', new Repository([
            'app' => ['key' => 'base64:'.base64_encode($key)],
        ]));
        $this->container->instance('encrypter', new Encrypter($key, 'AES-256-CBC'));
        Container::setInstance($this->container);
        Facade::setFacadeApplication($this->container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testDeterministicEncryptionSupportsExactLookupWithoutPlaintext(): void
    {
        $plain = '+7 (999) 123-45-67';
        $first = SensitiveData::encryptDeterministic($plain);
        $second = SensitiveData::encryptDeterministic($plain);

        self::assertNotNull($first);
        self::assertSame($first, $second);
        self::assertStringNotContainsString($plain, $first);
        self::assertSame($plain, SensitiveData::decrypt($first));
    }

    public function testRandomEncryptionHidesEqualContent(): void
    {
        $first = SensitiveData::encrypt('same message');
        $second = SensitiveData::encrypt('same message');

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first, $second);
        self::assertSame('same message', SensitiveData::decrypt($first));
        self::assertSame('same message', SensitiveData::decrypt($second));
    }

    public function testLegacyPlaintextIsReadableDuringMigration(): void
    {
        self::assertSame('legacy value', SensitiveData::decrypt('legacy value'));
    }

    public function testCorruptedCiphertextIsRejected(): void
    {
        $this->expectException(RuntimeException::class);

        SensitiveData::decrypt('encd:v1:not-base64');
    }

    public function testPrefixShapedPlaintextIsEncryptedInsteadOfTrusted(): void
    {
        foreach (['enc:v1:not-a-ciphertext', 'encd:v1:not-base64'] as $plain) {
            $encrypted = SensitiveData::encrypt($plain);

            self::assertIsString($encrypted);
            self::assertNotSame($plain, $encrypted);
            self::assertTrue(SensitiveData::isEncrypted($encrypted));
            self::assertSame($plain, SensitiveData::decrypt($encrypted));
        }
    }

    public function testDeterministicEncryptionDoesNotTrustRandomPrefix(): void
    {
        $plain = 'enc:v1:not-a-ciphertext';
        $encrypted = SensitiveData::encryptDeterministic($plain);

        self::assertIsString($encrypted);
        self::assertNotSame($plain, $encrypted);
        self::assertStringStartsWith('encd:v1:', $encrypted);
        self::assertSame($plain, SensitiveData::decrypt($encrypted));
    }

    public function testRecipientAndMessageFieldsAreEncryptedAsAWhole(): void
    {
        $recipient = SensitiveData::encryptRecipientFields([
            'phone' => '+79990000000',
            'email' => 'person@example.invalid',
            'name' => 'Sensitive Name',
            'applicationFirebaseToken' => 'push-token',
        ]);
        $message = SensitiveData::encryptMessageFields([
            'subject' => 'Private subject',
            'recipientId' => '+79990000000',
            'content' => 'Private body',
            'metadata' => '{"secret":"value"}',
        ]);

        foreach ($recipient as $value) {
            self::assertIsString($value);
            self::assertTrue(SensitiveData::isEncrypted($value));
        }
        foreach ($message as $value) {
            self::assertIsString($value);
            self::assertTrue(SensitiveData::isEncrypted($value));
        }
        self::assertSame('Private body', SensitiveData::decrypt($message['content']));
    }

    public function testProviderDestinationsRejectControlCharacters(): void
    {
        self::assertSame('user@example.invalid', ProviderDestination::email('user@example.invalid'));
        self::assertSame('@channel_name', ProviderDestination::telegram('@channel_name'));
        self::assertSame('+79990000000', ProviderDestination::phone('+79990000000'));
        self::assertSame('Subject', ProviderDestination::subject('Subject'));

        foreach ([
            fn () => ProviderDestination::email("user@example.invalid\r\nBcc: victim@example.invalid"),
            fn () => ProviderDestination::subject("Subject\r\nBcc: victim@example.invalid"),
            fn () => ProviderDestination::telegram("123\n456"),
            fn () => ProviderDestination::phone("+7\0"),
        ] as $call) {
            try {
                $call();
                self::fail('A control character was accepted.');
            } catch (DeliveryFailure) {
                self::assertTrue(true);
            }
        }
    }
}
