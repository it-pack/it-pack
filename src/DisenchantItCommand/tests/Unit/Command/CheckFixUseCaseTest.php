<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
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
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use JsonSchema\Validator;
use LogicException;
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
        );
        $useCase(new Request(CommandName::Detect));
    }

    /** @param class-string<Throwable> $exceptionClass */
    #[DataProvider('discoveryAndReaderFailures')]
    #[CodeceptionDataProvider('discoveryAndReaderFailures')]
    public function testDiscoveryAndReaderFailuresAreClassified(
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

        $checkUseCase = new CheckUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
        );
        $fixUseCase = new FixUseCase(
            $this->resolver(),
            $factory,
            $reader,
            new DisenchanterFactory(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
        );
        $checkResult = $checkUseCase(new Request(CommandName::Check));
        $fixResult = $fixUseCase(new Request(CommandName::Fix));
        foreach ([$checkResult, $fixResult] as $result) {
            self::assertSame(Status::Failed, $result->status);
            self::assertSame($code, $result->diagnostics[0]->code);
        }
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

    public function testRewriteFailureMapsToParseFailed(): void
    {
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['example.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn(['example.php' => ['content' => '<?php broken {', 'fingerprint' => 'abc']]);
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willThrowException(
            new ParseFailureException(previous: new RuntimeException('secret')),
        );
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        $detectorFactory->method('buildWithScope')->willReturn($disenchanter);

        $checkUseCase = new CheckUseCase(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
        );
        $fixUseCase = new FixUseCase(
            $this->resolver(),
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
        );
        $checkResult = $checkUseCase(new Request(CommandName::Check));
        $fixResult = $fixUseCase(new Request(CommandName::Fix));
        foreach ([$checkResult, $fixResult] as $result) {
            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::ParseFailed, $result->diagnostics[0]->code);
            self::assertFalse($result->complete);
            self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
        }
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
        )(new Request(CommandName::Check));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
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

    public function testApplyFailureRollsBackCommittedWrites(): void
    {
        $contentA = "<?php\nclass A {\n    public function value(): string { return 'private_token'; }\n}\n";
        $contentB = "<?php\nclass B {\n    public function value(): string { return 'private_token'; }\n}\n";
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
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path, array $snapshot, int $maxFileBytes): void {
                if ($path === 'b.php') {
                    throw new RuntimeException('secret');
                }
            },
        );
        $disenchanter = self::createStub(DisenchanterInterface::class);
        $disenchanter->method('rewrite')->willReturnCallback(static function (string $content): string {
            if (!str_contains($content, 'private_token')) {
                return $content;
            }

            return str_replace("return 'private_token';", 'return self::TOKEN;', $content)
                . "\n    private const TOKEN = 'private_token';";
        });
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
        );
        $result = $useCase(new Request(CommandName::Fix, ['a.php', 'b.php']));

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ApplyFailed, $result->diagnostics[0]->code);
        self::assertSame(DiagnosticCode::ApplyCheckFailed, $result->diagnostics[1]->code);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
        self::assertSame($contentA, (string) file_get_contents('/tmp/a.php'));
        @unlink('/tmp/a.php');
    }

    public function testRollbackContinuesAfterFailureAndReportsSafeDiagnostics(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        $content = self::sourceWithToken();
        $sources = [];
        foreach (['a.php', 'b.php', 'c.php'] as $path) {
            file_put_contents($root . '/' . $path, $content);
            $sources[$path] = ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644];
        }
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(array_keys($sources));
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $reader->method('assertUnchanged')->willReturnCallback(static function (string $path) use ($root): void {
            if ($path === 'c.php') {
                unlink($root . '/a.php');
                mkdir($root . '/a.php');
                throw new RuntimeException('secret diagnostic');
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
                new ResultFactory('text'),
            )(new Request(CommandName::Fix));
            self::assertSame(Status::Failed, $result->status);
            self::assertSame(
                [DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyCheckFailed, DiagnosticCode::RollbackFailed],
                array_map(
                    static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                    $result->diagnostics,
                ),
            );
            self::assertSame($content, file_get_contents($root . '/b.php'));
            $encoded = (string) json_encode($result);
            self::assertStringNotContainsString('secret', $encoded);
            self::assertStringNotContainsString('private_token', $encoded);
            self::assertStringNotContainsString($root, $encoded);
        } finally {
            rmdir($root . '/a.php');
            unlink($root . '/b.php');
            unlink($root . '/c.php');
            rmdir($root);
        }
    }

    public function testApplyRenameFailureReportsSafeStage(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-test-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/secret.php');
        $source = self::sourceWithToken();
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['secret.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn([
            'secret.php' => ['content' => $source, 'fingerprint' => 'abc', 'mode' => 0o100644],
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
                new ResultFactory('text'),
            )(new Request(CommandName::Fix));
            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::ApplyFailed, $result->diagnostics[0]->code);
            self::assertSame(DiagnosticCode::ApplyRenameFailed, $result->diagnostics[1]->code);
            self::assertStringNotContainsString('secret', (string) json_encode($result));
            self::assertStringNotContainsString('private_token', (string) json_encode($result));
        } finally {
            rmdir($root . '/secret.php');
            rmdir($root);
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
    private function buildUseCase(CommandName $command, array $sources): CheckUseCase|FixUseCase
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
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

        return new $useCaseClass(
            $resolver,
            $factory,
            $reader,
            $detectorFactory,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('text'),
        );
    }
}
