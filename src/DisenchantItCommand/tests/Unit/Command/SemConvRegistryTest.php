<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\CheckUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(CheckUseCase::class)]
#[CoversClass(FixUseCase::class)]
final class SemConvRegistryTest extends TestCase
{
    public function testFixCreatesMissingRegistryAndAppliesBothFiles(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $registryPath = $root . '/registry.php';
        try {
            $result = $this->useCase(CommandName::Fix, $root, $sources, ['enabled' => true, 'path' => $registryPath])(
                new Request(CommandName::Fix, ['a.php']),
            );

            self::assertSame(Status::Success, $result->status);
            self::assertTrue($result->complete);
            self::assertSame(2, $result->counts['applied'] ?? 0);
            self::assertFileExists($registryPath);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testFixUpdatesExistingRegistrySnapshot(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $registryPath = $root . '/registry.php';
        $other = "<?php\nclass Other {\n    public function value(): string { return 'other_token'; }\n}\n";
        $oldRegistry = \ItPack\DisenchantIt\Factory\DisenchanterFactory::create()
            ->build()
            ->rewriteWithSemConv($other, 1, null, 'other.php')
            ->semconvSource;
        file_put_contents($registryPath, $oldRegistry);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $snapshots = ['registry.php' => ['content' => $oldRegistry, 'fingerprint' => 'old', 'mode' => 0o100644]];
        try {
            $result = $this->useCase(
                CommandName::Fix,
                $root,
                $sources,
                ['enabled' => true, 'path' => $registryPath],
                registrySnapshots: $snapshots,
            )(new Request(CommandName::Fix, ['a.php']));

            self::assertSame(Status::Success, $result->status);
            self::assertSame(2, $result->counts['applied'] ?? 0);
            self::assertNotSame($oldRegistry, (string) file_get_contents($registryPath));
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testRegistryFirstApplyReportsPartialWhenSourceRevalidationFails(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $calls = 0;
        $assertUnchanged = static function () use (&$calls): void {
            if (++$calls > 1) {
                throw new RuntimeException('source changed');
            }
        };
        try {
            $result = $this->useCase(
                CommandName::Fix,
                $root,
                $sources,
                ['enabled' => true, 'path' => $root . '/registry.php'],
                assertUnchanged: $assertUnchanged,
            )(new Request(CommandName::Fix, ['a.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(ApplicationStatus::Partial, $result->application);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame(['registry.php'], $result->appliedPaths);
            self::assertSame(1, $result->counts['applied']);
            self::assertSame(DiagnosticCode::ApplyCheckFailed, $result->diagnostics[1]->code);
            self::assertFileExists($root . '/registry.php');
            self::assertSame($content, file_get_contents($root . '/a.php'));
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckReportsPathInvalidWhenRegistryPathIsOutsideRoot(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        try {
            $result = $this->useCase(CommandName::Check, $root, $sources, ['enabled' => true, 'path' => '/etc/hosts'])(
                new Request(CommandName::Check, ['a.php']),
            );

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::PathInvalid, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckReportsInputLimitWhenRegistryHasNoRemainingBytes(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        try {
            $result = $this->useCase(
                CommandName::Check,
                $root,
                $sources,
                ['enabled' => true, 'path' => $root . '/registry.php'],
                limits: new SourceLimits(maxTotalBytes: 5),
            )(new Request(CommandName::Check, ['a.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::InputLimit, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckUsesPromotionFactoryWhenFlagsAreDisabled(): void
    {
        $root = $this->makeRoot();
        $content = "<?php\nclass Widget {\n public function permissions(): int {\n"
            . "  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n";
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        try {
            $result = $this->useCase(
                CommandName::Check,
                $root,
                $sources,
                ['enabled' => false, 'path' => null],
                promotion: ['fqcn' => false, 'flagSets' => false, 'backedEnums' => true],
            )(new Request(CommandName::Check, ['a.php']));

            self::assertSame(Status::Success, $result->status);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckFailsWhenPromotionIsRequestedButFactoryCannotPromote(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $detectorFactory = self::createStub(ScopedDisenchanterFactoryInterface::class);
        try {
            $result = $this->useCase(
                CommandName::Check,
                $root,
                $sources,
                ['enabled' => false, 'path' => null],
                promotion: ['fqcn' => false, 'flagSets' => false, 'backedEnums' => true],
                detectorFactory: $detectorFactory,
            )(new Request(CommandName::Check, ['a.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::PlanFailed, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckReportsPlanLimitWhenRewrittenFileExceedsByteLimit(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        try {
            $result = $this->useCase(
                CommandName::Check,
                $root,
                $sources,
                ['enabled' => false, 'path' => null],
                limits: new SourceLimits(maxFileBytes: 10),
            )(new Request(CommandName::Check, ['a.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::PlanLimit, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckReportsPathInvalidForUnsafeSourcePath(): void
    {
        $root = $this->makeRoot();
        $sources = ['../evil.php' => ['content' => '<?php', 'fingerprint' => 'abc']];
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['../evil.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturn($sources);
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
                'scope' => [],
            ],
            'origins' => [],
        ]);
        try {
            $result = new CheckUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
            )(new Request(CommandName::Check, ['../evil.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::PathInvalid, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    public function testCheckReportsInternalWhenVerifierThrowsUnexpectedThrowable(): void
    {
        $root = $this->makeRoot();
        $content = $this->sourceWithToken();
        file_put_contents($root . '/a.php', $content);
        $sources = ['a.php' => ['content' => $content, 'fingerprint' => 'abc', 'mode' => 0o100644]];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willThrowException(new RuntimeException('boom'));
        try {
            $result = $this->useCase(
                CommandName::Check,
                $root,
                $sources,
                ['enabled' => false, 'path' => null],
                verifySyntax: true,
                verifier: $verifier,
            )(new Request(CommandName::Check, ['a.php']));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        } finally {
            $this->removeRoot($root);
        }
    }

    private function makeRoot(): string
    {
        $root = sys_get_temp_dir() . '/disenchant-semconv-' . bin2hex(random_bytes(8));
        mkdir($root);

        return $root;
    }

    private function removeRoot(string $root): void
    {
        $files = glob($root . '/*');
        foreach ($files === false ? [] : $files as $file) {
            @unlink($file);
        }
        @rmdir($root);
    }

    private function sourceWithToken(): string
    {
        return "<?php\n"
            . "class Example {\n"
            . "    public function value(): string { return 'private_token'; }\n"
            . "}\n";
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device?: int, inode?: int, mode?: int}> $sources
     * @param array{enabled: bool, path: ?string} $semconv
     * @param array<string, bool> $promotion
     * @param array<string, array{content: string, fingerprint: string, device?: int, inode?: int, mode?: int}> $registrySnapshots
     */
    private function useCase(
        CommandName $command,
        string $root,
        array $sources,
        array $semconv,
        array $promotion = ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
        ?SourceLimits $limits = null,
        bool $verifySyntax = false,
        ?SyntaxVerifierInterface $verifier = null,
        ?ScopedDisenchanterFactoryInterface $detectorFactory = null,
        array $registrySnapshots = [],
        ?Closure $assertUnchanged = null,
    ): CheckUseCase|FixUseCase {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => $promotion,
                'verification' => ['syntax' => $verifySyntax],
                'semconv' => $semconv,
                'minOccurrences' => 1,
                'scope' => [],
            ],
            'origins' => [],
        ]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(array_keys($sources));
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        if ($assertUnchanged instanceof Closure) {
            $reader->method('assertUnchanged')->willReturnCallback($assertUnchanged);
        }
        $reader->method('read')->willReturnCallback(
            static function (array $paths) use ($sources, $registrySnapshots): array {
                $result = [];
                foreach ($paths as $path) {
                    if (!is_string($path)) {
                        continue;
                    }
                    if (array_key_exists($path, $registrySnapshots)) {
                        $result[$path] = $registrySnapshots[$path];

                        continue;
                    }
                    if (isset($sources[$path])) {
                        $result[$path] = $sources[$path];
                    }
                }

                return $result;
            },
        );

        $useCaseClass = $command === CommandName::Check ? CheckUseCase::class : FixUseCase::class;

        return new $useCaseClass(
            $resolver,
            $factory,
            $reader,
            $detectorFactory ?? new DisenchanterFactory(),
            $root,
            $root,
            resultFactory: new ResultFactory('text'),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
            limits: $limits ?? new SourceLimits(),
            verifier: $verifier,
        );
    }
}
