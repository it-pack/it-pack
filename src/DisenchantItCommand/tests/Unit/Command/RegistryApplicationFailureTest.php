<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\ChangeInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FixUseCase::class)]
final class RegistryApplicationFailureTest extends TestCase
{
    private const string SOURCE = "<?php\nclass Example {\n"
        . "    public function value(): string { return 'magic_value'; }\n}\n";

    private const string REGISTRY = "<?php\nnamespace Generated;\ninterface SemConv {}\n";

    /** @return iterable<string, array{bool, string}> */
    public static function registryWriteFailures(): iterable
    {
        yield 'new registry short write' => [false, 'short'];
        yield 'existing registry short write' => [true, 'short'];
        yield 'new registry directory permission' => [false, 'permission'];
        yield 'existing registry directory permission' => [true, 'permission'];
    }

    #[DataProvider('registryWriteFailures')]
    #[CodeceptionDataProvider('registryWriteFailures')]
    #[RunInSeparateProcess]
    public function testRegistryStagingFailureLeavesDestinationsUntouched(bool $existing, string $failure): void
    {
        if ($failure === 'short'
            && (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal_get_handler'))) {
            self::markTestSkipped('POSIX resource limits and signal handling are required.');
        }
        $root = sys_get_temp_dir() . '/disenchant-registry-write-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/generated');
        file_put_contents($root . '/sample.php', self::SOURCE);
        if ($existing) {
            file_put_contents($root . '/generated/registry.php', self::REGISTRY);
        }
        try {
            if ($failure === 'permission') {
                // Make the project root unwritable before FixUseCase creates the staging directory
                chmod($root, 0o500);
                clearstatcache(true, $root);
                $writable = is_writable($root);
                chmod($root, 0o700);
                if ($writable) {
                    self::markTestSkipped('The executing account bypasses directory permissions.');
                }
            }
            $resolver = self::createStub(ConfigurationResolverInterface::class);
            $resolver->method('resolve')->willReturn(['values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => true, 'path' => $root . '/generated/registry.php'],
                'minOccurrences' => 1,
            ], 'origins' => []]);
            $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
            $discovery->method('discover')->willReturn(['sample.php']);
            $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
            $factory->method('build')->willReturn($discovery);
            $actualReader = new SourceReader($root);
            $reader = self::createStub(SourceReaderInterface::class);
            $reader->method('read')->willReturnCallback($actualReader->read(...));
            $limits = $failure === 'short' ? posix_getrlimit() : null;
            $signalHandler = $failure === 'short' ? pcntl_signal_get_handler(SIGXFSZ) : null;
            $soft = POSIX_RLIMIT_INFINITY;
            $hard = POSIX_RLIMIT_INFINITY;
            if ($failure === 'short') {
                self::assertIsArray($limits);
                $soft = $limits['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['soft filesize'];
                $hard = $limits['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $limits['hard filesize'];
                self::assertIsInt($soft);
                self::assertIsInt($hard);
            }
            $reader->method('assertUnchanged')->willReturnCallback(
                static function (string $path, array $snapshot, int $limit) use (
                    $actualReader,
                    $existing,
                    $failure,
                    $root,
                    $hard,
                ): void {
                    self::assertIsString($snapshot['content']);
                    self::assertIsString($snapshot['fingerprint']);
                    self::assertIsInt($snapshot['device']);
                    self::assertIsInt($snapshot['inode']);
                    self::assertIsInt($snapshot['mode']);
                    $actualReader->assertUnchanged($path, $snapshot, $limit);
                    if ($path !== ($existing ? 'generated/registry.php' : 'sample.php')) {
                        return;
                    }
                    if ($failure === 'permission') {
                        chmod($root . '/generated', 0o500);
                    } else {
                        pcntl_signal(SIGXFSZ, SIG_IGN);
                        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 1, $hard));
                    }
                },
            );
            try {
                $result = new FixUseCase(
                    $resolver,
                    $factory,
                    $reader,
                    new DisenchanterFactory(),
                    $root,
                    $root,
                    new ResultFactory('text'),
                    new ScopeConfigurationFactory(),
                )(new Request(CommandName::Fix));
            } finally {
                chmod($root, 0o700);
                chmod($root . '/generated', 0o700);
                if ($failure === 'short') {
                    posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
                    self::assertNotNull($signalHandler);
                    pcntl_signal(SIGXFSZ, $signalHandler);
                }
            }
            self::assertSame(Status::Failed, $result->status);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame([], $result->appliedPaths);
            self::assertSame(0, $result->counts['applied']);
            self::assertSame(
                $failure === 'short' ? DiagnosticCode::ApplyWriteFailed : DiagnosticCode::ApplyTempFailed,
                $result->diagnostics[1]->code,
            );
            self::assertSame(self::SOURCE, file_get_contents($root . '/sample.php'));
            if ($existing) {
                self::assertSame(self::REGISTRY, file_get_contents($root . '/generated/registry.php'));
            } else {
                self::assertFileDoesNotExist($root . '/generated/registry.php');
            }
            self::assertSame([], glob($root . '/generated/.disenchant-*'));
        } finally {
            @chmod($root . '/generated', 0o700);
            @unlink($root . '/sample.php');
            @unlink($root . '/generated/registry.php');
            @rmdir($root . '/generated');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{bool, int, list<string>}> */
    public static function registryInterruptions(): iterable
    {
        yield 'new registry before application' => [false, 0, []];
        yield 'existing registry before application' => [true, 0, []];
        yield 'new registry after preflight' => [false, -1, []];
        yield 'existing registry after preflight' => [true, -1, []];
        yield 'new registry applied' => [false, 1, ['registry.php']];
        yield 'existing registry applied' => [true, 1, ['registry.php']];
        yield 'new registry and first source applied' => [false, 2, ['registry.php', 'a.php']];
        yield 'existing registry and first source applied' => [true, 2, ['registry.php', 'a.php']];
    }

    /** @param list<string> $applied */
    #[DataProvider('registryInterruptions')]
    #[CodeceptionDataProvider('registryInterruptions')]
    public function testInterruptionReportsRegistryApplicationBoundary(
        bool $existing,
        int $stopAfter,
        array $applied,
    ): void {
        $root = sys_get_temp_dir() . '/disenchant-registry-interrupt-' . bin2hex(random_bytes(8));
        mkdir($root);
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($root . '/a.php', self::SOURCE);
        file_put_contents($root . '/b.php', $second);
        if ($existing) {
            file_put_contents($root . '/registry.php', self::REGISTRY);
        }
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => true, 'path' => $root . '/registry.php'],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $actualReader = new SourceReader($root);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback($actualReader->read(...));
        $preflightFinished = false;
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path, array $snapshot, int $limit) use ($actualReader, &$preflightFinished): void {
                /** @var array{content: string, fingerprint: string, device: int, inode: int, mode: int} $snapshot */
                $actualReader->assertUnchanged($path, $snapshot, $limit);
                if ($path === 'b.php') {
                    $preflightFinished = true;
                }
            },
        );

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
                interrupt: static function () use ($root, $stopAfter, &$preflightFinished): bool {
                    if ($stopAfter === -1) {
                        return $preflightFinished;
                    }
                    if ($stopAfter === 0) {
                        return true;
                    }
                    $registry = (string) @file_get_contents($root . '/registry.php');
                    if (!str_contains($registry, 'MAGIC_VALUE')) {
                        return false;
                    }
                    return $stopAfter === 1 || file_get_contents($root . '/a.php') !== self::SOURCE;
                },
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Interrupted, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(
                $applied === [] ? ApplicationStatus::NotAttempted : ApplicationStatus::Partial,
                $result->application,
            );
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($applied, $result->appliedPaths);
            self::assertSame(count($applied), $result->counts['applied']);
            if ($stopAfter !== 0) {
                $paths = array_map(static function (ChangeInterface $change): string {
                    self::assertInstanceOf(Change::class, $change);

                    return $change->path;
                }, $result->changes);
                sort($paths);
                self::assertSame(['a.php', 'b.php', 'registry.php'], $paths);
            }
            self::assertSame([DiagnosticCode::Interrupted], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            if ($stopAfter <= 0 && !$existing) {
                self::assertFileDoesNotExist($root . '/registry.php');
            } elseif ($stopAfter <= 0) {
                self::assertSame(self::REGISTRY, file_get_contents($root . '/registry.php'));
            } else {
                self::assertStringContainsString('MAGIC_VALUE', (string) file_get_contents($root . '/registry.php'));
            }
            self::assertSame($stopAfter < 2, file_get_contents($root . '/a.php') === self::SOURCE);
            self::assertSame($second, file_get_contents($root . '/b.php'));
            self::assertSame([], glob($root . '/.disenchant-*'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @unlink($root . '/registry.php');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function unchangedRegistryFailures(): iterable
    {
        yield 'before first source' => [1, []];
        yield 'before second source' => [2, ['a.php']];
    }

    /** @param list<string> $applied */
    #[DataProvider('unchangedRegistryFailures')]
    #[CodeceptionDataProvider('unchangedRegistryFailures')]
    public function testUnchangedRegistryIsGuardedBeforeEachSource(int $failureCheck, array $applied): void
    {
        $root = sys_get_temp_dir() . '/disenchant-registry-dependency-' . bin2hex(random_bytes(8));
        mkdir($root);
        $second = str_replace('Example', 'Second', self::SOURCE);
        file_put_contents($root . '/a.php', self::SOURCE);
        file_put_contents($root . '/b.php', $second);
        $registry = \ItPack\DisenchantIt\Factory\DisenchanterFactory::create()->build()
            ->rewriteWithSemConv(self::SOURCE, 1, null, 'a.php')->semconvSource;
        file_put_contents($root . '/registry.php', $registry);
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => true, 'path' => $root . '/registry.php'],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $actualReader = new SourceReader($root);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback($actualReader->read(...));
        $checks = 0;
        $check = static function (string $path, array $snapshot, int $limit) use (
            $root,
            $failureCheck,
            $actualReader,
            &$checks,
        ): void {
            if ($path === 'registry.php' && ++$checks === $failureCheck) {
                file_put_contents($root . '/registry.php', 'concurrent change');
            }
            self::assertIsString($snapshot['content']);
            self::assertIsString($snapshot['fingerprint']);
            self::assertIsInt($snapshot['device']);
            self::assertIsInt($snapshot['inode']);
            self::assertIsInt($snapshot['mode']);
            $actualReader->assertUnchanged($path, $snapshot, $limit);
        };
        $reader->method('assertUnchanged')->willReturnCallback($check);

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertSame(
                $applied === [] ? ApplicationStatus::NotAttempted : ApplicationStatus::Partial,
                $result->application,
            );
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($applied, $result->appliedPaths);
            self::assertSame(count($applied), $result->counts['applied']);
            self::assertSame(DiagnosticCode::ApplyCheckFailed, $result->diagnostics[1]->code);
            self::assertSame('concurrent change', file_get_contents($root . '/registry.php'));
            self::assertSame($second, file_get_contents($root . '/b.php'));
            self::assertSame($applied === [], file_get_contents($root . '/a.php') === self::SOURCE);
            self::assertSame([], glob($root . '/.disenchant-*'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @unlink($root . '/registry.php');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{string, int, list<string>}|array{string, int, list<string>, string}> */
    public static function fingerprintFailures(): iterable
    {
        yield 'registry before staging' => ['generated/registry.php', 1, []];
        yield 'registry after staging' => ['generated/registry.php', 2, []];
        yield 'registry inode replaced with identical bytes' => ['generated/registry.php', 2, [], 'inode'];
        yield 'written registry changes before first source' => [
            'generated/registry.php', 4, ['generated/registry.php'],
        ];
        yield 'written registry changes before later source' => [
            'generated/registry.php', 5, ['generated/registry.php', 'a.php'],
        ];
        yield 'first source preflight' => ['a.php', 1, []];
        yield 'first source before staging' => ['a.php', 2, ['generated/registry.php']];
        yield 'first source after staging' => ['a.php', 3, ['generated/registry.php']];
        yield 'later source preflight' => ['b.php', 1, []];
        yield 'later source before staging' => ['b.php', 2, ['generated/registry.php', 'a.php']];
        yield 'later source after staging' => ['b.php', 3, ['generated/registry.php', 'a.php']];
    }

    /** @param list<string> $applied */
    #[DataProvider('fingerprintFailures')]
    #[CodeceptionDataProvider('fingerprintFailures')]
    public function testRealFingerprintGuardRejectsChangedDestination(
        string $changedPath,
        int $failureCheck,
        array $applied,
        string $mutation = 'content',
    ): void {
        $root = sys_get_temp_dir() . '/disenchant-fingerprint-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/generated');
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($root . '/a.php', self::SOURCE);
        file_put_contents($root . '/b.php', $second);
        file_put_contents($root . '/generated/registry.php', self::REGISTRY);
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => true, 'path' => $root . '/generated/registry.php'],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $actualReader = new SourceReader($root);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback($actualReader->read(...));
        $checks = 0;
        $check = static function (string $path, array $snapshot, int $limit) use (
            $root,
            $changedPath,
            $failureCheck,
            $mutation,
            $actualReader,
            &$checks,
        ): void {
            if ($path === $changedPath && ++$checks === $failureCheck) {
                if ($mutation === 'inode') {
                    rename($root . '/' . $path, $root . '/original-registry.php');
                    file_put_contents($root . '/' . $path, self::REGISTRY);
                } else {
                    file_put_contents($root . '/' . $path, 'concurrent change');
                }
            }
            self::assertIsString($snapshot['content']);
            self::assertIsString($snapshot['fingerprint']);
            self::assertIsInt($snapshot['device']);
            self::assertIsInt($snapshot['inode']);
            self::assertIsInt($snapshot['mode']);
            $actualReader->assertUnchanged($path, $snapshot, $limit);
        };
        $reader->method('assertUnchanged')->willReturnCallback($check);

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(
                $applied === [] ? ApplicationStatus::NotAttempted : ApplicationStatus::Partial,
                $result->application,
            );
            self::assertSame(count($applied), $result->counts['applied']);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($applied, $result->appliedPaths);
            self::assertSame([DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyCheckFailed], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            self::assertSame(
                $mutation === 'inode' ? self::REGISTRY : 'concurrent change',
                file_get_contents($root . '/' . $changedPath),
            );
            $plannedPaths = array_map(static function (ChangeInterface $change): string {
                self::assertInstanceOf(Change::class, $change);

                return $change->path;
            }, $result->changes);
            sort($plannedPaths);
            self::assertSame(['a.php', 'b.php', 'generated/registry.php'], $plannedPaths);
            if ($changedPath !== 'generated/registry.php' && in_array('generated/registry.php', $applied, true)) {
                self::assertStringContainsString(
                    'MAGIC_VALUE',
                    (string) file_get_contents($root . '/generated/registry.php'),
                );
            }
            if ($changedPath !== 'a.php' && !in_array('a.php', $applied, true)) {
                self::assertSame(self::SOURCE, file_get_contents($root . '/a.php'));
            }
            if ($changedPath !== 'b.php') {
                self::assertSame($second, file_get_contents($root . '/b.php'));
            }
            self::assertSame([], glob($root . '/.disenchant-*'));
            self::assertSame([], glob($root . '/generated/.disenchant-*'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @unlink($root . '/generated/registry.php');
            @unlink($root . '/original-registry.php');
            @rmdir($root . '/generated');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{string, DiagnosticCode, list<string>}> */
    public static function failurePositions(): iterable
    {
        yield 'registry staging directory disappears' => ['staging', DiagnosticCode::ApplyTempFailed, []];
        yield 'registry changes after staging' => ['registry', DiagnosticCode::ApplyCheckFailed, []];
        yield 'registry replacement fails' => ['replacement', DiagnosticCode::ApplyRenameFailed, []];
        yield 'first source replacement fails' => [
            'first-source-replacement', DiagnosticCode::ApplyRenameFailed, ['generated/registry.php'],
        ];
        yield 'later source changes after staging' => [
            'source', DiagnosticCode::ApplyCheckFailed, ['generated/registry.php', 'a.php'],
        ];
        yield 'later source replacement fails' => [
            'source-replacement', DiagnosticCode::ApplyRenameFailed, ['generated/registry.php', 'a.php'],
        ];
    }

    /** @param list<string> $applied */
    #[DataProvider('failurePositions')]
    #[CodeceptionDataProvider('failurePositions')]
    public function testFailurePositionReportsOnlyAppliedDestinations(
        string $position,
        DiagnosticCode $failure,
        array $applied,
    ): void {
        $root = sys_get_temp_dir() . '/disenchant-registry-position-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/generated');
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($root . '/a.php', self::SOURCE);
        file_put_contents($root . '/b.php', $second);
        file_put_contents($root . '/generated/registry.php', self::REGISTRY);
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => true, 'path' => $root . '/generated/registry.php'],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $actualReader = new SourceReader($root);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback($actualReader->read(...));
        $registryChecks = 0;
        $sourceChecks = 0;
        $stagedAtFailure = false;
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path) use (
                $root,
                $position,
                &$registryChecks,
                &$sourceChecks,
                &$stagedAtFailure,
            ): void {
                if ($path === 'generated/registry.php') {
                    ++$registryChecks;
                    if ($position === 'staging' && $registryChecks === 1) {
                        rename($root . '/generated', $root . '/moved');
                    }
                    if ($position === 'registry' && $registryChecks === 3) {
                        $files = glob($root . '/generated/.disenchant-*');
                        $stagedAtFailure = $files !== false && count($files) === 1;
                        throw new RuntimeException('registry changed');
                    }
                    if ($position === 'replacement' && $registryChecks === 3) {
                        $files = glob($root . '/generated/.disenchant-*');
                        $stagedAtFailure = $files !== false && count($files) === 1;
                        rename($root . '/generated/registry.php', $root . '/generated/original.php');
                        mkdir($root . '/generated/registry.php');
                    }
                }
                $sourcePath = $position === 'first-source-replacement' ? 'a.php' : 'b.php';
                if (in_array($position, ['source', 'source-replacement', 'first-source-replacement'], true)
                    && $path === $sourcePath && ++$sourceChecks === 3) {
                    $files = glob($root . '/.disenchant-*');
                    $stagedAtFailure = $files !== false && count($files) === 1;
                    if ($position === 'source') {
                        throw new RuntimeException('source changed');
                    }
                    rename($root . '/' . $sourcePath, $root . '/original-' . $sourcePath);
                    mkdir($root . '/' . $sourcePath);
                }
            },
        );

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(
                $applied === [] ? ApplicationStatus::NotAttempted : ApplicationStatus::Partial,
                $result->application,
            );
            self::assertSame(count($applied), $result->counts['applied']);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($applied, $result->appliedPaths);
            self::assertSame([DiagnosticCode::ApplyFailed, $failure], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            $paths = array_map(static function (ChangeInterface $change): string {
                self::assertInstanceOf(Change::class, $change);

                return $change->path;
            }, $result->changes);
            sort($paths);
            self::assertSame(['a.php', 'b.php', 'generated/registry.php'], $paths);
            self::assertSame($position !== 'staging', $stagedAtFailure);
            $secondPath = $position === 'source-replacement' ? '/original-b.php' : '/b.php';
            self::assertSame($second, file_get_contents($root . $secondPath));
            if (in_array($position, ['source', 'source-replacement', 'first-source-replacement'], true)) {
                if ($position === 'first-source-replacement') {
                    self::assertSame(self::SOURCE, file_get_contents($root . '/original-a.php'));
                } else {
                    self::assertNotSame(self::SOURCE, file_get_contents($root . '/a.php'));
                }
                self::assertStringContainsString(
                    'MAGIC_VALUE',
                    (string) file_get_contents($root . '/generated/registry.php'),
                );
            } else {
                self::assertSame(self::SOURCE, file_get_contents($root . '/a.php'));
                $directory = $position === 'staging' ? 'moved' : 'generated';
                $name = $position === 'replacement' ? 'original.php' : 'registry.php';
                self::assertSame(self::REGISTRY, file_get_contents($root . '/' . $directory . '/' . $name));
            }
            self::assertSame([], glob($root . '/.disenchant-*'));
            self::assertSame([], glob($root . '/generated/.disenchant-*'));
        } finally {
            @unlink($root . '/a.php');
            @rmdir($root . '/a.php');
            @unlink($root . '/original-a.php');
            @unlink($root . '/b.php');
            @rmdir($root . '/b.php');
            @unlink($root . '/original-b.php');
            @unlink($root . '/generated/registry.php');
            @rmdir($root . '/generated/registry.php');
            @unlink($root . '/generated/original.php');
            @unlink($root . '/moved/registry.php');
            @rmdir($root . '/generated');
            @rmdir($root . '/moved');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{bool, bool}|array{bool, bool, string}> */
    public static function applicationFailures(): iterable
    {
        yield 'new registry destination appears' => [false, false];
        yield 'existing registry changes' => [true, false];
        yield 'new registry applied before source failure' => [false, true];
        yield 'existing registry applied before source failure' => [true, true];
        yield 'new registry changes before source' => [false, true, 'registry'];
        yield 'existing registry changes before source' => [true, true, 'registry'];
        yield 'new registry readback fails' => [false, true, 'readback'];
        yield 'existing registry readback fails' => [true, true, 'readback'];
    }

    #[DataProvider('applicationFailures')]
    #[CodeceptionDataProvider('applicationFailures')]
    public function testRegistryApplicationFailures(bool $existing, bool $failSource, string $failure = 'source'): void
    {
        $root = sys_get_temp_dir() . '/disenchant-registry-failure-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/sample.php', self::SOURCE);
        if ($existing) {
            file_put_contents($root . '/registry.php', self::REGISTRY);
        }
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => true, 'path' => $root . '/registry.php'],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['sample.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $actualReader = new SourceReader($root);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback(
            static function (array $paths, int $fileLimit, int $totalLimit) use (
                $actualReader,
                $root,
                $failure,
            ): array {
                if ($failure === 'readback' && $paths === ['registry.php']
                    && str_contains((string) @file_get_contents($root . '/registry.php'), 'MAGIC_VALUE')) {
                    throw new RuntimeException('readback failure');
                }
                $selected = $paths === ['registry.php'] ? ['registry.php'] : ['sample.php'];
                return $actualReader->read($selected, $fileLimit, $totalLimit);
            },
        );
        $sourceChecks = 0;
        $check = static function (string $path) use ($root, $existing, $failSource, $failure, &$sourceChecks): void {
            if ($failure === 'registry' && $path === 'registry.php'
                && str_contains((string) @file_get_contents($root . '/registry.php'), 'MAGIC_VALUE')) {
                throw new RuntimeException('registry changed');
            }
            if ($path === 'sample.php') {
                ++$sourceChecks;
            }
            if (!$failSource && (($existing && $path === 'registry.php') || (!$existing && $path === 'sample.php'))) {
                file_put_contents($root . '/registry.php', 'concurrent secret');
                if ($existing) {
                    throw new RuntimeException('sensitive failure');
                }
            }
            if ($failSource && $path === 'sample.php' && $sourceChecks >= 2) {
                throw new RuntimeException('sensitive failure');
            }
        };
        $reader->method('assertUnchanged')->willReturnCallback($check);

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertSame(
                $failSource ? ApplicationStatus::Partial : ApplicationStatus::NotAttempted,
                $result->application,
            );
            self::assertSame($failSource ? 1 : 0, $result->counts['applied']);
            self::assertSame([DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyCheckFailed], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($failSource ? ['registry.php'] : [], $result->appliedPaths);
            self::assertSame(self::SOURCE, file_get_contents($root . '/sample.php'));
            $registry = file_get_contents($root . '/registry.php');
            self::assertIsString($registry);
            if ($failSource) {
                self::assertStringContainsString('MAGIC_VALUE', $registry);
            } else {
                self::assertSame('concurrent secret', $registry);
            }
            self::assertSame([], glob($root . '/.disenchant-*'));
            self::assertStringNotContainsString('secret', (string) json_encode($result));
        } finally {
            @unlink($root . '/sample.php');
            @unlink($root . '/registry.php');
            @rmdir($root);
        }
    }
}
