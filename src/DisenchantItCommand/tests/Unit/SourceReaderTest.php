<?php

declare(strict_types=1);

namespace Tests\Unit;

use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use PHPUnit\Framework\Attributes\CoversClass;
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
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_mkfifo') || !function_exists('proc_open')) {
            self::markTestSkipped('Linux, the POSIX extension and proc_open are required.');
        }
        file_put_contents($this->root . '/source.php', 'abc');
        self::assertTrue(posix_mkfifo($this->root . '/fifo', 0o600));
        $script = <<<'PHP'
            namespace ItPack\DisenchantItCommand\Adapter;
            function fopen(string $path, string $mode) {
                if (!rename($GLOBALS['argv'][1] . '/fifo', $path)) {
                    throw new \RuntimeException('FIFO substitution failed.');
                }
                return \fopen($path, $mode);
            }
            require $argv[2];
            try {
                new SourceReader($argv[1])->read(['source.php'], 10, 10);
                echo 'accepted';
            } catch (\RuntimeException $exception) {
                echo $exception->getMessage();
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $this->root, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $ready = stream_select($read, $write, $except, 5);
            if ($ready !== 1) {
                proc_terminate($process, 9);
                self::fail('Reader did not return promptly after FIFO substitution.');
            }
            self::assertSame('Source file changed.', stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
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
