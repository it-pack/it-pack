<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use Error;
use ItPack\DisenchantItCommand\Adapter\RequestConfigurationResolver;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[CoversClass(RequestConfigurationResolver::class)]
final class RequestConfigurationResolverTest extends TestCase
{
    public function testCachesSuccessfulResolution(): void
    {
        $configuration = ['values' => ['paths' => ['src']], 'origins' => ['paths' => 'cli']];
        $underlying = $this->createMock(ConfigurationResolverInterface::class);
        $underlying->expects($this->once())
            ->method('resolve')
            ->with('/project', 'config.json', ['KEY' => 'value'], ['src'], ['vendor'])
            ->willReturn($configuration);

        $resolver = new RequestConfigurationResolver($underlying);

        self::assertSame($configuration, $resolver->resolve(
            '/project',
            'config.json',
            ['KEY' => 'value'],
            ['src'],
            ['vendor'],
        ));
        self::assertSame($configuration, $resolver->resolve('/other', null));
    }

    /** @return array<string, array{Throwable}> */
    public static function failures(): array
    {
        return [
            'exception' => [new RuntimeException('resolution failed')],
            'error' => [new Error('resolution failed')],
        ];
    }

    #[DataProvider('failures')]
    #[CodeceptionDataProvider('failures')]
    public function testCachesOriginalFailure(Throwable $failure): void
    {
        $underlying = $this->createMock(ConfigurationResolverInterface::class);
        $underlying->expects($this->once())
            ->method('resolve')
            ->with('/project', null, [], null, null)
            ->willThrowException($failure);

        $resolver = new RequestConfigurationResolver($underlying);
        $assertFailure = static function (string $directory) use ($resolver, $failure): void {
            try {
                $resolver->resolve($directory, null);
                self::fail('Expected the original resolution failure.');
            } catch (Throwable $throwable) {
                self::assertSame($failure, $throwable);
            }
        };

        $assertFailure('/project');
        $assertFailure('/other');
    }
}
