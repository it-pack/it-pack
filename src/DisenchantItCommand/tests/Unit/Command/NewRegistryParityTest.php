<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\CheckUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckUseCase::class)]
#[CoversClass(FixUseCase::class)]
final class NewRegistryParityTest extends TestCase
{
    public function testCheckAndDryRunVerifyTheExactNewRegistryAndSourceBytesAppliedByFix(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-new-registry-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'magic_value'; }\n}\n";
        file_put_contents($root . '/sample.php', $source);

        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
                'verification' => ['syntax' => true],
                'semconv' => ['enabled' => true, 'path' => $root . '/registry.php'],
                'minOccurrences' => 1,
                'scope' => [],
            ],
            'origins' => [],
        ]);
        $discovery = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $discovery->method('discover')->willReturn(['sample.php']);
        $discoveryFactory = self::createStub(ResolvedSourceDiscoveryFactoryInterface::class);
        $discoveryFactory->method('build')->willReturn($discovery);
        $reader = self::createStub(SourceReaderInterface::class);
        $reader->method('read')->willReturnCallback(
            static fn (array $paths): array => in_array('sample.php', $paths, true)
                ? ['sample.php' => ['content' => $source, 'fingerprint' => 'source', 'mode' => 0o100644]]
                : new SourceReader($root)->read(['registry.php'], 1048576, 1048576),
        );
        $verified = [];
        $verifier = self::createStub(SyntaxVerifierInterface::class);
        $verifier->method('isSyntaxValid')->willReturnCallback(
            static function (string $content) use (&$verified): bool {
                $verified[] = $content;

                return true;
            },
        );

        try {
            $check = new CheckUseCase(
                $resolver,
                $discoveryFactory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
                verifier: $verifier,
            );
            $fix = new FixUseCase(
                $resolver,
                $discoveryFactory,
                $reader,
                new DisenchanterFactory(),
                $root,
                $root,
                resultFactory: new ResultFactory('text'),
                scopeConfigurationFactory: new ScopeConfigurationFactory(),
                verifier: $verifier,
            );
            $checkResult = $check(new Request(CommandName::Check, ['sample.php']));
            $checkBytes = $verified;
            self::assertCount(2, $checkBytes);
            self::assertSame($source, file_get_contents($root . '/sample.php'));
            self::assertFileDoesNotExist($root . '/registry.php');

            $verified = [];
            $dryResult = $fix(new Request(CommandName::Fix, ['sample.php'], dryRun: true));
            self::assertSame($checkBytes, $verified);
            self::assertSame($source, file_get_contents($root . '/sample.php'));
            self::assertFileDoesNotExist($root . '/registry.php');

            $verified = [];
            $fixResult = $fix(new Request(CommandName::Fix, ['sample.php']));
            self::assertSame(Status::Success, $checkResult->status);
            self::assertSame(Status::Success, $dryResult->status);
            self::assertSame(Status::Success, $fixResult->status);
            self::assertSame($checkBytes, $verified);
            $fixedSource = file_get_contents($root . '/sample.php');
            $registry = file_get_contents($root . '/registry.php');
            self::assertIsString($fixedSource);
            self::assertIsString($registry);
            self::assertStringContainsString('\\Generated\\SemConv::MAGIC_VALUE', $fixedSource);
            self::assertStringContainsString("MAGIC_VALUE = 'magic_value'", $registry);
            self::assertContains($fixedSource, $checkBytes);
            self::assertContains($registry, $checkBytes);
        } finally {
            $files = glob($root . '/*');
            foreach ($files === false ? [] : $files as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
