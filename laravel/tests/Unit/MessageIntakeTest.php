<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Notifications\MessageIntake;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidatorFactory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class MessageIntakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        $translator = new Translator(new ArrayLoader, 'en');
        $container->instance('translator', $translator);
        $container->instance('validator', new ValidatorFactory($translator, $container));
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testMetadataSizeIsBounded(): void
    {
        $this->expectException(ValidationException::class);

        MessageIntake::validateMetadata(['metadata' => ['blob' => str_repeat('x', 65_537)]]);
    }

    public function testMetadataDepthIsBounded(): void
    {
        $metadata = ['value' => true];
        for ($i = 0; $i < 11; $i++) {
            $metadata = ['next' => $metadata];
        }

        $this->expectException(ValidationException::class);

        MessageIntake::validateMetadata(['metadata' => $metadata]);
    }

    public function testTagsAreBounded(): void
    {
        self::assertSame('string|max:100', MessageIntake::rules()['tags.*']);
    }
}
