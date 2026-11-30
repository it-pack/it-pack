<?php

declare(strict_types=1);

namespace Tests\Integration;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Finding;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Finder\Finder;

final class RelativePathPolicyTest extends TestCase
{
    public function testInvalidPathsAreRejectedAtEveryStage(): void
    {
        $root = realpath(sys_get_temp_dir());
        self::assertIsString($root);
        $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
        $reader = new SourceReader($root);
        $discovery = new SourceDiscovery(self::createStub(DiscoveryFilesystemInterface::class));

        foreach (
            [
                "bad\u{200b}.php",
                "bad\xff.php",
                "bad\x1f.php",
                '../x.php',
                'a/./x.php',
                'a//x.php',
                '/x.php',
                'x.php/',
                'a\\b.php',
                'a:b.php',
                str_repeat('a', 4097),
            ] as $path
        ) {
            foreach ([
                static fn (): array => $discovery->discover([$path]),
                static fn (): array => $filesystem->inspect($path),
                static fn (): array => $reader->read([$path], 100, 100),
                static fn (): Finding => new Finding($path),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Invalid path was accepted.');
                } catch (RuntimeException|InvalidArgumentException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
        }
    }

    public function testUnicodeFilePassesAllStagesAndRootIsDiscoveryOnly(): void
    {
        $root = sys_get_temp_dir() . '/path-policy-' . bin2hex(random_bytes(8));
        mkdir($root);
        $path = "caf\u{00e9}.php";
        file_put_contents($root . '/' . $path, '<?php');
        try {
            $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
            self::assertSame([$path], new SourceDiscovery($filesystem)->discover(['']));
            self::assertSame('file', $filesystem->inspect($path)['type']);
            self::assertSame('<?php', new SourceReader($root)->read([$path], 100, 100)[$path]['content']);
            self::assertSame($path, new Finding($path)->path);
            self::assertTrue(RelativePathPolicy::isValid(str_repeat('a', 4096)));
            self::assertFalse(RelativePathPolicy::isValid(str_repeat('a', 4097)));
            self::assertFalse(RelativePathPolicy::isValid(''));
            self::assertTrue(RelativePathPolicy::isValid('', allowRoot: true));
        } finally {
            unlink($root . '/' . $path);
            rmdir($root);
        }
    }
}
