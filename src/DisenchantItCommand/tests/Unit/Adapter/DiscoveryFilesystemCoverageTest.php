<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Contract\PathException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;

#[CoversClass(FinderDiscoveryFilesystem::class)]
final class DiscoveryFilesystemCoverageTest extends TestCase
{
    public function testRejectsDirectoryAsRegistryDestination(): void
    {
        $filesystem = new FinderDiscoveryFilesystem('/tmp', static fn (): Finder => new Finder());
        $this->expectException(PathException::class);
        $this->expectExceptionMessage('Invalid registry destination.');
        $filesystem->registrySize('');
    }

    public function testTranslatesFinderDirectoryFailure(): void
    {
        $filesystem = new FinderDiscoveryFilesystem('/tmp', static function (): Finder {
            throw new DirectoryNotFoundException('private detail');
        });
        try {
            $filesystem->children('', 1);
            self::fail('Expected discovery failure.');
        } catch (PathException $pathException) {
            self::assertSame('Cannot enumerate discovery directory.', $pathException->getMessage());
            self::assertInstanceOf(DirectoryNotFoundException::class, $pathException->getPrevious());
        }
    }

    public function testRejectsFileAsIntermediateDirectory(): void
    {
        $path = tempnam('/tmp', 'discovery-');
        self::assertIsString($path);
        try {
            $filesystem = new FinderDiscoveryFilesystem('/tmp', static fn (): Finder => new Finder());
            $this->expectException(PathException::class);
            $this->expectExceptionMessage('Discovery directory is unreadable.');
            $filesystem->inspect(basename($path) . '/child');
        } finally {
            unlink($path);
        }
    }
}
