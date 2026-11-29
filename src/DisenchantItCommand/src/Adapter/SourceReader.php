<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use RuntimeException;

final readonly class SourceReader implements SourceReaderInterface
{
    private string $root;
    private int $rootDevice;
    private int $rootInode;

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved) || is_link($root)) {
            throw new RuntimeException('Invalid source root.');
        }
        clearstatcache(true, $resolved);
        $stat = @lstat($resolved);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
            throw new RuntimeException('Invalid source root.');
        }
        $this->root = rtrim($resolved, '/') . '/';
        $this->rootDevice = $stat['dev'];
        $this->rootInode = $stat['ino'];
    }

    public function read(array $paths, int $maxFileBytes, int $maxTotalBytes): array
    {
        if ($maxFileBytes < 1 || $maxTotalBytes < 1) {
            throw new RuntimeException('Invalid source input limits.');
        }
        $result = [];
        $total = 0;
        foreach ($paths as $path) {
            if (array_key_exists($path, $result)) {
                throw new RuntimeException('Duplicate source path.');
            }
            $snapshot = $this->readOne($path, min($maxFileBytes, $maxTotalBytes - $total));
            $total += strlen($snapshot['content']);
            $result[$path] = $snapshot;
        }
        return $result;
    }

    public function assertUnchanged(string $path, array $snapshot, int $maxFileBytes): void
    {
        if ($maxFileBytes < 1) {
            throw new RuntimeException('Invalid source input limits.');
        }
        $current = $this->readOne($path, $maxFileBytes);
        if (
            $current['device'] !== $snapshot['device'] || $current['inode'] !== $snapshot['inode']
            || $current['mode'] !== $snapshot['mode'] || !hash_equals($snapshot['fingerprint'], $current['fingerprint'])
        ) {
            throw new RuntimeException('Source file changed.');
        }
    }

    /** @return array{content: string, fingerprint: string, device: int, inode: int, mode: int} */
    private function readOne(string $path, int $limit): array
    {
        $absolute = $this->validatePath($path);
        $before = @lstat($absolute);
        if ($before === false || ($before['mode'] & 0o170000) !== 0o100000 || !is_readable($absolute)) {
            throw new RuntimeException('Unsafe or unreadable source file.');
        }
        // Avoid blocking if the checked file is replaced by a FIFO before open.
        $stream = @fopen($absolute, 'rnb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open source file.');
        }
        try {
            $opened = fstat($stream);
            if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
                || ($opened['mode'] & 0o170000) !== 0o100000) {
                throw new RuntimeException('Source file changed.');
            }
            $content = '';
            while (!feof($stream)) {
                $remaining = $limit - strlen($content);
                $length = $remaining >= 8192 ? 8192 : max(1, $remaining + 1);
                $chunk = fread($stream, $length);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    throw new RuntimeException('Unable to read source file.');
                }
                $content .= $chunk;
                if (strlen($content) > $limit) {
                    throw new RuntimeException('Source input limit exceeded.');
                }
            }
            $after = fstat($stream);
            $this->validatePath($path);
            clearstatcache(true, $absolute);
            $named = @lstat($absolute);
            if (
                $after === false || $named === false || $after['dev'] !== $before['dev']
                || $after['ino'] !== $before['ino'] || $named['dev'] !== $before['dev']
                || $named['ino'] !== $before['ino'] || $named['mode'] !== $before['mode']
                || $after['size'] !== $before['size'] || $after['mtime'] !== $before['mtime']
                || $after['ctime'] !== $before['ctime']
            ) {
                throw new RuntimeException('Source file changed.');
            }
            return [
                'content' => $content,
                'fingerprint' => hash('sha256', $content),
                'device' => $before['dev'],
                'inode' => $before['ino'],
                'mode' => $before['mode'],
            ];
        } finally {
            fclose($stream);
        }
    }

    private function validatePath(string $path): string
    {
        if ($path === '' || strlen($path) > 4096 || str_contains($path, '\\') || str_contains($path, ':')
            || preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || preg_match('~(?:^|/)(?:\.{1,2}|)(?:/|$)~', $path) === 1) {
            throw new RuntimeException('Invalid source path.');
        }
        $current = $this->root === '/' ? '/' : rtrim($this->root, '/');
        clearstatcache(true, $current);
        $root = @lstat($current);
        if ($root === false || ($root['mode'] & 0o170000) !== 0o040000
            || $root['dev'] !== $this->rootDevice || $root['ino'] !== $this->rootInode) {
            throw new RuntimeException('Unsafe source root.');
        }
        foreach (explode('/', $path) as $component) {
            $current .= '/' . $component;
            clearstatcache(true, $current);
            $stat = @lstat($current);
            if ($stat === false || ($stat['mode'] & 0o170000) === 0o120000) {
                throw new RuntimeException('Unsafe source path.');
            }
        }
        return $current;
    }
}
