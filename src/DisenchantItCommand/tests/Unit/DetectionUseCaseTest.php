<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\RequestInterface;
use ItPack\DisenchantItCommand\Command\Status;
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
use JsonSchema\Validator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DetectionUseCase::class)]
final class DetectionUseCaseTest extends TestCase
{
    public function testCustomLimitsAreSharedByDiscoveryAndReader(): void
    {
        $root = sys_get_temp_dir();
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = $this->createMock(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->expects($this->once())->method('build')->with($root, 5, 100, 200, 50)->willReturn($discovery);
        $reader = $this->createMock(SourceReaderInterface::class);
        $reader->expects($this->once())->method('read')->with(['example.php'], 100, 200)->willReturn([]);

        $result = new DetectionUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            $root,
            $root,
            limits: new SourceLimits(5, 100, 200, 50),
        )(new Request(CommandName::Detect));

        self::assertSame(Status::Success, $result->status);
    }

    public function testDiscoveryAndReaderFailuresAreClassifiedAndRedacted(): void
    {
        foreach ([
            [new PathException('secret'), DiagnosticCode::PathInvalid],
            [new DiscoveryEmptyException('secret'), DiagnosticCode::DiscoveryEmpty],
            [new InputLimitException('secret'), DiagnosticCode::InputLimit],
            [new LogicException('secret'), DiagnosticCode::Internal],
        ] as [$exception, $code]) {
            foreach (['discovery', 'reader'] as $stage) {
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
                }
                $root = sys_get_temp_dir();
                $result = new DetectionUseCase(
                    $this->resolver(),
                    $factory,
                    $reader,
                    new DisenchanterFactory(),
                    $root,
                    $root,
                )(
                    new Request(CommandName::Detect),
                );
                self::assertSame(Status::Failed, $result->status);
                self::assertFalse($result->complete);
                self::assertSame($code, $result->diagnostics[0]->code);
                self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testResolverFailureAndInvalidRequestFormatsUseSafeOutput(): void
    {
        foreach ([null, 'text', 'json', 'yaml'] as $format) {
            foreach (
                [
                    new InvalidArgumentException('secret'),
                    new RuntimeException('secret'),
                    new LogicException('secret'),
                ] as $error
            ) {
                $request = new class ($format) implements RequestInterface {
                    public CommandName $command = CommandName::Detect;

                    public ?array $paths = null;

                    public ?string $config = null;

                    public ?bool $dryRun = null;

                    public ?array $excludes = null;

                    public function __construct(public ?string $format)
                    {
                    }
                };
                $resolver = self::createStub(ConfigurationResolverInterface::class);
                $resolver->method('resolve')->willThrowException($error);
                $result = new DetectionUseCase(
                    $resolver,
                    self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
                    self::createStub(SourceReaderInterface::class),
                    new DisenchanterFactory(),
                    '/root',
                    '/root',
                )($request);
                $expected = match (true) {
                    $error instanceof InvalidArgumentException => DiagnosticCode::ConfigInvalid,
                    $error instanceof RuntimeException => DiagnosticCode::ConfigRead,
                    default => DiagnosticCode::Internal,
                };
                self::assertSame($expected, $result->diagnostics[0]->code);
                self::assertSame(in_array($format, ['text', 'json'], true) ? $format : 'json', $result->outputFormat);
                self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
            }
        }
        $request = new class () implements RequestInterface {
            public CommandName $command = CommandName::Detect;

            public ?array $paths = null;

            public ?string $config = null;

            public ?bool $dryRun = null;

            public ?array $excludes = null;

            public ?string $format = 'yaml';
        };
        $result = new DetectionUseCase(
            $this->resolver(),
            self::createStub(ResolvedSourceDiscoveryFactoryInterface::class),
            self::createStub(SourceReaderInterface::class),
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
        )($request);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
        self::assertSame('json', $result->outputFormat);
    }

    public function testUnsupportedOptionsFailBeforeDiscovery(): void
    {
        foreach (['output', 'verification', 'semconv'] as $option) {
            $values = [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false],
                'minOccurrences' => 1,
            ];
            match ($option) {
                'output' => $values['output']['includeSourceDetails'] = true,
                'verification' => $values['verification']['syntax'] = true,
                'semconv' => $values['semconv']['enabled'] = true,
            };
            $resolver = self::createStub(ConfigurationResolverInterface::class);
            $resolver->method('resolve')->willReturn(['values' => $values, 'origins' => []]);
            $factory = $this->createMock(ResolvedSourceDiscoveryFactoryInterface::class);
            $factory->expects($this->never())->method('build');
            $reader = self::createStub(SourceReaderInterface::class);
            $result = new DetectionUseCase($resolver, $factory, $reader, new DisenchanterFactory(), '/root', '/root')(
                new Request(CommandName::Detect),
            );
            self::assertSame(Status::Invalid, $result->status);
            self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
        }
    }

    public function testFindingLimitFailsRatherThanReturningPartialSuccess(): void
    {
        $root = sys_get_temp_dir();
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => [
            'content' => '<?php class Example { function f() {'
                . str_repeat("consume('secret_token');\n", 10001)
                . '} }',
            'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
        ]]);
        $result = new DetectionUseCase($this->resolver(), $factory, $reader, new DisenchanterFactory(), $root, $root)(
            new Request(CommandName::Detect, ['example.php']),
        );

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertSame(DiagnosticCode::ReportLimit, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret_token', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testDetectionReportsOnlyOccurrencesMeetingPerFileThreshold(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'json', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false],
            'minOccurrences' => 2,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['first.php', 'second.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'first.php' => [
                'content' => "<?php class Example {\n"
                    . "function a() { return 'secret_token'; }\n"
                    . "function b() { return 'secret_token'; }\n"
                    . '}',
                'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
            ],
            'second.php' => [
                'content' => "<?php class Other { function a() { return 'secret_token'; } }",
                'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
            ],
        ]);

        $result = new DetectionUseCase($resolver, $factory, $reader, new DisenchanterFactory(), '/root', '/root')(
            new Request(CommandName::Detect),
        );

        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
        self::assertSame(['files' => 2, 'findings' => 2], $result->counts);
        self::assertSame(['first.php', 'first.php'], array_column($result->findings, 'path'));
        self::assertSame([2, 3], array_column($result->findings, 'line'));
        self::assertSame([], $result->changes);
        self::assertStringNotContainsString('secret_token', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testParseFailureDiscardsEarlierFindings(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['first.php', 'broken.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'first.php' => [
                'content' => "<?php class Example { function a() { return 'secret_token'; } }",
                'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
            ],
            'broken.php' => [
                'content' => '<?php class Broken {',
                'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
            ],
        ]);
        $root = sys_get_temp_dir();
        $result = new DetectionUseCase($this->resolver(), $factory, $reader, new DisenchanterFactory(), $root, $root)(
            new Request(CommandName::Detect),
        );

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertSame([], $result->changes);
        self::assertSame(DiagnosticCode::ParseFailed, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret_token', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testInvalidFindingPathYieldsPathInvalidNotParseFailed(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['first.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            '../evil.php' => [
                'content' => "<?php class Example { function a() { return 'secret_token'; } }",
                'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
            ],
        ]);
        $values = [
            'output' => ['format' => 'json', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false],
            'minOccurrences' => 1,
        ];
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => $values, 'origins' => []]);
        $root = sys_get_temp_dir();
        $result = new DetectionUseCase($resolver, $factory, $reader, new DisenchanterFactory(), $root, $root)(
            new Request(CommandName::Detect),
        );

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertSame(DiagnosticCode::PathInvalid, $result->diagnostics[0]->code);
    }

    public function testInjectedFactoryReceivesScopeAndDetectorProcessesSources(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'json', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => true],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => [
            'content' => '<?php', 'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
        ]]);
        $detector = $this->createMock(DisenchanterInterface::class);
        $detector->expects($this->once())->method('detect')->with('<?php', 'example.php')->willReturn([]);
        $factory = $this->createMock(ScopedDisenchanterFactoryInterface::class);
        $factory->expects($this->once())->method('buildWithScope')
            ->with(
                self::callback(
                    static fn (DisenchantScopeInterface $scope): bool => $scope->isConvertFqcnToClassConst(),
                ),
            )
            ->willReturn($detector);

        $result = new DetectionUseCase($resolver, $discoveryFactory, $reader, $factory, '/root', '/root')(
            new Request(CommandName::Detect),
        );
        self::assertSame(Status::Success, $result->status);
        self::assertSame(['files' => 1, 'findings' => 0], $result->counts);
    }

    public function testFactoryFailureIsReportedAsInternal(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn([]);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([]);
        $factory = $this->createMock(ScopedDisenchanterFactoryInterface::class);
        $factory->expects($this->once())->method('buildWithScope')->willThrowException(new RuntimeException());
        $root = sys_get_temp_dir();

        $result = new DetectionUseCase($this->resolver(), $discoveryFactory, $reader, $factory, $root, $root)(
            new Request(CommandName::Detect),
        );
        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
    }

    private function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }
}
