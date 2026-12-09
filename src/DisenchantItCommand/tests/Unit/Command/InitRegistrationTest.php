<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\CommandIt\Application\CommandRegistry;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Registration::class)]
final class InitRegistrationTest extends TestCase
{
    public function testInitRegistersDirectoryArgumentWithoutConfigurationOption(): void
    {
        $registry = new CommandRegistry();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, $useCase): Handler => new Handler($name, $useCase),
        );
        $result = self::createStub(ResultInterface::class);
        $registration->register(
            $registry,
            CommandName::Init,
            static fn (RequestInterface $request): ResultInterface => $result,
        );
        $definition = $registry->definition('init');
        self::assertCount(1, $definition->arguments());
        self::assertSame('dir', $definition->arguments()[0]->name()->toString());
        self::assertCount(1, $definition->options());
        self::assertSame('format', $definition->options()[0]->name()->toString());
        self::assertInstanceOf(Handler::class, ($registry->handlerFactory('init'))());
    }
}
