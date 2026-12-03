<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\CommandIt\Adapter\Common\RandomIdentifierGenerator;
use ItPack\CommandIt\Adapter\Common\SystemClock;
use ItPack\CommandIt\Adapter\Context\AmbientContextStorage;
use ItPack\CommandIt\Adapter\Memory\InMemoryCommandExecutionStorage;
use ItPack\CommandIt\Adapter\Reporting\CollectingExecutionReporter;
use ItPack\CommandIt\Application\CommandExecutionCoordinator;
use ItPack\CommandIt\Application\CommandExecutor;
use ItPack\CommandIt\Application\CommandRegistry;
use ItPack\CommandIt\Application\HandlerResolver;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Domain\Command;
use ItPack\CommandIt\Domain\CommandInput;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\ChangeInterface;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\FindingInterface;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Tests\Support\ConsoleProcess;

final class ConsoleProjectionTest extends TestCase
{
    private const string BIN  = __DIR__ . '/../../bin/disenchant';

    private const string CONSOLE  = __DIR__ . '/../Support/Fixtures/console.php';

    /**
     * @param array<string, mixed> $input
     * @param ?list<string> $paths
     * @param ?list<string> $excludes
     */
    #[DataProvider('presenceCases')]
    #[CodeceptionDataProvider('presenceCases')]
    public function testConsolePreservesConfigurationInputPresence(
        array $input,
        ?array $paths,
        ?string $config,
        ?bool $dryRun,
        ?array $excludes,
    ): void {
        $seen = null;
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Fix,
            static function (RequestInterface $request) use (&$seen): Result {
                $seen = $request;

                return new Result($request->command, Status::Success, true);
            },
        );
        $tester = new ApplicationTester($this->application($registry, $this->bus($registry)));

