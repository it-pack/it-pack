<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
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
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FixUseCase::class)]
final class RegistryApplicationFailureTest extends TestCase
{
    private const string SOURCE = "<?php\nclass Example {\n"
        . "    public function value(): string { return 'magic_value'; }\n}\n";

    private const string REGISTRY = "<?php\nnamespace Generated;\ninterface SemConv {}\n";

    /** @return iterable<string, array{bool, bool}> */
    public static function applicationFailures(): iterable
    {
        yield 'new registry destination appears' => [false, false];
        yield 'existing registry changes' => [true, false];
        yield 'new registry applied before source failure' => [false, true];
        yield 'existing registry applied before source failure' => [true, true];
    }

    #[DataProvider('applicationFailures')]
    #[CodeceptionDataProvider('applicationFailures')]
    public function testRegistryApplicationFailures(bool $existing, bool $failSource): void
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
        $reader->method('read')->willReturnCallback($actualReader->read(...));
        $sourceChecks = 0;
        $check = static function (string $path) use ($root, $existing, $failSource, &$sourceChecks): void {
            if ($path === 'sample.php') {
                ++$sourceChecks;
            }
            if (!$failSource && (($existing && $path === 'registry.php') || (!$existing && $path === 'sample.php'))) {
                file_put_contents($root . '/registry.php', 'concurrent secret');
                if ($existing) {
                    throw new RuntimeException('sensitive failure');
                }
            }
            if ($failSource && $path === 'sample.php' && ($existing || $sourceChecks > 1)) {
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
