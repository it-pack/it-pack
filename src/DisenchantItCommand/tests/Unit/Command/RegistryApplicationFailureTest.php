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

    /** @return iterable<string, array{int, list<string>}> */
    public static function newRegistryChanges(): iterable
    {
        yield 'before first source' => [1, ['registry.php']];
        yield 'before second source' => [2, ['registry.php', 'a.php']];
    }

    /** @param list<string> $applied */
    #[DataProvider('newRegistryChanges')]
    #[CodeceptionDataProvider('newRegistryChanges')]
    public function testNewRegistryIsGuardedBeforeEachSource(int $position, array $applied): void
    {
        $root = sys_get_temp_dir() . '/disenchant-new-registry-' . bin2hex(random_bytes(8));
        mkdir($root);
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($root . '/a.php', self::SOURCE);
        file_put_contents($root . '/b.php', $second);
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
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path, array $snapshot, int $limit) use (
                $root,
                $position,
                $actualReader,
                &$checks,
            ): void {
                if ($path === 'registry.php' && ++$checks === $position) {
                    file_put_contents($root . '/registry.php', 'concurrent change');
                }
                self::assertIsString($snapshot['content']);
                self::assertIsString($snapshot['fingerprint']);
                self::assertIsInt($snapshot['device']);
                self::assertIsInt($snapshot['inode']);
                self::assertIsInt($snapshot['mode']);
                $actualReader->assertUnchanged($path, $snapshot, $limit);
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
            self::assertSame(ApplicationStatus::Partial, $result->application);
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($applied, $result->appliedPaths);
            self::assertSame(count($applied), $result->counts['applied']);
            self::assertSame(DiagnosticCode::ApplyCheckFailed, $result->diagnostics[1]->code);
            self::assertSame('concurrent change', file_get_contents($root . '/registry.php'));
            self::assertSame($position === 1, file_get_contents($root . '/a.php') === self::SOURCE);
            self::assertSame($second, file_get_contents($root . '/b.php'));
            self::assertSame([], glob($root . '/.disenchant-*'));
        } finally {
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @unlink($root . '/registry.php');
            @rmdir($root);
        }
    }

    public function testInterruptionDuringLaterStagingCleansEarlierFiles(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-staging-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/a.php', self::SOURCE);
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($root . '/b.php', $second);
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn(['values' => [
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => ['fqcn' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false],
            'minOccurrences' => 1,
        ], 'origins' => []]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['a.php', 'b.php']);
        $factory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $factory->method('build')->willReturn($discovery);
        $sawStagedFile = false;

        try {
            $result = new FixUseCase(
                $resolver,
                $factory,
                new SourceReader($root),
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
                interrupt: static function () use ($root, &$sawStagedFile): bool {
                    $sawStagedFile = glob($root . '/.disenchant-tmp-*') !== [];
                    return $sawStagedFile;
                },
            )(new Request(CommandName::Fix));

            self::assertSame(Status::Interrupted, $result->status);
            self::assertTrue($sawStagedFile);
            self::assertSame(ApplicationStatus::NotAttempted, $result->application);
            self::assertSame(self::SOURCE, file_get_contents($root . '/a.php'));
            self::assertSame($second, file_get_contents($root . '/b.php'));
            self::assertSame([], glob($root . '/.disenchant-tmp-*'));
        } finally {
            $tempFiles = glob($root . '/.disenchant-tmp-*');
            foreach ($tempFiles === false ? [] : $tempFiles as $temp) {
                @unlink($temp);
            }
            @unlink($root . '/a.php');
            @unlink($root . '/b.php');
            @rmdir($root);
        }
    }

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
            // Both short write and permission failures manifest as write failures during staging
            self::assertSame(DiagnosticCode::ApplyWriteFailed, $result->diagnostics[1]->code);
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
        yield 'before first source' => [2, []];
        yield 'before second source' => [3, ['a.php']];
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
        yield 'registry inventory revalidation' => ['generated/registry.php', 1, []];
        yield 'registry destination preflight' => ['generated/registry.php', 2, []];
        yield 'registry inode replaced at preflight' => ['generated/registry.php', 2, [], 'inode'];
        yield 'registry pre-publication before a.php' => [
            'generated/registry.php', 5, ['generated/registry.php'],
        ];
        yield 'registry pre-publication before b.php' => [
            'generated/registry.php', 6, ['generated/registry.php', 'a.php'],
        ];
        yield 'a.php inventory revalidation' => ['a.php', 1, []];
        yield 'a.php destination preflight' => ['a.php', 2, []];
        yield 'a.php before publication' => ['a.php', 3, ['generated/registry.php']];
        yield 'b.php inventory revalidation' => ['b.php', 1, []];
        yield 'b.php destination preflight' => ['b.php', 2, []];
        yield 'b.php before publication' => ['b.php', 3, ['generated/registry.php', 'a.php']];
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
        yield 'temp file creation fails' => ['staging', DiagnosticCode::ApplyWriteFailed, []];
        yield 'registry changes after preflight' => ['registry', DiagnosticCode::ApplyCheckFailed, []];
        yield 'registry replacement fails' => ['replacement', DiagnosticCode::ApplyRenameFailed, []];
        yield 'first source replacement fails' => [
            'first-source-replacement', DiagnosticCode::ApplyRenameFailed, ['generated/registry.php'],
        ];
        yield 'later source changes after preflight' => [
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

        // For staging failure: make generated directory unwritable before the fix operation
        $stagingPermissionsChanged = false;
        if ($position === 'staging') {
            chmod($root . '/generated', 0o500);
            clearstatcache(true, $root . '/generated');
            $writable = is_writable($root . '/generated');
            if ($writable) {
                chmod($root . '/generated', 0o700);
                self::markTestSkipped('The executing account bypasses directory permissions.');
            }
            $stagingPermissionsChanged = true;
        }

        $registryChecks = 0;
        $sourceChecks = 0;
        $reader->method('assertUnchanged')->willReturnCallback(
            static function (string $path) use (
                $root,
                $position,
                &$registryChecks,
                &$sourceChecks,
            ): void {
                if ($path === 'generated/registry.php') {
                    ++$registryChecks;
                    // For staging, permissions are already set before the fix operation
                    if ($position === 'registry' && $registryChecks === 3) {
                        throw new RuntimeException('registry changed');
                    }
                    if ($position === 'replacement' && $registryChecks === 3) {
                        rename($root . '/generated/registry.php', $root . '/generated/original.php');
                        mkdir($root . '/generated/registry.php');
                    }
                }
                $sourcePath = $position === 'first-source-replacement' ? 'a.php' : 'b.php';
                if (in_array($position, ['source', 'source-replacement', 'first-source-replacement'], true)
                    && $path === $sourcePath && ++$sourceChecks === 3) {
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
            if ($position === 'staging') {
                // Temp file creation failed, no staging files created
                self::assertSame([], glob($root . '/generated/.disenchant-tmp-*.php'));
            }
            // Note: temp files are cleaned up after fix use case completes, so we don't check for them here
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
            } elseif ($position === 'replacement') {
                // Registry replacement failed: generated/registry.php is a directory, original content at generated/original.php
                self::assertTrue(is_dir($root . '/generated/registry.php'));
                self::assertSame(self::REGISTRY, file_get_contents($root . '/generated/original.php'));
            } else {
                self::assertSame(self::SOURCE, file_get_contents($root . '/a.php'));
                self::assertSame(self::REGISTRY, file_get_contents($root . '/generated/registry.php'));
            }
            self::assertSame([], glob($root . '/.disenchant-*'));
            self::assertSame([], glob($root . '/generated/.disenchant-*'));
        } finally {
            // Restore permissions if staging test changed them
            if ($stagingPermissionsChanged) {
                @chmod($root . '/generated', 0o700);
            }
            @unlink($root . '/a.php');
            @rmdir($root . '/a.php');
            @unlink($root . '/original-a.php');
            @unlink($root . '/b.php');
            @rmdir($root . '/b.php');
            @unlink($root . '/original-b.php');
            @unlink($root . '/generated/registry.php');
            @rmdir($root . '/generated/registry.php');
            @unlink($root . '/generated/original.php');
            @rmdir($root . '/generated');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{bool, bool, ApplicationStatus, int, list<string>, 5?: string}> */
    public static function applicationFailures(): iterable
    {
        yield 'new registry destination appears' => [false, false, ApplicationStatus::NotAttempted, 0, []];
        yield 'existing registry changes' => [true, false, ApplicationStatus::NotAttempted, 0, []];
        yield 'new registry applied before source failure' => [
            false, true, ApplicationStatus::Partial, 1, ['registry.php'],
        ];
        yield 'existing registry applied before source failure' => [
            true, true, ApplicationStatus::Partial, 1, ['registry.php'],
        ];
        yield 'new registry changes before source' => [
            false, true, ApplicationStatus::Partial, 1, ['registry.php'], 'registry',
        ];
        yield 'existing registry changes before source' => [
            true, true, ApplicationStatus::Partial, 1, ['registry.php'], 'registry',
        ];
        yield 'new registry readback fails' => [
            false, true, ApplicationStatus::Partial, 1, ['registry.php'], 'readback',
        ];
        yield 'existing registry readback fails' => [
            true, true, ApplicationStatus::Partial, 1, ['registry.php'], 'readback',
        ];
    }

    /** @param list<string> $expectedAppliedPaths */
    #[DataProvider('applicationFailures')]
    #[CodeceptionDataProvider('applicationFailures')]
    public function testRegistryApplicationFailures(
        bool $existing,
        bool $failSource,
        ApplicationStatus $expectedApplication,
        int $expectedAppliedCount,
        array $expectedAppliedPaths,
        string $failure = 'source',
    ): void {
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
                if ($failure === 'readback'
                    && str_contains((string) @file_get_contents($root . '/registry.php'), 'MAGIC_VALUE')) {
                    throw new RuntimeException('readback failure');
                }
                $selected = $paths === ['registry.php'] ? ['registry.php'] : ['sample.php'];
                return $actualReader->read($selected, $fileLimit, $totalLimit);
            },
        );
        $sourceChecks = 0;
        $check = static function (string $path) use (
            $root,
            $existing,
            $failSource,
            $failure,
            &$sourceChecks,
        ): void {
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
            if ($failSource && $failure === 'source' && $path === 'sample.php' && $sourceChecks >= 3) {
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
            self::assertSame($expectedApplication, $result->application);
            self::assertSame($expectedAppliedCount, $result->counts['applied']);
            self::assertSame([DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyCheckFailed], array_map(
                static fn (DiagnosticInterface $diagnostic): DiagnosticCode => $diagnostic->code,
                $result->diagnostics,
            ));
            self::assertInstanceOf(AppliedPathsInterface::class, $result);
            self::assertSame($expectedAppliedPaths, $result->appliedPaths);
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