        self::assertSame(0, $tester->run(['command' => 'fix', ...$input], ['capture_stderr_separately' => true]));
        self::assertInstanceOf(Request::class, $seen);
        self::assertSame($paths, $seen->paths);
        self::assertSame($config, $seen->config);
        self::assertSame($dryRun, $seen->dryRun);
        self::assertSame($excludes, $seen->excludes);
    }

    /** @return iterable<string, array{array<string, mixed>, ?list<string>, ?string, ?bool, ?list<string>}> */
    public static function presenceCases(): iterable
    {
        yield 'omitted' => [[], null, null, null, null];
        yield 'explicit false' => [['--dry-run' => false], null, null, false, null];
        yield 'explicit true' => [['--dry-run' => true], null, null, true, null];
        yield 'empty config' => [['--config' => ''], null, '', null, null];
        yield 'paths and exclusions' => [
            ['paths' => ['src', 'tests'], '--exclude' => ['vendor', 'generated']],
            ['src', 'tests'], null, null, ['vendor', 'generated'],
        ];
    }

    public function testConsoleAndProgrammaticDispatchShareUseCase(): void
    {
        $seen = [];
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static function (RequestInterface $request) use (&$seen): Result {
                $seen[] = $request;

                return new Result($request->command, Status::Success, true, outputFormat: 'json');
            },
        );
        $bus = $this->bus($registry);
        $definition = $registry->definition('detect');
        $direct = $bus->dispatch(new Command(
            $definition->name(),
            new CommandInput(),
            new Request(CommandName::Detect, ['-source.php'], 'config.json', excludes: ['first', 'second']),
        ));
        $tester = new ApplicationTester($this->application($registry, $bus));
        self::assertSame(0, $tester->run(
            [
                'command' => 'detect', 'paths' => ['-source.php'], '--config' => 'config.json',
                '--exclude' => ['first', 'second'],
            ],
            ['capture_stderr_separately' => true],
        ));
        self::assertEquals($seen[0], $seen[1]);
        $result = $direct->payload();
        self::assertInstanceOf(Result::class, $result);
        $expected = $result->jsonSerialize();
        unset($expected['diagnostics']);
        self::assertSame($expected, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('', $tester->getErrorOutput());
    }

    #[DataProvider('renderingFormats')]
    #[CodeceptionDataProvider('renderingFormats')]
    public function testAlternateResultIsRenderableThroughBothDispatchPaths(string $format): void
    {
        $base = new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            counts: ['files' => 1],
            diagnostics: [new Diagnostic(DiagnosticCode::Internal)],
            findings: [new Finding('src/File.php')],
            outputFormat: $format,
        );
        $alternate = new class ($base) implements ResultInterface {
            public CommandName $command { get => $this->base->command; }

            public Status $status { get => $this->base->status; }

            public bool $complete { get => $this->base->complete; }

            public string $outputFormat { get => $this->base->outputFormat; }

            /** @var array<string, int> */
            public array $counts { get => $this->base->counts; }

            /** @var list<DiagnosticInterface> */
            public array $diagnostics { get => $this->base->diagnostics; }

            /** @var list<FindingInterface> */
            public array $findings { get => $this->base->findings; }

            /** @var list<ChangeInterface> */
            public array $changes { get => $this->base->changes; }

            public ?ConfigurationExplanationInterface $configuration { get => $this->base->configuration; }

            public VerificationStatus $verification { get => $this->base->verification; }

            public ApplicationStatus $application { get => $this->base->application; }

            public function __construct(private readonly Result $base)
            {
            }

            public function jsonSerialize(): array
            {
                return $this->base->jsonSerialize();
            }
        };
        $useCase = new readonly class ($alternate) implements UseCaseInterface {
            public function __construct(private ResultInterface $result)
            {
            }

            public function __invoke(RequestInterface $request): ResultInterface
            {
                return $this->result;
            }
        };
        $registry = new CommandRegistry();
        $this->registration()->register($registry, CommandName::Detect, $useCase);
        $bus = $this->bus($registry);
        $direct = $bus->dispatch(new Command(
            $registry->definition('detect')->name(),
            new CommandInput(),
            new Request(CommandName::Detect),
        ));
        self::assertSame($alternate, $direct->payload());
        $tester = new ApplicationTester($this->application($registry, $bus));
        self::assertSame(3, $tester->run(['command' => 'detect'], ['capture_stderr_separately' => true]));
        self::assertSame("An unexpected error occurred.\n", $tester->getErrorOutput());
        if ($format === 'json') {
            $expected = $base->jsonSerialize();
            unset($expected['diagnostics']);
            self::assertEquals(
                json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
            );
        } else {
            self::assertStringContainsString("detect: failed\nfiles: 1\n", $tester->getDisplay());
            self::assertStringContainsString('src/File.php', $tester->getDisplay());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function renderingFormats(): iterable
    {
        yield 'json' => ['json'];
        yield 'text' => ['text'];
    }

    public function testRealExecutableProvidesVersionWithoutConfiguration(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::BIN, '--version'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process));
        self::assertStringContainsString('DisenchantIt', $stdout);
        self::assertSame('', $stderr);
    }

    public function testRealExecutableCheckIsReadOnlyAndReportsCleanSource(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-check-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root));
        $source = $root . '/clean.php';
        $contents = '<?php class Clean { public function value(): int { return 1; } }';
        self::assertNotFalse(file_put_contents($source, $contents));
        try {
            [$code, $stdout, $stderr] = ConsoleProcess::run($root, 'check', 'clean.php');
            self::assertSame(0, $code, $stderr);
            self::assertStringContainsString('check: success', $stdout);
            self::assertStringContainsString('changes: 0', $stdout);
            self::assertSame($contents, file_get_contents($source));
        } finally {
            @unlink($source);
            @rmdir($root);
        }
    }

    #[DataProvider('configurationCommands')]
    #[CodeceptionDataProvider('configurationCommands')]
    public function testRealConfigurationCommandsDoNotScanAndExplainRedactsPaths(string $command): void
    {
        [$code, $stdout, $stderr] = ConsoleProcess::run(sys_get_temp_dir(), $command, '--format=json');
        self::assertSame(0, $code);
        self::assertSame('', $stderr);
        $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('success', $result['status']);
        if ($command === 'config:explain') {
            self::assertIsArray($result['configuration']);
            self::assertIsArray($result['configuration']['paths']);
            self::assertSame('[redacted]', $result['configuration']['paths']['value']);
            self::assertSame('default', $result['configuration']['paths']['origin']);
            self::assertStringNotContainsString(sys_get_temp_dir(), $stdout);
        } else {
            self::assertArrayNotHasKey('configuration', $result);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function configurationCommands(): iterable
    {
        yield 'validate' => ['config:validate'];
        yield 'explain' => ['config:explain'];
    }

    #[DataProvider('configurationFormatCases')]
    #[CodeceptionDataProvider('configurationFormatCases')]
    public function testConfigurationFormatsAndPrecedence(
        ?string $fileFormat,
        ?string $cliFormat,
        string $expectedFormat,
        string $origin,
    ): void {
        $path = tempnam(sys_get_temp_dir(), 'disenchant-format-');
        self::assertIsString($path);
        $config = $path . '.json';
        self::assertTrue(rename($path, $config));
        try {
            file_put_contents($config, $fileFormat === null
                ? '{"version":1}'
                : '{"version":1,"output":{"format":"' . $fileFormat . '"}}');
            $options = $cliFormat === null ? [] : ['--format=' . $cliFormat];
            [$code, $stdout, $stderr] = ConsoleProcess::run(
                sys_get_temp_dir(),
                'config:explain',
                '--config=' . $config,
                ...$options,
            );
            self::assertSame(0, $code);
            self::assertSame('', $stderr);
            if ($expectedFormat === 'text') {
                self::assertStringContainsString('output.format: "text" (' . $origin . ')', $stdout);
            } else {
                $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($data);
                self::assertIsArray($data['configuration']);
                self::assertIsArray($data['configuration']['output.format']);
                self::assertSame('json', $data['configuration']['output.format']['value']);
                self::assertIsString($data['configuration']['output.format']['origin']);
                self::assertTrue($origin === $data['configuration']['output.format']['origin']);
            }
        } finally {
            unlink($config);
        }
    }

    /** @return iterable<string, array{?string, ?string, string, string}> */
    public static function configurationFormatCases(): iterable
    {
        yield 'default' => [null, null, 'text', 'default'];
        yield 'file text' => ['text', null, 'text', 'file'];
        yield 'file json' => ['json', null, 'json', 'file'];
        yield 'cli json' => [null, 'json', 'json', 'cli'];
        yield 'cli json overrides file text' => ['text', 'json', 'json', 'cli'];
        yield 'cli text overrides file json' => ['json', 'text', 'text', 'cli'];
        yield 'cli text matches file text' => ['text', 'text', 'text', 'cli'];
        yield 'cli json matches file json' => ['json', 'json', 'json', 'cli'];
    }

    #[DataProvider('validationFormatCases')]
    #[CodeceptionDataProvider('validationFormatCases')]
    public function testDefaultAndInvalidConfigurationFormats(string $format, int $exit): void
    {
        [$code, $stdout, $stderr] = ConsoleProcess::run(sys_get_temp_dir(), 'config:validate', '--format=' . $format);
        self::assertSame($exit, $code);
        self::assertSame($exit === 0 ? "config:validate: success\n" : '', $stdout);
        self::assertSame($exit === 0 ? '' : "Invalid command or options. Use --help for usage.\n", $stderr);
    }

    /** @return iterable<string, array{string, int}> */
    public static function validationFormatCases(): iterable
    {
        yield 'text' => ['text', 0];
        yield 'invalid' => ['invalid', 2];
        yield 'empty' => ['', 2];
    }

    public function testRealConfigurationCommandRejectsInvalidFileWithoutLeakingContent(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'disenchant-config-');
        self::assertIsString($temporary);
        $path = $temporary . '.json';
        self::assertTrue(rename($temporary, $path));
        try {
            file_put_contents($path, '{"version":1,"secret":"sensitive-value"}');
            $process = proc_open(
                [PHP_BINARY, self::BIN, 'config:explain', '--config=' . $path],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                sys_get_temp_dir(),
                [],
            );
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(2, proc_close($process));
            self::assertSame("The configuration is invalid.\n", $stderr);
            self::assertStringNotContainsString('sensitive-value', $stdout . $stderr);
            self::assertStringNotContainsString($path, $stdout . $stderr);
        } finally {
            unlink($path);
        }
    }

    public function testRealExecutableAcceptsNegationAndLeadingDashPath(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::BIN, 'fix', '--no-dry-run', '--', '-source.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(3, proc_close($process));
        self::assertSame("fix: failed\n", $stdout);
        self::assertStringContainsString('A specified path is invalid or inaccessible.', $stderr);
    }

    public function testRealExecutableRejectsUnsupportedOptions(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::BIN, 'detect', '--unsupported=a'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringContainsString('Invalid command or options.', $stderr);
    }

    public function testSubprocessPreservesRepeatedExcludesWithoutWritingTarget(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'disenchant-console-');
        self::assertIsString($path);
        try {
            file_put_contents($path, '<?php // unchanged');
            [$code, $stdout, $stderr] = $this->fixture('detect', '--exclude=first', '--exclude', 'second', $path);
            self::assertSame(0, $code);
            self::assertSame('', $stderr);
            $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertIsArray($data['counts']);
            self::assertSame(1, $data['counts']['ordered']);
            self::assertSame('<?php // unchanged', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testSubprocessPreservesAbsentExcludes(): void
    {
        [$code, $stdout, $stderr] = $this->fixture('detect');
        self::assertSame(0, $code);
        self::assertSame('', $stderr);
        $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['counts']);
        self::assertSame(1, $data['counts']['absent']);
    }

    public function testDuplicateScalarOptionIsRejectedBeforeDispatch(): void
    {
        [$code, $stdout, $stderr] = $this->fixture('detect', '--config=first', '--config', 'second');
        self::assertSame(2, $code);
        self::assertSame('', $stdout);
        self::assertSame("Invalid command or options. Use --help for usage.\n", $stderr);
    }

    public function testConflictingBooleanOptionsAreRejectedBeforeDispatch(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::BIN, 'fix', '--dry-run', '--no-dry-run'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process));
        self::assertSame('', $stdout);
        self::assertSame("Invalid command or options. Use --help for usage.\n", $stderr);
    }

    public function testOptionLikePathAfterTerminatorIsNotAConflict(): void
    {
        [$code, , $stderr] = $this->fixture('detect', '--config=first', '--', '--config=second');
        self::assertSame(0, $code);
        self::assertSame('', $stderr);
    }

    public function testEmptyInlineScalarDoesNotConsumeFollowingRepeatableOption(): void
    {
        [$code, $stdout, $stderr] = $this->fixture('detect', '--config=', '--exclude=first', '--exclude=second');
        self::assertSame(0, $code);
        self::assertSame('', $stderr);
        $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['counts']);
        self::assertSame(1, $data['counts']['ordered']);
    }

    public function testInvalidResultExit(): void
    {
        self::assertSame(2, $this->statusExit(Status::Invalid));
    }

    public function testFailureResultExit(): void
    {
        self::assertSame(3, $this->statusExit(Status::Failed));
    }

    public function testInterruptedResultExit(): void
    {
        self::assertSame(130, $this->statusExit(Status::Interrupted));
    }

    public function testCheckWithChangesExitsOne(): void
    {
        self::assertSame(1, $this->statusExit(
            Status::Success,
            CommandName::Check,
            [new Change('src/File.php', 'source')],
        ));
    }

    public function testDetectionWithChangesRemainsSuccessful(): void
    {
        self::assertSame(0, $this->statusExit(
            Status::Success,
            CommandName::Detect,
            [new Change('src/File.php', 'source')],
        ));
    }

    public function testSuccessfulFixWithChangesExitsZero(): void
    {
        self::assertSame(0, $this->statusExit(
            Status::Success,
            CommandName::Fix,
            [new Change('src/File.php', 'source')],
        ));
    }

    public function testSuccessfulDryRunWithChangesExitsOne(): void
    {
        self::assertSame(1, $this->statusExit(
            Status::Success,
            CommandName::Fix,
            [new Change('src/File.php', 'source')],
            true,
        ));
    }

    public function testSuccessfulResultBecomesFailureOnOutputError(): void
    {
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        $definition = $registry->definition('detect');
        $command = new ProjectedCommand($definition, $this->bus($registry));
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('writeln')->willThrowException(new RuntimeException('private-output-secret'));
        $errors = new BufferedOutput();
        $output->method('getErrorOutput')->willReturn($errors);
        self::assertSame(3, $command->run(new ArrayInput([]), $output));
        self::assertSame("An unexpected error occurred.\n", $errors->fetch());
    }

    public function testDiagnosticWriteFailureDoesNotPublishReport(): void
    {
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result(
                $request->command,
                Status::Failed,
                false,
                diagnostics: [new Diagnostic(DiagnosticCode::Internal)],
            ),
        );
        $command = new ProjectedCommand($registry->definition('detect'), $this->bus($registry));
        $errors = $this->createMock(BufferedOutput::class);
        $errors->method('writeln')->willThrowException(new RuntimeException('private-diagnostic-secret'));
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->expects($this->never())->method('writeln');
        $output->method('getErrorOutput')->willReturn($errors);

        self::assertSame(3, $command->run(new ArrayInput([]), $output));
    }

    public function testOutputFailureIsNotSuccess(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::BIN, 'detect'],
            [1 => ['file', '/dev/full', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(3, proc_close($process));
        self::assertStringContainsString('An unexpected error occurred.', $stderr);
    }

    public function testSerializedReportLimitBelowLimitExitsZero(): void
    {
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result(
                $request->command,
                Status::Success,
                true,
                findings: [new Finding('a')],
            ),
        );
        $tester = new ApplicationTester($this->application($registry, $this->bus($registry)));
        self::assertSame(0, $tester->run(['command' => 'detect'], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testSerializedReportLimitAboveLimitExitsThree(): void
    {
        $finding = new Finding(str_repeat('a', 4096));
        $findings = array_fill(0, 3000, $finding);
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result(
                $request->command,
                Status::Success,
                true,
                findings: $findings,
            ),
        );
        $tester = new ApplicationTester($this->application($registry, $this->bus($registry)));
        self::assertSame(3, $tester->run(['command' => 'detect'], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
        self::assertSame("The report exceeds the allowed size.\n", $tester->getErrorOutput());
    }

    #[DataProvider('reportByteBoundaries')]
    #[CodeceptionDataProvider('reportByteBoundaries')]
    public function testReportByteBoundary(string $format, int $offset): void
    {
        $limit = 10 * 1024 * 1024;
        $path = str_repeat('a', 3398) . "\u{00e9}";
        $findings = array_fill(0, 3000, new Finding($path));
        $result = new Result(CommandName::Detect, Status::Success, true, findings: $findings, outputFormat: $format);
        $payload = $result->jsonSerialize();
        unset($payload['diagnostics']);
        $baseline = $format === 'json'
            ? strlen(json_encode($payload, JSON_THROW_ON_ERROR))
            : strlen('detect: success') + 3000 * (1 + strlen(json_encode($findings[0], JSON_THROW_ON_ERROR)));
        $remaining = $limit + $offset - $baseline;
        self::assertGreaterThan(0, $remaining);
        foreach ($findings as $index => $_finding) {
            if ($remaining === 0) {
                break;
            }
            $extra = min(696, $remaining);
            $findings[$index] = new Finding($path . str_repeat('a', $extra));
            $remaining -= $extra;
        }
        self::assertSame(0, $remaining);
        $result = new Result(CommandName::Detect, Status::Success, true, findings: $findings, outputFormat: $format);
        $payload = $result->jsonSerialize();
        unset($payload['diagnostics']);
        $serialized = $format === 'json'
            ? json_encode($payload, JSON_THROW_ON_ERROR)
            : 'detect: success' . implode('', array_map(
                static fn (Finding $finding): string => "\n" . json_encode($finding, JSON_THROW_ON_ERROR),
                $findings,
            ));
        self::assertSame($limit + $offset, strlen($serialized));
        unset($serialized, $payload, $result);

        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result(
                $request->command,
                Status::Success,
                true,
                findings: $findings,
                outputFormat: $format,
            ),
        );
        $tester = new ApplicationTester($this->application($registry, $this->bus($registry)));
        $exit = $tester->run(['command' => 'detect'], ['capture_stderr_separately' => true]);
        if ($offset > 0) {
            self::assertSame(3, $exit);
            self::assertSame('', $tester->getDisplay());
            self::assertSame("The report exceeds the allowed size.\n", $tester->getErrorOutput());
        } else {
            self::assertSame(0, $exit);
            self::assertSame('', $tester->getErrorOutput());
            self::assertSame($limit + $offset + 1, strlen($tester->getDisplay()));
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function reportByteBoundaries(): iterable
    {
        yield 'text below' => ['text', -1];
        yield 'text exact' => ['text', 0];
        yield 'text above' => ['text', 1];
        yield 'json below' => ['json', -1];
        yield 'json exact' => ['json', 0];
        yield 'json above' => ['json', 1];
    }

    /** @param list<Change> $changes */
    private function statusExit(
        Status $status,
        CommandName $name = CommandName::Detect,
        array $changes = [],
        bool $dryRun = false,
    ): int {
        $registry = new CommandRegistry();
        $this->registration()->register(
            $registry,
            $name,
            static fn (RequestInterface $request): Result => new Result(
                $request->command,
                $status,
                $status === Status::Success,
                changes: $changes,
            ),
        );
        $bus = $this->bus($registry);
        $tester = new ApplicationTester($this->application($registry, $bus));

        $input = ['command' => $name->value];
        if ($dryRun) {
            $input['--dry-run'] = true;
        }

        return $tester->run($input, ['capture_stderr_separately' => true]);
    }

    private function bus(CommandRegistry $registry): CommandBusInterface
    {
        return new CommandExecutor(
            $registry,
            new HandlerResolver($registry),
            new CommandExecutionCoordinator(new CollectingExecutionReporter()),
            new AmbientContextStorage(),
            new InMemoryCommandExecutionStorage(),
            new SystemClock(),
            new RandomIdentifierGenerator(),
        );
    }

    private function registration(): Registration
    {
        return new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
    }

    private function application(CommandRegistry $registry, CommandBusInterface $bus): Application
    {
        return new Application(
            $registry,
            $bus,
            'test',
            static fn (CommandDefinitionInterface $definition, CommandBusInterface $bus): ProjectedCommand =>
                new ProjectedCommand($definition, $bus),
        );
    }

    /** @return array{int, string, string} */
    private function fixture(string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, self::CONSOLE, ...array_values($arguments)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['SHELL_VERBOSITY' => '0'],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }
}
