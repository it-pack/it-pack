<?php

declare(strict_types=1);

namespace Tests\Unit;

use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use PHPUnit\Framework\TestCase;

final class DetectionUseCaseTest extends TestCase
{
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
            $factory->expects(self::never())->method('build');
            $reader = self::createStub(SourceReaderInterface::class);
            $result = new DetectionUseCase($resolver, $factory, $reader, '/root', '/root')(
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
            'content' => '<?php class Example { function f() {' . str_repeat("consume('secret_token');\n", 10001) . '} }',
            'fingerprint' => '', 'device' => 0, 'inode' => 0, 'mode' => 0,
        ]]);
        $result = new DetectionUseCase(new ConfigurationResolver(), $factory, $reader, $root, $root)(
            new Request(CommandName::Detect, ['example.php']),
        );

        self::assertSame(Status::Failed, $result->status);
        self::assertFalse($result->complete);
        self::assertSame([], $result->findings);
        self::assertSame(DiagnosticCode::ReportLimit, $result->diagnostics[0]->code);
        self::assertStringNotContainsString('secret_token', json_encode($result, JSON_THROW_ON_ERROR));
    }
}
