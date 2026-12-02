<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\Contract\Command\OptionInterface;
use ItPack\CommandIt\SDK\CommandBuilder;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(Registration::class)]
#[CoversClass(Request::class)]
final class ExcludeOptionTest extends TestCase
{
    public function testDetect(): void
    {
        $this->assertMetadataAndFakeDispatch(CommandName::Detect);
    }

    public function testCheck(): void
    {
        $this->assertMetadataAndFakeDispatch(CommandName::Check);
    }

    public function testFix(): void
    {
        $this->assertMetadataAndFakeDispatch(CommandName::Fix);
    }

    private function assertMetadataAndFakeDispatch(CommandName $name): void
    {
        $bus = CommandItFactory::create();
        $received = null;
        $this->registration()
            ->register(
                $bus->registry(),
                $name,
                static function (RequestInterface $request) use (&$received): Result {
                    $received = $request;
                    return new Result($request->command, Status::Success, true);
                },
            );
        $definition = $bus->registry()->definition($name->value);
        $options = array_values(
            array_filter(
                $definition->options(),
                static fn (OptionInterface $option): bool => $option->name()->toString() === 'exclude',
            ),
        );
        self::assertCount(1, $options);
        self::assertSame('string[]', $options[0]->type());
        self::assertNull($options[0]->defaultValue());

        $request = new Request($name, excludes: ['vendor', 'generated']);
        $bus->dispatch(new CommandBuilder()->definition($definition)->payload($request)->build());
        self::assertSame($request, $received);
        self::assertSame(['vendor', 'generated'], $received->excludes);
    }

    public function testAbsentAndEmptyAreDistinctInSerialization(): void
    {
        self::assertNull(new Request(CommandName::Detect)->jsonSerialize()['excludes']);
        self::assertSame([], new Request(CommandName::Detect, excludes: [])->jsonSerialize()['excludes']);
    }

    public function testConfigValidateRejectsExcludes(): void
    {
        $this->assertConfigRejectsExcludes(CommandName::ConfigValidate);
    }

    public function testConfigExplainRejectsExcludes(): void
    {
        $this->assertConfigRejectsExcludes(CommandName::ConfigExplain);
    }

    private function assertConfigRejectsExcludes(CommandName $name): void
    {
        $bus = CommandItFactory::create();
        $this->registration()
            ->register(
                $bus->registry(),
                $name,
                static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
            );
        $options = array_filter(
            $bus->registry()->definition($name->value)->options(),
            static fn (OptionInterface $option): bool => $option->name()->toString() === 'exclude',
        );
        self::assertSame([], $options);
        $this->expectException(InvalidArgumentException::class);
        new Request($name, excludes: []);
    }

    public function testAssociativeExcludesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReflectionClass(Request::class)->newInstanceArgs(
            [CommandName::Detect, null, null, null, ['key' => 'value']],
        );
    }

    public function testNonStringExcludesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReflectionClass(Request::class)->newInstanceArgs([CommandName::Detect, null, null, null, [123]]);
    }

    private function registration(): Registration
    {
        return new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
    }
}
