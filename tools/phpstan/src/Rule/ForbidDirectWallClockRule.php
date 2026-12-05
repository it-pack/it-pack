<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;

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
     * Argument position of the optional numeric timestamp for clock functions
     * whose determinism depends on an explicit timestamp argument.
     *
     * @var array<string, int>
     */
    private const array TIMESTAMP_POSITIONS = [
        'date' => 1,
        'gmdate' => 1,
        'idate' => 1,
        'getdate' => 0,
    ];

    /** @var class-string<Node> */
    private string $nodeType;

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

    /**
     * @return class-string<Node>
     */
    public function getNodeType(): string
    {
        return $this->nodeType;
    }

    /**
     * @return list<IdentifierRuleError>
     *
     * @throws ShouldNotHappenException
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
            return $this->processFuncCall($node, $node->name);
        }

        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
            return $this->processNew($node, $node->class);
        }

        return [];
    }

    /**
     * @return list<IdentifierRuleError>
     *
     * @throws ShouldNotHappenException
     */
    private function processFuncCall(Node\Expr\FuncCall $node, Node\Name $name): array
    {
        $function = strtolower($name->toString());
        $clockFunctions = [
            'time', 'microtime', 'date', 'gmdate',
            'mktime', 'gmmktime', 'getdate', 'localtime', 'idate',
            'gettimeofday', 'date_create_immutable',
        ];

        if (!in_array($function, $clockFunctions, true)) {
            return [];
        }

        // `date_create_immutable()` takes a datetime value to classify, not a
        // numeric timestamp: only deterministic values (e.g. '@946684800')
        // are allowed; 'now'/null/missing read the current time.
        if ('date_create_immutable' === $function && $this->isDeterministicDatetime($node->getArgs()[0] ?? null)) {
            return [];
        }

        // `date`/`gmdate`/`idate` (timestamp at index 1) and `getdate` (index 0)
        // are deterministic only with an explicit non-null timestamp; a missing
        // or literal-null argument reads current time.
        if (isset(self::TIMESTAMP_POSITIONS[$function])
            && $this->hasExplicitTimestamp($node, self::TIMESTAMP_POSITIONS[$function])) {
            return [];
        }

        $message = 'Direct wall-clock call %s() is forbidden outside adapters; '
            .'use the MonotonicClockInterface port (RunIt M13.2).';

        return [RuleErrorBuilder::message(sprintf($message, $function))
            ->identifier('runit.forbidWallClock.func')
            ->build()];
    }

    /**
     * @return list<IdentifierRuleError>
     *
     * @throws ShouldNotHappenException
     */
    private function processNew(Node\Expr\New_ $node, Node\Name $class): array
    {
        $class = ltrim($class->toString(), '\\');

        // Only flag actual PHP built-in date/time classes that read current time.
        // Use exact FQCN match (case-insensitive) and classify the first
        // constructor argument: 'now'/null/missing read current time, while
        // deterministic values (e.g. '@946684800') are allowed.
        $builtInClockClasses = ['datetime', 'datetimeimmutable'];

        if (!in_array(strtolower($class), $builtInClockClasses, true)) {
            return [];
        }

        if ($this->isDeterministicDatetime($node->getArgs()[0] ?? null)) {
            return [];
        }

        $message = 'Direct wall-clock construction of %s is forbidden outside adapters; '
            .'use the MonotonicClockInterface port (RunIt M13.2).';

        return [RuleErrorBuilder::message(sprintf($message, $class))
            ->identifier('runit.forbidWallClock.new')
            ->build()];
    }

    /**
     * Explicit non-null timestamp at the given argument position makes a call
     * deterministic. A missing argument, an unpacked argument or a literal
     * `null` all fall back to reading the current time.
     */
    private function hasExplicitTimestamp(Node\Expr\FuncCall $node, int $position): bool
    {
        $arg = $node->getArgs()[$position] ?? null;

        if (null === $arg || $arg->unpack) {
            return false;
        }

        return !$this->isNullConst($arg->value);
    }

    private function isNullConst(Node $value): bool
    {
        return $value instanceof Node\Expr\ConstFetch
            && 'null' === $value->name->toLowerString();
    }

    /**
     * A datetime constructor/argument is deterministic only for literal values
     * other than 'now' (e.g. '@946684800'); variables and null read current time.
     */
    private function isDeterministicDatetime(?Node\Arg $arg): bool
    {
        if (null === $arg || $arg->unpack) {
            return false;
        }

        $value = $arg->value;

        if ($value instanceof Node\Scalar\String_) {
            return 0 !== strcasecmp('now', $value->value);
        }

        return $value instanceof Node\Scalar\Int_;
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
