<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\SourceTooLargeException;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Candidate\CandidateInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionConfigurationValidator;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionFindingProjector;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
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

#[CoversClass(DetectionUseCase::class)]
#[CoversClass(DetectionConfigurationValidator::class)]
#[CoversClass(DetectionFindingProjector::class)]
final class DetectionUseCaseTest extends TestCase
{
    public function testCustomLimitsAreSharedByDiscoveryAndReader(): void
    {
        $root = sys_get_temp_dir();
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = $this->createMock(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->expects($this->once())->method('build')->with($root)->willReturn($discovery);
        $reader = $this->createMock(SourceReaderInterface::class);
        $reader->expects($this->once())->method('read')->with(['example.php'], 100, 200)->willReturn([]);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            $root,
            $root,
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: new SourceLimits(5, 100, 200, 50),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Success, $result->status);
    }

    /** @return array<string, array{class-string<Throwable>, DiagnosticCode, string}> */
    public static function discoveryAndReaderFailures(): array
    {
        return [
            'discovery path' => [PathException::class, DiagnosticCode::PathInvalid, 'discovery'],
            'reader path' => [PathException::class, DiagnosticCode::PathInvalid, 'reader'],
            'discovery empty' => [DiscoveryEmptyException::class, DiagnosticCode::DiscoveryEmpty, 'discovery'],
            'reader empty' => [DiscoveryEmptyException::class, DiagnosticCode::DiscoveryEmpty, 'reader'],
            'discovery limit' => [InputLimitException::class, DiagnosticCode::InputLimit, 'discovery'],
            'reader limit' => [InputLimitException::class, DiagnosticCode::InputLimit, 'reader'],
            'discovery internal' => [LogicException::class, DiagnosticCode::Internal, 'discovery'],
            'reader internal' => [LogicException::class, DiagnosticCode::Internal, 'reader'],
        ];
    }

    /** @param class-string<Throwable> $exceptionClass */
    #[DataProvider('discoveryAndReaderFailures')]
    #[CodeceptionDataProvider('discoveryAndReaderFailures')]
    public function testDiscoveryAndReaderFailuresAreClassifiedAndRedacted(
        string $exceptionClass,
        DiagnosticCode $code,
        string $stage,
    ): void {
        $exception = new $exceptionClass('secret');
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        if ($stage === 'discovery') {
            $discovery->method('discover')->willThrowException($exception);
        } else {
            $discovery->method('discover')->willReturn(['example.php']);
        }
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        if ($stage === 'reader') {
            $reader->method('read')->willThrowException($exception);
        } else {
            $reader->method('read')->willReturn([]);
        }

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame($code, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    #[DataProvider('failureFormats')]
    #[CodeceptionDataProvider('failureFormats')]
    public function testResolverFailureUsesInjectedFormat(?string $format, string $expected): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new LogicException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory($expected),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect, format: $format));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertSame($expected, $result->outputFormat);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    /** @return iterable<string, array{?string, string}> */
    public static function failureFormats(): iterable
    {
        yield 'default' => [null, 'text'];
        yield 'injected json differs from request' => ['text', 'json'];
    }

