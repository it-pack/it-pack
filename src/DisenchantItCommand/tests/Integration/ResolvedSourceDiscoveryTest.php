<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use FilesystemIterator;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tests\Support\TestWiring;

#[CoversClass(ResolvedSourceDiscovery::class)]
final class ResolvedSourceDiscoveryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/resolved-discovery-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/config');
        mkdir($this->root . '/config/src');
        mkdir($this->root . '/config/src/skip');
        mkdir($this->root . '/other');
        file_put_contents($this->root . '/config/src/a.php', '<?php');
        file_put_contents($this->root . '/config/src/skip/b.php', '<?php');
        file_put_contents($this->root . '/other/c.php', '<?php');
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                throw new RuntimeException('Invalid temporary directory entry.');
            }
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testFileExclusionsUseConfigurationBaseWithCliPathsAndOverlaps(): void
    {
        file_put_contents($this->root . '/config/settings.json', '{"version":1,"exclude":["src/skip"]}');
        $configuration = $this->resolver()->resolve(
            $this->root,
            'config/settings.json',
            paths: ['other', 'config/src', 'config/src/a.php'],
        );
        $integration = $this->discovery($this->root);
        $first = $integration->discover($configuration, $this->root, $this->root, $this->root . '/config');
        $reordered = $this->resolver()->resolve(
            $this->root,
            'config/settings.json',
            paths: ['config/src/a.php', 'config/src', 'other'],
        );
        self::assertSame($first, $integration->discover($reordered, $this->root, $this->root, $this->root . '/config'));
        self::assertSame(['config/src/a.php', 'other/c.php'], $first);
    }

    public function testCliExclusionsUseInvocationBaseWithFilePaths(): void
    {
        file_put_contents($this->root . '/config/settings.json', '{"version":1,"paths":["src"]}');
        $configuration = $this->resolver()->resolve(
            $this->root,
            'config/settings.json',
            excludes: ['config/src/skip'],
        );
        $integration = $this->discovery($this->root);
        self::assertSame(
            ['config/src/a.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function origins(): iterable
    {
        yield 'default' => ['default'];
        yield 'cli' => ['cli'];
        yield 'file' => ['file'];
    }

    #[DataProvider('origins')]
    #[CodeceptionDataProvider('origins')]
    public function testRelativeExclusionsResolveFromFilesystemRoot(string $origin): void
    {
        $integration = $this->discovery('/');
        $source = ltrim($this->root, '/') . '/config/src';
        $configuration = [
            'values' => ['paths' => [$this->root . '/config/src'], 'exclude' => [$source . '/skip'], 'semconv' => []],
            'origins' => ['exclude' => $origin],
        ];

        self::assertSame([$source . '/a.php'], $integration->discover($configuration, '/', '/', '/'));

        $configuration['values']['exclude'] = ['./' . $source . '/skip'];
        self::assertSame([$source . '/a.php'], $integration->discover($configuration, '/', '/', '/'));
        $configuration['values']['exclude'] = ['.'];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Explicit path is excluded.');
        $integration->discover($configuration, '/', '/', '/');
    }

    public function testOutsideRootIsRejected(): void
    {
        $configuration = $this->resolver()->resolve(
            $this->root,
            null,
            paths: [$this->root . '-sibling/a.php'],
        );
        $integration = $this->discovery($this->root);
        $this->expectException(RuntimeException::class);
        $integration->discover($configuration, $this->root, $this->root, $this->root);
    }

    public function testQuestionMarkExclusionMatchesOneUnicodeCharacter(): void
    {
        file_put_contents($this->root . "/other/\u{00E9}.php", '<?php');
        file_put_contents($this->root . '/other/ab.php', '<?php');
        $integration = $this->discovery($this->root);
        $configuration = $this->resolver()->resolve($this->root, null, paths: ['other'], excludes: ['other/?.php']);
        self::assertSame(
            ['other/ab.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root),
        );

        $configuration = $this->resolver()->resolve(
            $this->root,
            null,
            paths: ["other/\u{00E9}.php"],
            excludes: ['other/?.php'],
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Explicit path is excluded.');
        $integration->discover($configuration, $this->root, $this->root, $this->root);
    }

    public function testConfiguredRegistryIsExcludedEvenWhenSemconvIsDisabled(): void
    {
        file_put_contents(
            $this->root . '/config/settings.json',
            '{"version":1,"paths":["src"],"semconv":{"enabled":false,"path":"src/a.php"}}',
        );
        $configuration = $this->resolver()->resolve($this->root, 'config/settings.json');
        $integration = $this->discovery($this->root);
        self::assertSame(
            ['config/src/skip/b.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );
    }

    public function testDotPathsAndExclusionsResolveAgainstTheirRespectiveBases(): void
    {
        file_put_contents(
            $this->root . '/config/settings.json',
            '{"version":1,"paths":["./src"],"exclude":["./src/skip"]}',
        );
        $integration = $this->discovery($this->root);
        $configuration = $this->resolver()->resolve($this->root, 'config/settings.json');
        self::assertSame(
            ['config/src/a.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );

        $configuration = $this->resolver()->resolve(
            $this->root,
            'config/settings.json',
            paths: ['.'],
            excludes: ['./config/src/skip'],
        );
        self::assertSame(
            ['config/src/a.php', 'other/c.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );
        $configuration = $this->resolver()->resolve(
            $this->root,
            'config/settings.json',
            paths: ['./config/src'],
            excludes: ['./config/src/skip'],
        );
        self::assertSame(
            ['config/src/a.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );

        file_put_contents($this->root . '/config/settings.json', '{"version":1,"exclude":["."]}');
        $configuration = $this->resolver()->resolve($this->root, 'config/settings.json', paths: ['.']);
        self::assertSame(
            ['other/c.php'],
            $integration->discover($configuration, $this->root, $this->root, $this->root . '/config'),
        );
    }

    public function testTraversalIsRejected(): void
    {
        $configuration = $this->resolver()->resolve($this->root, null, paths: ['other']);
        $configuration['values']['paths'] = [$this->root . '/config/../other'];
        $integration = $this->discovery($this->root);
        $this->expectException(RuntimeException::class);
        $integration->discover($configuration, $this->root, $this->root, $this->root);
    }

    private function resolver(): ConfigurationResolver
    {
        return TestWiring::resolver();
    }

    private function discovery(string $root): ResolvedSourceDiscovery
    {
        return TestWiring::discovery($root);
    }
}
