<?php

declare(strict_types=1);

namespace Tests\Unit;

use ItPack\DisenchantItCommand\Adapter\SourceReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SourceReaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/disenchant-reader-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $files = glob($this->root . '/*');
        if ($files === false) {
            throw new RuntimeException('Unable to list test files.');
        }
        foreach ($files as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    public function testReadsBytesWithoutExecutingAndChecksSnapshot(): void
    {
        $content = "<?php\nthrow new \\Exception('executed');\r\n";
        file_put_contents($this->root . '/source.php', $content);
        $reader = new SourceReader($this->root);
        $snapshot = $reader->read(['source.php'], strlen($content), strlen($content))['source.php'];
        self::assertSame($content, $snapshot['content']);
        self::assertSame(hash('sha256', $content), $snapshot['fingerprint']);
        $reader->assertUnchanged('source.php', $snapshot, strlen($content));
        file_put_contents($this->root . '/source.php', str_replace('executed', 'modified', $content));
        $this->expectException(RuntimeException::class);
        $reader->assertUnchanged('source.php', $snapshot, strlen($content));
    }

    public function testDetectsReplacementWithIdenticalBytes(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $snapshot = $reader->read(['source.php'], 3, 3)['source.php'];
        file_put_contents($this->root . '/replacement', 'abc');
        rename($this->root . '/replacement', $this->root . '/source.php');
        $this->expectException(RuntimeException::class);
        $reader->assertUnchanged('source.php', $snapshot, 3);
    }

    public function testRejectsRootReplacedBySymlink(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $original = $this->root . '-original';
        rename($this->root, $original);
        symlink($original, $this->root);
        try {
            $this->expectException(RuntimeException::class);
            $reader->read(['source.php'], 3, 3);
        } finally {
            unlink($this->root);
            rename($original, $this->root);
        }
    }

    public function testRejectsRootReplacedByDirectoryWithSameFile(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $snapshot = $reader->read(['source.php'], 3, 3)['source.php'];
        $original = $this->root . '-original';
        rename($this->root, $original);
        mkdir($this->root);
        link($original . '/source.php', $this->root . '/source.php');
        try {
            $this->expectException(RuntimeException::class);
            $reader->assertUnchanged('source.php', $snapshot, 3);
        } finally {
            unlink($this->root . '/source.php');
            rmdir($this->root);
            rename($original, $this->root);
        }
    }

    public function testRejectsActualPerFileLimit(): void
    {
        file_put_contents($this->root . '/source.php', 'abcd');
        $this->expectException(RuntimeException::class);
        new SourceReader($this->root)->read(['source.php'], 3, 10);
    }

    public function testRejectsActualTotalLimit(): void
    {
        file_put_contents($this->root . '/a.php', 'abc');
        file_put_contents($this->root . '/b.php', 'de');
        $this->expectException(RuntimeException::class);
        new SourceReader($this->root)->read(['a.php', 'b.php'], 5, 4);
    }

    public function testRejectsSymlinksAndTraversal(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        symlink($this->root . '/source.php', $this->root . '/link.php');
        $reader = new SourceReader($this->root);
        foreach (['link.php', '../source.php', '/source.php', 'missing.php'] as $path) {
            try {
                $reader->read([$path], 10, 10);
                self::fail('Unsafe path was accepted.');
            } catch (RuntimeException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }
}
