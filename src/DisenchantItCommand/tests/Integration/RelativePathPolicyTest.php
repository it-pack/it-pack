<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Finder\Finder;

final class RelativePathPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function invalidPathsAndStages(): iterable
    {
        $paths = [
            'zero width' => "bad\u{200b}.php", 'invalid utf8' => "bad\xff.php", 'control' => "bad\x1f.php",
            'traversal' => '../x.php', 'dot component' => 'a/./x.php', 'empty component' => 'a//x.php',
            'absolute' => '/x.php', 'trailing slash' => 'x.php/', 'backslash' => 'a\\b.php',
            'colon' => 'a:b.php', 'too long' => str_repeat('a', 4097),
        ];
        foreach ($paths as $label => $path) {
            foreach (['discovery', 'filesystem', 'reader', 'finding'] as $stage) {
                yield $label . ' ' . $stage => [$path, $stage];
            }
        }
    }

    #[DataProvider('invalidPathsAndStages')]
    #[CodeceptionDataProvider('invalidPathsAndStages')]
    public function testInvalidPathsAreRejectedAtEveryStage(string $path, string $stage): void
    {
        $root = realpath(sys_get_temp_dir());
        self::assertIsString($root);
        $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
        $reader = new SourceReader($root);
        $discovery = new SourceDiscovery(self::createStub(DiscoveryFilesystemInterface::class));

        try {
            match ($stage) {
                'discovery' => $discovery->discover([$path]),
                'filesystem' => $filesystem->inspect($path),
                'reader' => $reader->read([$path], 100, 100),
                'finding' => new Finding($path),
                default => self::fail('Unknown stage.'),
            };
        } catch (RuntimeException|InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
            return;
        }
        self::fail('Invalid path was accepted.');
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
