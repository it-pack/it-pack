<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Command\InitRequestInterface;
use ItPack\DisenchantItCommand\Command\InitUseCase;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\RequestInterface;
use ItPack\DisenchantItCommand\Command\ResultFactory;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitUseCase::class)]
final class InitUseCaseTest extends TestCase
{
    public function testExistingCustomRequestWorksForConfiguration(): void
    {
        $request = new class () implements RequestInterface {
            public CommandName $command { get => CommandName::ConfigValidate; }

            public ?array $paths { get => null; }

            public ?string $config { get => null; }

            public ?bool $dryRun { get => null; }

            public ?array $excludes { get => null; }

            public ?string $format { get => null; }
        };
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => ['output' => ['format' => 'json']],
            'origins' => [],
        ]);
        self::assertSame(Status::Success, new ConfigurationUseCase($resolver, '/tmp')($request)->status);
    }

    public function testInitRejectsGenericRequest(): void
    {
        $request = new class () implements RequestInterface {
            public CommandName $command { get => CommandName::Init; }

            public ?array $paths { get => null; }

            public ?string $config { get => null; }

            public ?bool $dryRun { get => null; }

            public ?array $excludes { get => null; }

            public ?string $format { get => null; }
        };
        $writer = $this->createMock(InitialConfigurationWriterInterface::class);
        $writer->expects($this->never())->method('write');
        $this->expectException(InvalidArgumentException::class);
        new InitUseCase(
            $writer,
            '/tmp',
            new ResultFactory(),
        )($request);
    }

    /** @return iterable<string, array{?array<int, string>, ?string, ?bool, ?array<int, string>, ?string}> */
    public static function unsupportedFields(): iterable
    {
        yield 'config' => [null, 'ignored.json', null, null, null];
        yield 'paths' => [['src'], null, null, null, null];
        yield 'empty paths' => [[], null, null, null, null];
        yield 'excludes' => [null, null, null, ['vendor'], null];
        yield 'empty excludes' => [null, null, null, [], null];
        yield 'dry run true' => [null, null, true, null, null];
        yield 'dry run false' => [null, null, false, null, null];
        yield 'invalid format' => [null, null, null, null, 'xml'];
    }

    /** @param ?list<string> $paths
     * @param ?list<string> $excludes
     */
    #[DataProvider('unsupportedFields')]
    #[CodeceptionDataProvider('unsupportedFields')]
    public function testInitRejectsUnsupportedCustomRequestFields(
        ?array $paths,
        ?string $config,
        ?bool $dryRun,
        ?array $excludes,
        ?string $format,
    ): void {
        $request = new class ($paths, $config, $dryRun, $excludes, $format) implements InitRequestInterface {
            public CommandName $command { get => CommandName::Init; }

            public ?string $directory { get => null; }

            /** @param ?list<string> $paths
             * @param ?list<string> $excludes
             */
            public function __construct(
                public ?array $paths,
                public ?string $config,
                public ?bool $dryRun,
                public ?array $excludes,
                public ?string $format,
            ) {
            }
        };
        $writer = $this->createMock(InitialConfigurationWriterInterface::class);
        $writer->expects($this->never())->method('write');
        $this->expectException(InvalidArgumentException::class);
        new InitUseCase(
            $writer,
            '/tmp',
            new ResultFactory(),
        )($request);
    }

    public function testInitRequestRejectsConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Init, config: 'ignored.json');
    }
}
