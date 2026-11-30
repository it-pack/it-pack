<?php

declare(strict_types=1);

namespace Tests\Unit\Factory;

use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ResolvedSourceDiscoveryFactory::class)]
final class ResolvedSourceDiscoveryFactoryTest extends TestCase
{
    public function testBuilderReceivesValidatedRootAndLimits(): void
    {
        $root = sys_get_temp_dir() . '/factory-root-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $expected = $this->createStub(ResolvedSourceDiscoveryInterface::class);
            $arguments = null;
            $factory = new ResolvedSourceDiscoveryFactory(
                static function (
                    string $root,
                    int $files,
                    int $bytes,
                    int $total,
                    int $entries,
                ) use (&$arguments, $expected): ResolvedSourceDiscoveryInterface {
                    $arguments = [$root, $files, $bytes, $total, $entries];
                    return $expected;
                },
            );
            self::assertSame($expected, $factory->build($root, 1, 2, 3, 4));
            self::assertSame([$root, 1, 2, 3, 4], $arguments);
        } finally {
            @rmdir($root);
        }
    }

    public function testBuilderReceivesCanonicalRoot(): void
    {
        $root = sys_get_temp_dir() . '/factory-root-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $captured = null;
            $stub = $this->createStub(ResolvedSourceDiscoveryInterface::class);
            $factory = new ResolvedSourceDiscoveryFactory(
                static function (string $root, int $files, int $bytes, int $total, int $entries) use (&$captured, $stub): ResolvedSourceDiscoveryInterface {
                    $captured = $root;
                    return $stub;
                },
            );
            $factory->build($root, 1, 2, 3, 4);
            self::assertSame($root, $captured);
        } finally {
            @rmdir($root);
        }
    }

    public function testInvalidRootDoesNotReachBuilder(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('The builder must not receive an invalid root.');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery root.');
        $factory->build('relative');
    }

    public function testRejectsRootWithBackslash(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('The builder must not receive an invalid root.');
        });
        $this->expectException(RuntimeException::class);
        $factory->build('C:\\secret');
    }

    public function testRejectsRootWithColon(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('The builder must not receive an invalid root.');
        });
        $this->expectException(RuntimeException::class);
        $factory->build('/secret:path');
    }

    public function testRejectsEmptyRoot(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('The builder must not receive an invalid root.');
        });
        $this->expectException(RuntimeException::class);
        $factory->build('');
    }

    public function testRejectsSymlinkedRootComponent(): void
    {
        $root = sys_get_temp_dir() . '/factory-symlink-' . bin2hex(random_bytes(8));
        mkdir($root);
        $link = $root . '-link';
        symlink($root, $link);
        try {
            $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
                self::fail('The builder must not receive an invalid root.');
            });
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Symlink in discovery root.');
            $factory->build($link);
        } finally {
            unlink($link);
            rmdir($root);
        }
    }
}
