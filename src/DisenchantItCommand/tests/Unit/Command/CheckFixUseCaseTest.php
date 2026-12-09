<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\ConstantNameCollisionException;
use ItPack\DisenchantIt\Exception\MixedConstantGroupException;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\TypeNameCollisionException;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\PhpSyntaxVerifier;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\CheckUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionConfigurationValidator;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use JsonSchema\Validator;
use LogicException;
use PhpParser\Error as ParserError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use ValueError;

#[CoversClass(CheckUseCase::class)]
#[CoversClass(FixUseCase::class)]
#[CoversClass(DetectionConfigurationValidator::class)]
final class CheckFixUseCaseTest extends TestCase
{
    /**
     * @return iterable<string, array{CommandName, array<string, array{content: string, fingerprint: string}>, list<string>, Status, ?DiagnosticCode, int, ?bool}>
     */
    public static function scenarios(): iterable
    {
        yield 'check clean sources no changes' => [
            CommandName::Check,
            ['example.php' => ['content' => '<?php class Example {}', 'fingerprint' => 'abc']],
            [],
            Status::Success,
            null,
            0,
            null,
        ];
        yield 'check sources with changes' => [
            CommandName::Check,
            ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']],
            ['example.php'],
            Status::Success,
            null,
            1,
            null,
        ];
        yield 'fix dry-run no writes' => [
            CommandName::Fix,
            ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']],
            ['example.php'],
            Status::Success,
            null,
            1,
            true,
        ];
    }

    /**
     * @param list<string> $expectedChanges
     * @phpstan-param array<string, array{content: string, fingerprint: string}> $sources
     */
    #[DataProvider('scenarios')]
    #[CodeceptionDataProvider('scenarios')]
    public function testCheckAndFixPlanSources(
        CommandName $command,
        /** @param array<string, array{content: string, fingerprint: string}> $sources */
        array $sources,
        array $expectedChanges,
        Status $expectedStatus,
        ?DiagnosticCode $expectedCode,
        int $expectedChangeCount,
        ?bool $dryRun = null,
    ): void {
        /** @var array<string, array{content: string, fingerprint: string}> $sources */
        $request = new Request($command, ['example.php'], dryRun: $dryRun);
        $result = $this->buildUseCase($command, $sources)->__invoke($request);

        self::assertSame($expectedStatus, $result->status);
        self::assertTrue($result->complete);
        self::assertSame($expectedCode, $result->diagnostics[0]->code ?? null);
        self::assertSame($expectedChangeCount, $result->counts['changes'] ?? 0);
        self::assertCount(count($expectedChanges), $result->changes);
        foreach ($expectedChanges as $index => $expectedPath) {
            /** @var array{path: string, kind: string} $serialized */
            $serialized = $result->changes[$index]->jsonSerialize();
            self::assertSame($expectedPath, $serialized['path']);
        }
    }

    public function testCheckPlansSourcesInPathOrder(): void
    {
        $sources = [
            'z.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'z'],
            'a.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'a'],
        ];
        $result = $this->buildUseCase(CommandName::Check, $sources)(new Request(CommandName::Check));

        self::assertSame(Status::Success, $result->status);
        $paths = [];
        foreach ($result->changes as $change) {
            /** @var array{path: string, kind: string} $serialized */
            $serialized = $change->jsonSerialize();
            $paths[] = $serialized['path'];
        }
        self::assertSame(['a.php', 'z.php'], $paths);
    }

