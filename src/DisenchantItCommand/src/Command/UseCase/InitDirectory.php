<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;

final class InitDirectory implements InitDirectoryInterface
{
    public function resolve(string $directory, string $workingDirectory): string
    {
        if ($directory === '') {
            throw new InvalidArgumentException('Invalid working directory.');
        }
        $root = $this->root($workingDirectory);
        if (!str_starts_with($directory, '/')) {
            $directory = $root . '/' . $directory;
        }
        $this->assertContained($directory, $root);
        return $directory;
    }

    private function root(string $workingDirectory): string
    {
        $root = $workingDirectory !== '' ? $workingDirectory : getcwd();
        if (!is_string($root) || !str_starts_with($root, '/')) {
            throw new InvalidArgumentException('Invalid working directory.');
        }
        return rtrim($root, '/');
    }

    private function assertContained(string $directory, string $root): void
    {
        $this->assertNoParentComponent($directory);
        if ($directory !== ($root === '' ? '/' : $root) && !str_starts_with($directory, $root . '/')) {
            throw new InvalidArgumentException('Invalid working directory.');
        }
    }

    private function assertNoParentComponent(string $directory): void
    {
        foreach (explode('/', $directory) as $component) {
            if ($component === '..') {
                throw new InvalidArgumentException('Invalid working directory.');
            }
        }
    }
}
