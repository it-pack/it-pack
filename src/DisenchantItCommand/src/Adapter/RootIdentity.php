<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\RootIdentityInterface;

/**
 * Guards that a traversal root has not been swapped (directory type and
 * device/inode identity) before walking untrusted relative paths.
 */
final readonly class RootIdentity implements RootIdentityInterface
{
    public function __construct(
        private int $device,
        private int $inode,
    ) {
    }

    public function assertUnchanged(string $path, string $message): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || realpath($path) !== $path) {
            throw new PathException($message);
        }
        self::assertDirectory($stat, $message);
        self::assertDevice($stat, $this->device, $this->inode, $message);
    }

    /** @param array<int|string, int> $stat */
    private static function assertDirectory(array $stat, string $message): void
    {
        if (($stat['mode'] & 0o170000) !== 0o040000) {
            throw new PathException($message);
        }
    }

    /** @param array<int|string, int> $stat */
    private static function assertDevice(array $stat, int $device, int $inode, string $message): void
    {
        if ($stat['dev'] !== $device || $stat['ino'] !== $inode) {
            throw new PathException($message);
        }
    }
}