    public function testCheckUnsupportedCommandThrowsValueError(): void
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Unsupported check command.');
        $useCase = new CheckUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $useCase(new Request(CommandName::Detect));
    }

    public function testFixUnsupportedCommandThrowsValueError(): void
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Unsupported fix command.');
        $useCase = new FixUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $useCase(new Request(CommandName::Detect));
    }

    /** @param class-string<Throwable> $exceptionClass */
    #[DataProvider('discoveryAndReaderFailures')]
    #[CodeceptionDataProvider('discoveryAndReaderFailures')]
    public function testDiscoveryAndReaderFailuresAreClassified(
        CommandName $command,
        string $exceptionClass,
        DiagnosticCode $code,
        string $stage,
    ): void {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        if ($stage === 'discovery') {
            $discovery->method('discover')->willThrowException(new $exceptionClass('secret'));
        } else {
            $discovery->method('discover')->willReturn(['example.php']);
        }
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        if ($stage === 'reader') {
            $reader->method('read')->willThrowException(new $exceptionClass('secret'));
        } else {
            $reader->method('read')->willReturn([]);
        }

        $useCase = $command === CommandName::Check
            ? new CheckUseCase(
                $this->resolver(),
                $factory,
                $reader,
                new DisenchanterFactory(),
                sys_get_temp_dir(),
                sys_get_temp_dir(),
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            )
            : new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                new DisenchanterFactory(),
                sys_get_temp_dir(),
                sys_get_temp_dir(),
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            );
        $result = $useCase(new Request($command));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame($code, $result->diagnostics[0]->code);
    }

    /** @return array<string, array{CommandName, class-string<Throwable>, DiagnosticCode, string}> */
    public static function discoveryAndReaderFailures(): array
    {
        $failures = [
            'discovery path' => [PathException::class, DiagnosticCode::PathInvalid, 'discovery'],
            'reader path' => [PathException::class, DiagnosticCode::PathInvalid, 'reader'],
            'discovery empty' => [DiscoveryEmptyException::class, DiagnosticCode::DiscoveryEmpty, 'discovery'],
            'reader empty' => [DiscoveryEmptyException::class, DiagnosticCode::DiscoveryEmpty, 'reader'],
            'discovery limit' => [InputLimitException::class, DiagnosticCode::InputLimit, 'discovery'],
            'reader limit' => [InputLimitException::class, DiagnosticCode::InputLimit, 'reader'],
            'discovery internal' => [LogicException::class, DiagnosticCode::Internal, 'discovery'],
            'reader internal' => [LogicException::class, DiagnosticCode::Internal, 'reader'],
        ];
        $cases = [];
        foreach ([CommandName::Check, CommandName::Fix] as $command) {
            foreach ($failures as $name => $failure) {
                $cases[$command->value . ' ' . $name] = [$command, ...$failure];
            }
        }

        return $cases;
    }

    /** @return iterable<string, array{CommandName, Throwable, DiagnosticCode}> */
    public static function rewriteFailures(): iterable
    {
        foreach ([CommandName::Check, CommandName::Fix] as $command) {
            yield $command->value . ' SDK parse failure' => [
                $command,
                new ParseFailureException(previous: new RuntimeException('secret')),
                DiagnosticCode::ParseFailed,
            ];
            yield $command->value . ' rewrite failure' => [
                $command, new RuntimeException('secret'), DiagnosticCode::PlanFailed,
            ];
            yield $command->value . ' raw parser error' => [
                $command, new ParserError('secret'), DiagnosticCode::PlanFailed,
            ];
            yield $command->value . ' constant collision' => [
                $command,
                new ConstantNameCollisionException('secret', 'secret'),
                DiagnosticCode::NameCollision,
            ];
            yield $command->value . ' type collision' => [
                $command,
                new TypeNameCollisionException('secret'),
                DiagnosticCode::NameCollision,
            ];
            yield $command->value . ' mixed constant group' => [
                $command,
                new MixedConstantGroupException(),
                DiagnosticCode::NameCollision,
            ];
        }
    }

    #[DataProvider('rewriteFailures')]
    #[CodeceptionDataProvider('rewriteFailures')]
    public function testRewriteFailureIsClassified(
        CommandName $command,
        Throwable $exception,
        DiagnosticCode $expected,
    ): void {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php broken {', 'fingerprint' => 'abc']]);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willThrowException($exception);
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);

        $useCaseClass = $command === CommandName::Check ? CheckUseCase::class : FixUseCase::class;
        $useCase = new $useCaseClass(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $result = $useCase(new Request($command));
        self::assertSame(Status::Failed, $result->status);
        self::assertSame($expected, $result->diagnostics[0]->code);
        self::assertFalse($result->complete);
        self::assertSame(ApplicationStatus::NotAttempted, $result->application);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testResolverInvalidYieldsConfigInvalid(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new InvalidArgumentException('bad config'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new CheckUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Check));

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    public function testResolverRuntimeYieldsConfigRead(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new CheckUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testResolverLogicExceptionYieldsInternal(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new LogicException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new CheckUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testDetectorFactoryThrowYieldsPlanFailed(): void
    {
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willThrowException(new LogicException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new CheckUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::PlanFailed, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testFixDryRunDoesNotApplyChanges(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc'],
        ]);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);

        $useCase = new FixUseCase(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $result = $useCase(new Request(CommandName::Fix, ['example.php'], dryRun: true));

        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
        self::assertSame(1, $result->counts['changes'] ?? 0);
        self::assertSame(0, $result->counts['applied'] ?? -1);
        /** @var array{path: string, kind: string} $serialized */
        $serialized = $result->changes[0]->jsonSerialize();
        self::assertSame('example.php', $serialized['path']);
    }

    public function testApplyFailureReportsPartialApplicationWithoutRollback(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $contentA = self::sourceWithToken();
        $contentB = self::sourceWithToken();
        file_put_contents($root . '/a.php', $contentA);
        file_put_contents($root . '/b.php', $contentB);
        $sources = [
            'a.php' => ['content' => $contentA, 'fingerprint' => 'abc', 'mode' => 0o100644],
            'b.php' => ['content' => $contentB, 'fingerprint' => 'def', 'mode' => 0o100644],
        ];
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $checks = 0;
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path) use (&$checks): void {
                if ($path === 'b.php' && ++$checks > 1) {
                    throw new RuntimeException('secret');
                }
            },
        );
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);
        try {
            $result = new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                $detectorFactory,
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix, ['a.php', 'b.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(ApplicationStatus::Partial, $result->application);
            self::assertSame(1, $result->counts['applied'] ?? 0);
            self::assertSame(
                [DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyCheckFailed],
                array_map(
                    static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                    $result->diagnostics,
                ),
            );
            self::assertSame($this->tokenRewrittenSource(), (string) file_get_contents($root . '/a.php'));
            self::assertSame($contentB, (string) file_get_contents($root . '/b.php'));
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame(['a.php'], $result->appliedPaths);
            $encoded = (string) json_encode($result);
            self::assertStringNotContainsString('secret', $encoded);
            self::assertStringNotContainsString('private_token', $encoded);
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @rmdir($root);
        }
    }

    public function testApplyFailureAtFirstFileReportsNotAttempted(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $reader->method('assertUnchanged')->willThrowException(new RuntimeException('secret'));
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);
        try {
            $result = new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                $detectorFactory,
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertSame(0, $result->counts['applied'] ?? -1);
            self::assertSame($content, (string) file_get_contents($root . '/a.php'));
            self::assertStringNotContainsString('secret', (string) json_encode($result));
        } finally {
            @unlink($root . '/a.php');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{int, bool}> */
    public static function preflightInterruptions(): iterable
    {
        yield 'before first destination' => [0, false];
        yield 'between destinations' => [1, false];
        yield 'during failed check' => [1, true];
    }

    #[DataProvider('preflightInterruptions')]
    #[CodeceptionDataProvider('preflightInterruptions')]
    public function testInterruptionDuringPreflightPreventsWrites(int $stopAfter, bool $failCheck): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        $sources = [];
        foreach (['a.php', 'b.php'] as $path) {
            file_put_contents($root . '/' . $path, $content);
            $sources[$path] = ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644];
        }
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $checks = 0;
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $reader->method('assertUnchanged')->willReturnCallback(static function () use (&$checks, $failCheck): void {
            ++$checks;
            if ($failCheck) {
                throw new RuntimeException('check failed');
            }
        });
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);

        try {
            $result = new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                $detectorFactory,
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
                interrupt: static function () use (&$checks, $stopAfter): bool {
                    return $checks >= $stopAfter;
                },
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Interrupted, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertSame(0, $result->counts['applied']);
            self::assertSame(DiagnosticCode::Interrupted, $result->diagnostics[0]->code);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame([], $result->appliedPaths);
            self::assertSame($stopAfter, $checks);
            self::assertSame($content, file_get_contents($root . '/a.php'));
            self::assertSame($content, file_get_contents($root . '/b.php'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @rmdir($root);
        }
    }

    public function testInterruptionReportsInterruptedPartialApplication(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        $sources = [];
        foreach (['a.php', 'b.php'] as $path) {
            file_put_contents($root . '/' . $path, $content);
            $sources[$path] = ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644];
        }
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);
        $interrupt = static function () use ($root, $content): bool {
            return file_get_contents($root . '/a.php') !== $content;
        };
        try {
            $result = new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                $detectorFactory,
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
                interrupt: $interrupt,
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Interrupted, $result->status);
            self::assertSame(ApplicationStatus::Partial, $result->application);
            self::assertSame(1, $result->counts['applied'] ?? 0);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame(['a.php'], $result->appliedPaths);
            self::assertSame([DiagnosticCode::Interrupted], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            self::assertSame($this->tokenRewrittenSource(), (string) file_get_contents($root . '/a.php'));
            self::assertSame($content, (string) file_get_contents($root . '/b.php'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @rmdir($root);
        }
    }

    public function testCheckVerificationFailureReportsVerifyFailed(): void
    {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willReturn(false);
        $useCase = $this->buildUseCase(CommandName::Check, $sources, verifySyntax: true, verifier: $verifier);
        $result = $useCase(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame(VerificationStatus::Failed, $result->verification);
        self::assertSame(DiagnosticCode::VerifyFailed, $result->diagnostics[0]->code);
    }

    public function testFixVerificationFailureDoesNotWrite(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willReturn(false);
        $useCase = $this->buildUseCase(
            CommandName::Fix,
            $sources,
            $root,
            verifySyntax: true,
            verifier: $verifier,
        );
        try {
            $result = $useCase(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(VerificationStatus::Failed, $result->verification);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertSame(DiagnosticCode::VerifyFailed, $result->diagnostics[0]->code);
            self::assertSame($content, (string) file_get_contents($root . '/a.php'));
        } finally {
            @unlink($root . '/a.php');
            @rmdir($root);
        }
    }

    public function testRealVerifierRejectsInvalidRewriterProposal(): void
    {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        // The stub rewriter appends a class constant outside the class body.
        $result = $this->buildUseCase(CommandName::Check, $sources, verifier: new PhpSyntaxVerifier())(
            new Request(CommandName::Check),
        );

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(VerificationStatus::Failed, $result->verification);
        self::assertSame(ApplicationStatus::NotAttempted, $result->application);
        self::assertSame(DiagnosticCode::VerifyFailed, $result->diagnostics[0]->code);
    }

    /** @return iterable<string, array{CommandName, ?bool, bool}> */
    public static function verificationModes(): iterable
    {
        yield 'check default configuration' => [CommandName::Check, null, false];
        yield 'check enabled' => [CommandName::Check, null, true];
        yield 'fix default configuration' => [CommandName::Fix, false, false];
        yield 'fix enabled' => [CommandName::Fix, false, true];
        yield 'dry run default configuration' => [CommandName::Fix, true, false];
        yield 'dry run enabled' => [CommandName::Fix, true, true];
    }

    #[DataProvider('verificationModes')]
    #[CodeceptionDataProvider('verificationModes')]
    public function testLaterInvalidProposalPreventsAllWrites(
        CommandName $command,
        ?bool $dryRun,
        bool $verifySyntax,
    ): void {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        file_put_contents($root . '/b.php', $content);
        $sources = [
            'a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644],
            'b.php' => ['content' => $content, 'fingerprint' => 'def', 'mode' => 0o100644],
        ];
        $verifier = $this->createMock(SyntaxVerifierInterface::class);
        $verifier->expects($this->exactly(2))->method('isSyntaxValid')->willReturnOnConsecutiveCalls(true, false);

        try {
            $result = $this->buildUseCase($command, $sources, $root, $verifySyntax, $verifier)(
                new Request($command, dryRun: $dryRun),
            );
            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(VerificationStatus::Failed, $result->verification);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertSame(DiagnosticCode::VerifyFailed, $result->diagnostics[0]->code);
            self::assertSame($content, file_get_contents($root . '/a.php'));
            self::assertSame($content, file_get_contents($root . '/b.php'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{CommandName, ?bool, bool}> */
    public static function readOnlyVerificationModes(): iterable
    {
        yield 'check default configuration' => [CommandName::Check, null, false];
        yield 'check enabled' => [CommandName::Check, null, true];
        yield 'dry run default configuration' => [CommandName::Fix, true, false];
        yield 'dry run enabled' => [CommandName::Fix, true, true];
    }

    #[DataProvider('readOnlyVerificationModes')]
    #[CodeceptionDataProvider('readOnlyVerificationModes')]
    public function testValidProposalIsVerified(
        CommandName $command,
        ?bool $dryRun,
        bool $verifySyntax,
    ): void {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        $verifier =  $this->createMock(SyntaxVerifierInterface::class);
        $verifier->expects($this->once())->method('isSyntaxValid')->willReturn(true);
        $result = $this->buildUseCase($command, $sources, verifySyntax: $verifySyntax, verifier: $verifier)(
            new Request($command, dryRun: $dryRun),
        );

        self::assertSame(Status::Success, $result->status);
        self::assertSame(VerificationStatus::Passed, $result->verification);
        self::assertSame(ApplicationStatus::NotAttempted, $result->application);
    }

    public function testCheckVerificationPassedReportsStatus(): void
    {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willReturn(true);
        $useCase = $this->buildUseCase(CommandName::Check, $sources, verifySyntax: true, verifier: $verifier);
        $result = $useCase(new Request(CommandName::Check));

        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
        self::assertSame(VerificationStatus::Passed, $result->verification);
    }

    public function testVerificationInfrastructureFailureMapsToVerifyFailed(): void
    {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willThrowException(new VerificationException('secret'));
        $useCase = $this->buildUseCase(CommandName::Check, $sources, verifySyntax: true, verifier: $verifier);
        $result = $useCase(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(VerificationStatus::Failed, $result->verification);
        self::assertSame(DiagnosticCode::VerifyFailed, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testApplyRenameFailureReportsSafeStage(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/target.php');
        $source = self::sourceWithToken();
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['target.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'target.php' => ['content' => $source, 'fingerprint' => 'abc', 'mode' => 0o100644],
        ]);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturn($this->tokenRewrittenSource());
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);
        try {
            $result = new FixUseCase(
                $this->resolver(),
                $factory,
                $reader,
                $detectorFactory,
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));
            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::ApplyFailed, $result->diagnostics[0]->code);
            self::assertSame(DiagnosticCode::ApplyRenameFailed, $result->diagnostics[1]->code);
            $encoded = (string) json_encode($result);
            self::assertStringNotContainsString('private_token', $encoded);
            self::assertStringNotContainsString($root, $encoded);
        } finally {
            rmdir($root . '/target.php');
            rmdir($root);
        }
    }

    public function testFixAppliesSuccessfullyAndReportsComplete(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $useCase = $this->buildUseCase(CommandName::Fix, $sources, $root);
        try {
            $result = $useCase(new Request(CommandName::Fix));

            self::assertSame(Status::Success, $result->status);
            self::assertTrue($result->complete);
            self::assertSame(ApplicationStatus::Complete, $result->application);
            self::assertSame(1, $result->counts['applied'] ?? 0);
            $written = (string) file_get_contents($root . '/a.php');
            self::assertNotSame($content, $written);
            self::assertStringContainsString('self::TOKEN', $written);
            self::assertStringContainsString('private const TOKEN', $written);
        } finally {
            @unlink($root . '/a.php');
            @rmdir($root);
        }
    }

    public function testFixResolvesConfigurationErrorsWithoutSourceAccess(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('secret'));
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $reader = self::createStub(SourceReaderInterface::class);
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $result = new FixUseCase(
            $resolver,
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Fix));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testFixVerificationWithoutVerifierIsInternal(): void
    {
        $sources = ['example.php' => ['content' => self::sourceWithToken(), 'fingerprint' => 'abc']];
        $useCase = $this->buildUseCase(CommandName::Fix, $sources, verifySyntax: true);
        $result = $useCase(new Request(CommandName::Fix));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
    }

    public function testFixDryRunPlanExceedingResultChangeLimitReportsPlanLimit(): void
    {
        $sources = [];
        for ($index = 0; $index < 1001; ++$index) {
            $sources['file' . $index . '.php'] = [
                'content' => self::sourceWithToken(),
                'fingerprint' => 'abc',
            ];
        }
        $useCase = $this->buildUseCase(CommandName::Fix, $sources);
        $result = $useCase(new Request(CommandName::Fix, dryRun: true));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::PlanLimit, $result->diagnostics[0]->code);
    }

    public function testFixPlanExceedingResultChangeLimitDoesNotWrite(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        $sources = [];
        for ($index = 0; $index < 1001; ++$index) {
            $path = 'file' . $index . '.php';
            file_put_contents($root . '/' . $path, $content);
            $sources[$path] = ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644];
        }
        $useCase = $this->buildUseCase(CommandName::Fix, $sources, $root);
        try {
            $result = $useCase(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::PlanLimit, $result->diagnostics[0]->code);
            self::assertSame($content, (string) file_get_contents($root . '/file0.php'));
            self::assertSame($content, (string) file_get_contents($root . '/file1000.php'));
        } finally {
            foreach (array_keys($sources) as $path) {
                @unlink($root . '/' . $path);
            }
            @rmdir($root);
        }
    }

    public function testPlanExceedingResultChangeLimitReportsPlanLimit(): void
    {
        $sources = [];
        foreach (range(1, 1001) as $index) {
            $sources['example' . $index . '.php'] = [
                'content' => self::sourceWithToken(),
                'fingerprint' => 'abc',
            ];
        }
        $useCase = $this->buildUseCase(CommandName::Check, $sources);
        $result = $useCase(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame(DiagnosticCode::PlanLimit, $result->diagnostics[0]->code);
    }

    public function testCheckResultFactoryBuildFailureReportsPlanLimit(): void
    {
        $resultFactory = new class () implements ResultFactoryInterface {
            public function build(
                CommandName $command,
                Status $status,
                bool $complete,
                array $counts = [],
                array $diagnostics = [],
                VerificationStatus $verification = VerificationStatus::NotAttempted,
                ApplicationStatus $application = ApplicationStatus::NotAttempted,
                array $findings = [],
                array $changes = [],
                ?ConfigurationExplanationInterface $configuration = null,
                array $appliedPaths = [],
                ?string $format = null,
            ): ResultInterface {
                throw new InvalidArgumentException('boom');
            }

            public function withDiagnosticCodes(
                CommandName $command,
                Status $status,
                bool $complete,
                array $counts = [],
                array $diagnostics = [],
                VerificationStatus $verification = VerificationStatus::NotAttempted,
                ApplicationStatus $application = ApplicationStatus::NotAttempted,
                array $findings = [],
                array $changes = [],
                ?ConfigurationExplanationInterface $configuration = null,
                array $appliedPaths = [],
                ?string $format = null,
            ): ResultInterface {
                return new Result(
                    $command,
                    $status,
                    $complete,
                    [],
                    array_map(
                        static fn (DiagnosticCode $c): Diagnostic => new Diagnostic($c),
                        $diagnostics,
                    ),
                    $verification,
                    $application,
                );
            }
        };

        $sources = ['example.php' => ['content' => '<?php class Example {}', 'fingerprint' => 'abc']];
        $useCase = $this->buildUseCase(CommandName::Check, $sources, resultFactory: $resultFactory);
        $result = $useCase(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame(DiagnosticCode::PlanLimit, $result->diagnostics[0]->code);
    }

    private static function sourceWithToken(): string
    {
        return "<?php\n"
            . "class Example {\n"
            . "    public function value(): string { return 'private_token'; }\n"
            . "}\n";
    }

    private function tokenRewrittenSource(): string
    {
        return "<?php\n"
            . "class Example {\n"
            . "    private const TOKEN = 'private_token';\n"
            . "    public function value(): string { return self::TOKEN; }\n"
            . "}\n";
    }

    private function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    /**
     * @param array<string, array{content: string, fingerprint: string}> $sources
     */
    private function buildUseCase(
        CommandName $command,
        array $sources,
        ?string $root = null,
        bool $verifySyntax = false,
        ?SyntaxVerifierInterface $verifier = null,
        ?Closure $interrupt = null,
        ?ResultFactoryInterface $resultFactory = null,
    ): CheckUseCase|FixUseCase {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => $verifySyntax],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(array_keys($sources));
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturnCallback(static function (string $content): string {
            if (str_contains($content, 'private_token')) {
                return str_replace("return 'private_token';", 'return self::TOKEN;', $content)
                    . "\n    private const TOKEN = 'private_token';";
            }
            return $content;
        });
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);

        $useCaseClass = $command === CommandName::Check ? CheckUseCase::class : FixUseCase::class;
        $base = $root ?? sys_get_temp_dir();

        return new $useCaseClass(
            $resolver,
            $factory,
            $reader,
            $detectorFactory,
            $base,
            $base,
            resultFactory: $resultFactory ?? new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            verifier: $verifier,
            interrupt: $interrupt,
        );
    }
}
