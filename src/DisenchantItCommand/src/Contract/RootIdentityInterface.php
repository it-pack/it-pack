<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

/**
 * Guards that a traversal root has not been swapped (directory type and
 * device/inode identity) before walking untrusted relative paths.
 */
interface RootIdentityInterface
{
    public function assertUnchanged(string $path, string $message): void;
}
