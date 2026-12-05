<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Support;

use PHPStan\Analyser\Scope;

/**
 * Base for RunIt static-analysis rules that should only be enforced against the
 * library source tree (`src/`), not the test suite or examples.
 *
 * @internal
 */
abstract class AbstractSrcRule
{
    protected readonly string $srcRoot;

    public function __construct(string $srcRoot)
    {
        $resolved = realpath($srcRoot) ?: $srcRoot;
        $this->srcRoot = str_replace('\\', '/', $resolved);
    }

    protected function isInSrc(Scope $scope): bool
    {
        $file = realpath($scope->getFile());

        if (false === $file) {
            $file = $scope->getFile();
        }

        $file = str_replace('\\', '/', $file);

        return str_starts_with($file, rtrim($this->srcRoot, '/').'/');
    }

    /**
     * Path of the analysed file relative to the project root, prefixed with the
     * `src/` segment (e.g. `src/Domain/Execution/Execution.php`). Files outside
     * the project (e.g. the rule sources themselves) return their absolute path.
     * Useful for directory- or file-based exemptions expressed as `src/...`.
     */
    protected function relativePath(Scope $scope): string
    {
        $file = realpath($scope->getFile()) ?: $scope->getFile();
        $file = str_replace('\\', '/', $file);
        $root = rtrim($this->srcRoot, '/');
        $projectRoot = dirname($root);

        if (str_starts_with($file, $projectRoot.'/')) {
            return substr($file, strlen($projectRoot) + 1);
        }

        return $file;
    }
}
