<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Direct wall-clock access is allowed only inside adapters (and a small,
 * documented set of library clocks). Every other layer must obtain time through
 * the `MonotonicClockInterface` port so durations use monotonic time and the
 * core never depends on the system clock (RunIt AGENTS.md, M13.2).
 *
 * @implements Rule<Node>
 */
final class ForbidDirectWallClockRule extends AbstractSrcRule implements Rule
{
    /**
     * @param class-string<Node> $nodeType
     * @param list<string>       $allowDirectories relative paths (under src/) whose files may use the wall clock
     * @param list<string>       $allowFiles       relative paths (under src/) individually exempted
     */
    public function __construct(
        string $nodeType,
        string $srcRoot,
        private readonly array $allowDirectories,
        private readonly array $allowFiles,
    ) {
        parent::__construct($srcRoot);
        $this->nodeType = $nodeType;
    }

    /** @var class-string<Node> */
    private string $nodeType;

    /**
     * @return class-string<Node>
     */
    public function getNodeType(): string
    {
        return $this->nodeType;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

        if ($this->isAllowed($this->relativePath($scope))) {
            return [];
        }

        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $function = strtolower($node->name->toString());
            $clockFunctions = [
                'time', 'microtime', 'date', 'gmdate',
                'mktime', 'gmmktime', 'getdate', 'localtime', 'idate',
                'gettimeofday', 'date_create_immutable',
            ];

            if (in_array($function, $clockFunctions, true)) {
                // For functions that accept an optional timestamp, only flag calls
                // that depend on current time (no timestamp argument or null timestamp).
                if (in_array($function, ['date', 'gmdate', 'idate', 'gettimeofday', 'date_create_immutable'], true)) {
                    $hasTimestamp = false;
                    foreach ($node->getArgs() as $arg) {
                        if (!$arg->unpack) {
                            $hasTimestamp = true;
                            break;
                        }
                    }
                    // gettimeofday's first argument is $return_float, not timestamp
                    if ('gettimeofday' === $function) {
                        $hasTimestamp = false;
                    }
                    if ($hasTimestamp) {
                        return [];
                    }
                }

                $message = 'Direct wall-clock call %s() is forbidden outside adapters; '
                    .'use the MonotonicClockInterface port (RunIt M13.2).';

                return [RuleErrorBuilder::message(sprintf($message, $function))
                    ->identifier('runit.forbidWallClock.func')
                    ->build()];
            }

            return [];
        }

        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
            $class = $node->class->toString();
            $class = ltrim($class, '\\');

            // Only flag actual PHP built-in date/time classes that read current time.
            // Use exact FQCN match (case-insensitive) and check constructor arguments.
            $builtInClockClasses = ['datetime', 'datetimeimmutable'];
            $lowerClass = strtolower($class);

            if (in_array($lowerClass, $builtInClockClasses, true)) {
                // Allow deterministic construction with explicit timestamp/timezone arguments.
                $hasExplicitTime = false;
                foreach ($node->getArgs() as $arg) {
                    if (!$arg->unpack) {
                        $hasExplicitTime = true;
                        break;
                    }
                }
                if ($hasExplicitTime) {
                    return [];
                }

                $message = 'Direct wall-clock construction of %s is forbidden outside adapters; '
                    .'use the MonotonicClockInterface port (RunIt M13.2).';

                return [RuleErrorBuilder::message(sprintf($message, $class))
                    ->identifier('runit.forbidWallClock.new')
                    ->build()];
            }
        }

        return [];
    }

    private function isAllowed(string $relativePath): bool
    {
        foreach ($this->allowDirectories as $directory) {
            if (str_starts_with($relativePath, rtrim($directory, '/').'/')) {
                return true;
            }
        }

        return in_array($relativePath, $this->allowFiles, true);
    }
}
