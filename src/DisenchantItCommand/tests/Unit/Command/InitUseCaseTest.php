<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use Exception;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\InitRequestInterface;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\InitDirectory;
use ItPack\DisenchantItCommand\Command\UseCase\InitRequestValidator;
use ItPack\DisenchantItCommand\Command\UseCase\InitUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitUseCase::class)]
#[CoversClass(InitDirectory::class)]
#[CoversClass(InitRequestValidator::class)]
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
        $useCase = new ConfigurationUseCase($resolver, '/tmp', resultFactory: new ResultFactory('json'));
        self::assertSame(Status::Success, $useCase($request)->status);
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
            new ResultFactory('text'),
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
            new ResultFactory('text'),
        )($request);
    }

    public function testInitRequestRejectsConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Init, config: 'ignored.json');
    }

    /** @return iterable<string, array{?string, ?string, ?string, bool}> */
    /* @param ?string $workingDirectory
     * @param ?string $directory
     * @param ?string $expectedWrittenDirectory
     * @param bool $expectsWrite
     */
    public static function initDirectoryContainmentCases(): iterable
    {
        yield 'root accepts absolute child' => ['/work', '/work/sub', '/work/sub', true];
        yield 'root accepts relative child' => ['/work', 'sub', '/work/sub', true];
        yield 'relative parent rejected' => ['/work', '../outside', null, false];
        yield 'relative working directory rejected' => ['work', 'sub', null, false];
        yield 'root rejects sibling' => ['/work', '/work-other', null, false];
        yield 'root slash accepts absolute child' => ['/', '/tmp', '/tmp', true];
        yield 'trailing slash root accepts child' => ['/work/', '/work/sub', '/work/sub', true];
        yield 'empty directory rejected' => ['/work', '', null, false];
        yield 'dot dot rejected' => ['/work', '/work/../etc', null, false];
        yield 'missing root is not bypassed' => ['', '/tmp', null, false];
    }

    #[DataProvider('initDirectoryContainmentCases')]
    #[CodeceptionDataProvider('initDirectoryContainmentCases')]
    public function testInitDirectoryContainment(
        ?string $workingDirectory,
        ?string $directory,
        ?string $expectedWrittenDirectory,
        bool $expectsWrite,
    ): void {
        $originalCwd = getcwd();
        if ($originalCwd === false) {
            $originalCwd = '/';
        }
        try {
            chdir('/usr');
            $request = new Request(CommandName::Init, directory: $directory);
            $writer = $this->createMock(InitialConfigurationWriterInterface::class);
            if ($expectsWrite) {
                $writer->expects($this->once())->method('write')->with($expectedWrittenDirectory);
            } else {
                $writer->expects($this->never())->method('write');
            }
            $result = new InitUseCase(
                $writer,
                $workingDirectory ?? '',
                new ResultFactory('text'),
            )($request);
            self::assertSame($expectsWrite ? Status::Success : Status::Invalid, $result->status);
            if (!$expectsWrite) {
                self::assertSame([DiagnosticCode::PathInvalid], array_map(
                    static fn (mixed $diagnostic): mixed => $diagnostic->code,
                    $result->diagnostics,
                ));
            }
        } finally {
            chdir($originalCwd);
        }
    }

    public function testInitWriterFailureReportsConfigWrite(): void
    {
        $request = new Request(CommandName::Init, directory: '/tmp');
        $writer = $this->createMock(InitialConfigurationWriterInterface::class);
        $writer->method('write')->willThrowException(new Exception('disk error'));
        $result = new InitUseCase(
            $writer,
            '/tmp',
            new ResultFactory('text'),
        )($request);
        self::assertSame(Status::Failed, $result->status);
        self::assertSame([DiagnosticCode::ConfigWrite], array_map(
            static fn (mixed $diagnostic): mixed => $diagnostic->code,
            $result->diagnostics,
        ));
    }
}
