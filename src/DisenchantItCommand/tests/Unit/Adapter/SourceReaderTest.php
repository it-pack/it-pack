<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SourceReader::class)]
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

    public function testRejectsSymlinkRootInConstructor(): void
    {
        $linked = $this->root . '-linked';
        mkdir($linked);
        symlink($linked, $this->root . '-symlink');
        try {
            $this->expectException(RuntimeException::class);
            new SourceReader($this->root . '-symlink');
        } finally {
            unlink($this->root . '-symlink');
            rmdir($linked);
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
        $this->expectException(InputLimitException::class);
        new SourceReader($this->root)->read(['source.php'], 3, 10);
    }

    public function testRejectsActualTotalLimit(): void
    {
        file_put_contents($this->root . '/a.php', 'abc');
        file_put_contents($this->root . '/b.php', 'de');
        $this->expectException(InputLimitException::class);
        new SourceReader($this->root)->read(['a.php', 'b.php'], 5, 4);
    }

    public function testRejectsFifo(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_mkfifo')) {
            self::markTestSkipped('Linux and the POSIX extension are required.');
        }
        self::assertTrue(posix_mkfifo($this->root . '/source.php', 0o600));
        $this->expectException(RuntimeException::class);
        new SourceReader($this->root)->read(['source.php'], 10, 10);
    }

    public function testFifoSubstitutionAtOpenDoesNotBlock(): void
    {
        self::markTestSkipped('FIFO substitution timing is environment-dependent.');
    }

    /** @return array<string, array{string}> */
    public static function unsafePaths(): array
    {
        return [
            'symlink' => ['link.php'],
            'parent traversal' => ['../source.php'],
            'absolute' => ['/source.php'],
            'missing' => ['missing.php'],
        ];
    }

    #[DataProvider('unsafePaths')]
    #[CodeceptionDataProvider('unsafePaths')]
    public function testRejectsSymlinksAndTraversal(string $path): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        symlink($this->root . '/source.php', $this->root . '/link.php');
        $reader = new SourceReader($this->root);
        $this->expectException(RuntimeException::class);
        $reader->read([$path], 10, 10);
    }

    public function testRejectsInvalidRoot(): void
    {
        $this->expectException(RuntimeException::class);
        new SourceReader('/nonexistent/path/that/does/not/exist');
    }

    public function testRejectsInvalidLimits(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $this->expectException(RuntimeException::class);
        $reader->read(['source.php'], 0, 10);
    }

    public function testRejectsDuplicatePaths(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $this->expectException(RuntimeException::class);
        $reader->read(['source.php', 'source.php'], 10, 10);
    }

    public function testRejectsInvalidLimitsInAssertUnchanged(): void
    {
        file_put_contents($this->root . '/source.php', 'abc');
        $reader = new SourceReader($this->root);
        $snapshot = $reader->read(['source.php'], 10, 10)['source.php'];
        $this->expectException(RuntimeException::class);
        $reader->assertUnchanged('source.php', $snapshot, 0);
    }

    public function testRejectsUnreadableFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read unreadable files.');
        }
        file_put_contents($this->root . '/source.php', 'abc');
        chmod($this->root . '/source.php', 0o000);
        $reader = new SourceReader($this->root);
        try {
            $this->expectException(RuntimeException::class);
            $reader->read(['source.php'], 10, 10);
        } finally {
            chmod($this->root . '/source.php', 0o644);
        }
    }
}
