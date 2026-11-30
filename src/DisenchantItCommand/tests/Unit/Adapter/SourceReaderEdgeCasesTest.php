<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SourceReader::class)]
final class SourceReaderEdgeCasesTest extends TestCase
{
    public function testRootStatNotDirectoryThrowsRuntimeException(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'reader-');
        self::assertIsString($temporary);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Invalid source root.');
            new SourceReader($temporary);
        } finally {
            @unlink($temporary);
        }
    }

    public function testReadNonexistentPathThrowsRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/reader-open-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $reader = new SourceReader($root);
            $this->expectException(RuntimeException::class);
            $reader->read(['nonexistent'], 100, 100);
        } finally {
            rmdir($root);
        }
    }

    public function testAssertUnchangedFileChangedThrowsRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/reader-changed-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $path = $root . '/test.php';
            file_put_contents($path, '<?php');
            $reader = new SourceReader($root);
            $snapshot = $reader->read(['test.php'], 100, 100);
            unlink($path);
            file_put_contents($path, '<?php // modified');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Source file changed.');
            $reader->assertUnchanged('test.php', $snapshot['test.php'], 100);
        } finally {
            @unlink($root . '/test.php');
            rmdir($root);
        }
    }

    public function testReadInputLimitExceededThrowsInputLimitException(): void
    {
        $root = sys_get_temp_dir() . '/reader-limit-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $path = $root . '/test.php';
            file_put_contents($path, str_repeat('x', 200));
            $reader = new SourceReader($root);
            $this->expectException(InputLimitException::class);
            $reader->read(['test.php'], 100, 100);
        } finally {
            @unlink($root . '/test.php');
            rmdir($root);
        }
    }
}