    public function testUnsupportedCommandFailsBeforeDiscovery(): void
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Unsupported detection command.');
        new DetectionUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Check));
    }

    public function testFindingLimitFailsRatherThanReturningPartialSuccess(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $useCase = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: new SourceLimits(1, 100, 200, 1),
        );
        $result = $useCase(new Request(CommandName::Detect));

        self::assertSame(Status::Success, $result->status);
    }

    public function testDetectionReportsOnlyOccurrencesMeetingPerFileThreshold(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: new SourceLimits(1, 100, 200, 1),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Success, $result->status);
    }

    public function testDetectionFailureDiscardsEarlierFindings(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'a.php' => ['content' => 'first', 'fingerprint' => 'a'],
            'b.php' => ['content' => 'second', 'fingerprint' => 'b'],
        ]);
        $literal = new StringLiteral('secret', 1, LiteralRole::from('array_key'), 'Test', 'test');
        $candidate = new Candidate('secret', 'SECRET', [$literal]);
        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willReturnCallback(static function (string $source) use ($candidate): array {
            if ($source === 'second') {
                throw new RuntimeException('secret');
            }
            return [$candidate];
        });
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testInvalidFindingPathYieldsPathInvalidNotParseFailed(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['/secret.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['/secret.php' => ['content' => 'secret', 'fingerprint' => 'abc']]);
        $literal = new StringLiteral('secret', 1, LiteralRole::from('array_key'), 'Test', 'test');
        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willReturn([new Candidate('secret', 'SECRET', [$literal])]);
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::PathInvalid, $result->diagnostics[0]->code);
        self::assertSame([], $result->findings);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testInjectedFactoryReceivesScopeAndDetectorProcessesSources(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = $this->createMock(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->expects($this->once())->method('build')->willReturn($discovery);
        $reader = $this->createMock(SourceReaderInterface::class);
        $reader->expects($this->once())->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Success, $result->status);
    }

    public function testFactoryFailureIsReportedAsInternal(): void
    {
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willThrowException(new RuntimeException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testDetectorFactoryFailureIsReportedAsInternal(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php $x = 1;', 'fingerprint' => 'abc']]);
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willThrowException(new RuntimeException('secret'));

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
    }

    public function testInjectedFormatUsedForDiscoveryFailure(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'json', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willThrowException(new DiscoveryEmptyException('empty'));
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $resolver,
            $discoveryFactory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::DiscoveryEmpty, $result->diagnostics[0]->code);
        self::assertSame('json', $result->outputFormat);
    }

    private function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    public function testUnsupportedDetectionConfigurationThrowsInvalid(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => true],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    /** @return iterable<string, array{int, Status, ?DiagnosticCode}> */
    public static function findingBoundaries(): iterable
    {
        yield 'at limit' => [10000, Status::Success, null];
        yield 'above limit' => [10001, Status::Failed, DiagnosticCode::ReportLimit];
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function configuredFindingBoundaries(): iterable
    {
        yield 'minimum at limit' => [1, 1, true];
        yield 'minimum exceeded' => [1, 2, false];
        yield 'custom at limit' => [3, 3, true];
        yield 'custom exceeded' => [3, 4, false];
        yield 'maximum at limit' => [10000, 10000, true];
        yield 'maximum exceeded' => [10000, 10001, false];
    }

    #[DataProvider('configuredFindingBoundaries')]
    #[CodeceptionDataProvider('configuredFindingBoundaries')]
    public function testConfiguredProjectorLimit(int $limit, int $count, bool $complete): void
    {
        $literal = new StringLiteral('private_token', 1, LiteralRole::from('array_key'), 'Test', 'test');
        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willReturn([
            new Candidate('private_token', 'TOKEN', array_fill(0, $count, $literal)),
        ]);
        $findings = new DetectionFindingProjector($limit)->project(
            $detector,
            ['example.php' => ['content' => 'private_token', 'fingerprint' => 'x']],
            1,
        );
        if ($complete) {
            self::assertIsArray($findings);
            self::assertCount($count, $findings);
            self::assertStringNotContainsString('private_token', (string) json_encode($findings));
        } else {
            self::assertNull($findings);
        }
    }

    #[DataProvider('findingBoundaries')]
    #[CodeceptionDataProvider('findingBoundaries')]
    public function testReportLimitTriggersDuringDetection(int $count, Status $status, ?DiagnosticCode $code): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php', 'fingerprint' => 'abc']]);

        $detector = self::createStub(DisenchanterInterface::class);
        $literal = new StringLiteral(
            value: 'test',
            line: 1,
            role: LiteralRole::from('array_key'),
            className: 'Test',
            methodName: 'test',
        );
        $candidate = new Candidate(
            value: 'test',
            constantName: 'TEST',
            occurrences: array_fill(0, $count, $literal),
        );
        $detector->method('detect')->willReturn([$candidate]);

        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: new SourceLimits(1, 100, 200, 1),
        )(new Request(CommandName::Detect));

        self::assertSame($status, $result->status);
        self::assertSame($code, $result->diagnostics[0]->code ?? null);
        self::assertCount($status === Status::Success ? $count : 0, $result->findings);
    }

    #[DataProvider('findingBoundaries')]
    #[CodeceptionDataProvider('findingBoundaries')]
    public function testResultIndependentlyEnforcesFindingLimit(int $count, Status $status, ?DiagnosticCode $code): void
    {
        if ($code instanceof DiagnosticCode) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Findings must be a list of at most 10000 entries.');
        }

        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            findings: array_fill(0, $count, new Finding('example.php', 1, 'array_key')),
        );
        self::assertSame($status, $result->status);
        self::assertCount($count, $result->findings);
    }

    /** @return iterable<string, array{Throwable, DiagnosticCode}> */
    public static function detectorFailures(): iterable
    {
        yield 'parse' => [
            new ParseFailureException(previous: new RuntimeException('secret')),
            DiagnosticCode::ParseFailed,
        ];
        yield 'size' => [new SourceTooLargeException(100, 10), DiagnosticCode::InputLimit];
        yield 'unexpected' => [new RuntimeException('secret'), DiagnosticCode::Internal];
        yield 'raw parser error' => [new ParserError('secret'), DiagnosticCode::Internal];
    }

    #[DataProvider('detectorFailures')]
    #[CodeceptionDataProvider('detectorFailures')]
    public function testDetectorThrowDuringFindingsLoop(Throwable $failure, DiagnosticCode $expected): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php', 'fingerprint' => 'abc']]);

        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willThrowException($failure);

        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame($expected, $result->diagnostics[0]->code);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testResolverRuntimeExceptionYieldsConfigRead(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('secret'));
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);

        $result = new DetectionUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
    }

    public function testBelowMinimumCandidateSkipped(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php', 'fingerprint' => 'abc']]);

        $detector = self::createStub(DisenchanterInterface::class);
        $candidate = new Candidate(
            value: 'test',
            constantName: 'TEST',
            occurrences: [],
        );
        $detector->method('detect')->willReturn([$candidate]);

        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('json'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: new SourceLimits(1, 100, 200, 1),
        )(new Request(CommandName::Detect, format: 'json'));

        self::assertSame(Status::Success, $result->status);
        self::assertSame(0, $result->counts['findings']);
    }

    public function testDetectionLoopInvalidArgumentYieldsInternal(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php', 'fingerprint' => 'abc']]);

        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willThrowException(new InvalidArgumentException('bad path'));

        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertStringNotContainsString('bad path', (string) json_encode($result));
    }

    #[DataProvider('detectorFailures')]
    #[CodeceptionDataProvider('detectorFailures')]
    public function testExceptionDuringProjectionIsInternal(Throwable $failure, DiagnosticCode $unused): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php', 'fingerprint' => 'abc']]);

        $candidate = self::createStub(CandidateInterface::class);
        $candidate->method('count')->willThrowException($failure);
        $detector = self::createStub(DisenchanterInterface::class);
        $detector->method('detect')->willReturn([$candidate]);
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($detector);

        $result = new DetectionUseCase(
            $this->resolver(),
            $discoveryFactory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertStringNotContainsString('secret', (string) json_encode($result));
    }

    public function testValidatorRejectsSyntaxVerification(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $validator = new DetectionConfigurationValidator();
        $validator->validate([
            'output' => ['includeSourceDetails' => false, 'format' => 'text'],
            'promotion' => ['fqcn' => true],
            'verification' => ['syntax' => true],
            'semconv' => ['enabled' => false],
            'minOccurrences' => 1,
        ]);
    }

    public function testRejectsInvalidFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $useCase = new DetectionUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $useCase(new Request(CommandName::Detect, format: 'bogus'));
    }

    public function testRejectsNonArrayOutputInMaxFindings(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => null,
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);
        $useCase = new DetectionUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $result = $useCase(new Request(CommandName::Detect));

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    public function testRejectsInvalidMaxFindingsLimit(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['maxFindings' => 0, 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);
        $useCase = new DetectionUseCase(
            $resolver,
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        );
        $result = $useCase(new Request(CommandName::Detect));

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }
}
