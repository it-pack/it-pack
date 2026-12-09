<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;

final readonly class SourceReader implements SourceReaderInterface
{
    private string $root;

    private RootIdentity $rootIdentity;

    public function __construct(string $root)
    {
        $resolved = $this->resolveRoot($root);
        clearstatcache(true, $resolved);
        $stat = $this->rootStat($resolved);
        $this->root = rtrim($resolved, '/') . '/';
        $this->rootIdentity = new RootIdentity($stat['dev'], $stat['ino']);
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
        if ($this->hasChanged($current, $snapshot)) {
            throw new RuntimeException('Source file changed.');
        }
    }

    private function resolveRoot(string $root): string
    {
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved) || is_link($root)) {
            throw new RuntimeException('Invalid source root.');
        }

        return $resolved;
    }

    /** @return array{dev: int, ino: int} */
    private function rootStat(string $resolved): array
    {
        $stat = @lstat($resolved);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
            throw new RuntimeException('Invalid source root.');
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /**
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $current
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $snapshot
     */
    private function hasChanged(array $current, array $snapshot): bool
    {
        return $current['device'] !== $snapshot['device']
            || $current['inode'] !== $snapshot['inode']
            || $current['mode'] !== $snapshot['mode']
            || !hash_equals($snapshot['fingerprint'], $current['fingerprint']);
    }

    /** @return array{content: string, fingerprint: string, device: int, inode: int, mode: int} */
    private function readOne(string $path, int $limit): array
    {
        $absolute = $this->validatePath($path);
        $before = $this->statBefore($absolute);
        $stream = $this->open($absolute);
        try {
            $this->assertSameOpened($stream, $before);
            $content = $this->readAll($stream, $limit);
            $this->assertSameAfter($stream, $path, $absolute, $before);

            return $this->snapshot($content, $before);
        } finally {
            fclose($stream);
        }
    }

    /** @return array<int|string, int> */
    private function statBefore(string $absolute): array
    {
        $before = @lstat($absolute);
        if ($before === false || ($before['mode'] & 0o170000) !== 0o100000 || !is_readable($absolute)) {
            throw new RuntimeException('Unsafe or unreadable source file.');
        }

        return $before;
    }

    /** @return resource */
    private function open(string $absolute): mixed
    {
        // Avoid blocking if the checked file is replaced by a FIFO before open.
        $stream = @fopen($absolute, 'rnb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open source file.');
        }

        return $stream;
    }

    /**
     * @param resource $stream
     * @param array<int|string, int> $before
     */
    private function assertSameOpened(mixed $stream, array $before): void
    {
        $opened = fstat($stream);
        if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
            || ($opened['mode'] & 0o170000) !== 0o100000) {
            throw new RuntimeException('Source file changed.');
        }
    }

    /** @param resource $stream */
    private function readAll(mixed $stream, int $limit): string
    {
        $content = '';
        while (!feof($stream)) {
            $this->readChunk($stream, $content, $limit);
        }

        return $content;
    }

    /** @param resource $stream */
    private function readChunk(mixed $stream, string &$content, int $limit): void
    {
        $chunk = $this->readBytes($stream, $limit - strlen($content));
        if ($chunk === false || ($chunk === '' && !feof($stream))) {
            throw new RuntimeException('Unable to read source file.');
        }
        $content .= $chunk;
        $this->assertWithinLimit($content, $limit);
    }

    /** @param resource $stream */
    private function readBytes(mixed $stream, int $remaining): string|false
    {
        $length = $remaining >= 8192 ? 8192 : max(1, $remaining + 1);

        return fread($stream, $length);
    }

    private function assertWithinLimit(string $content, int $limit): void
    {
        if (strlen($content) > $limit) {
            throw new InputLimitException('Source input limit exceeded.');
        }
    }

    /**
     * @param resource $stream
     * @param array<int|string, int> $before
     */
    private function assertSameAfter(mixed $stream, string $path, string $absolute, array $before): void
    {
        $after = fstat($stream);
        $this->validatePath($path);
        clearstatcache(true, $absolute);
        $named = @lstat($absolute);
        if ($this->changedAfter($after, $named, $before)) {
            throw new RuntimeException('Source file changed.');
        }
    }

    /**
     * @param array<int|string, int>|false $after
     * @param array<int|string, int>|false $named
     * @param array<int|string, int> $before
     */
    private function changedAfter(array|false $after, array|false $named, array $before): bool
    {
        if ($after === false || $named === false) {
            return true;
        }

        return $this->identityChanged($after, $named, $before)
            || $this->metadataChanged($after, $before);
    }

    /**
     * @param array<int|string, int> $after
     * @param array<int|string, int> $named
     * @param array<int|string, int> $before
     */
    private function identityChanged(array $after, array $named, array $before): bool
    {
        return $after['dev'] !== $before['dev']
            || $after['ino'] !== $before['ino']
            || $named['dev'] !== $before['dev']
            || $named['ino'] !== $before['ino']
            || $named['mode'] !== $before['mode'];
    }

    /**
     * @param array<int|string, int> $after
     * @param array<int|string, int> $before
     */
    private function metadataChanged(array $after, array $before): bool
    {
        return $after['size'] !== $before['size']
            || $after['mtime'] !== $before['mtime']
            || $after['ctime'] !== $before['ctime'];
    }

    /**
     * @param array<int|string, int> $before
     * @return array{content: string, fingerprint: string, device: int, inode: int, mode: int}
     */
    private function snapshot(string $content, array $before): array
    {
        return [
            'content' => $content,
            'fingerprint' => hash('sha256', $content),
            'device' => $before['dev'],
            'inode' => $before['ino'],
            'mode' => $before['mode'],
        ];
    }

    private function validatePath(string $path): string
    {
        if (!RelativePathPolicy::isValid($path)) {
            throw new RuntimeException('Invalid source path.');
        }
        $current = $this->root === '/' ? '/' : rtrim($this->root, '/');
        $this->rootIdentity->assertUnchanged($current, 'Unsafe source root.');

        $absolute = $this->walkComponents($current, $path);
        $this->assertContained($absolute);

        return $absolute;
    }

    private function assertContained(string $absolute): void
    {
        // Final containment check: ensure resolved absolute path is still under root
        $resolvedAbsolute = realpath($absolute);
        $resolvedRoot = realpath($this->root);
        if ($resolvedAbsolute === false || $resolvedRoot === false) {
            throw new RuntimeException('Unable to resolve source path.');
        }
        $rootPrefix = rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($resolvedAbsolute, $rootPrefix)
            && $resolvedAbsolute !== $resolvedRoot) {
            throw new RuntimeException('Source path escaped root directory.');
        }
    }

    private function walkComponents(string $current, string $path): string
    {
        foreach (explode('/', $path) as $component) {
            $current = $this->walkComponent($current, $component);
        }

        return $current;
    }

    private function walkComponent(string $current, string $component): string
    {
        $current .= '/' . $component;
        clearstatcache(true, $current);
        $stat = @lstat($current);
        if ($stat === false || ($stat['mode'] & 0o170000) === 0o120000) {
            throw new RuntimeException('Unsafe source path.');
        }

        return $current;
    }
}
