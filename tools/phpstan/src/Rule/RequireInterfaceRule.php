<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;

/**
 * Every concrete class must implement an appropriate interface (RunIt AGENTS.md,
 * M13.2). This keeps consumers and adapters programming against contracts, not
 * concrete types, and keeps the hexagon invertible.
 *
 * A bounded set of existing value-object, configuration, test-harness and
 * behavioural-helper classes are exempted (documented in docs/qa.md) because
 * extracting a semantic interface for them is a separate, tracked follow-up.
 *
 * @implements Rule<Node\Stmt\Class_>
 */
final class RequireInterfaceRule extends AbstractSrcRule implements Rule
{
    /**
     * @param list<string> $exemptDirectories relative directories (under src/) whose classes are exempt
     * @param list<string> $exemptFiles       relative file paths (under src/) individually exempt
     */
    public function __construct(
        string $srcRoot,
        private readonly array $exemptDirectories,
        private readonly array $exemptFiles,
        private readonly ReflectionProvider $reflectionProvider,
    ) {
        parent::__construct($srcRoot);
    }

    /**
     * @return class-string<Node\Stmt\Class_>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Class_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     * @throws ShouldNotHappenException
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

        if ($node->isAnonymous()) {
            return [];
        }

        // Abstract classes are not concrete; they don't need a direct interface.
        if ($node->isAbstract()) {
            return [];
        }

        $relativePath = $this->relativePath($scope);

        if (array_any(
            $this->exemptDirectories,
            fn($directory) => str_starts_with($relativePath, rtrim($directory, '/') . '/'))
        ) {
            return [];
        }

        if (in_array($relativePath, $this->exemptFiles, true)) {
            return [];
        }

        if ([] !== $node->implements) {
            return [];
        }

        if (null !== $node->extends) {
            $parent = $scope->resolveName($node->extends);
            if ($this->reflectionProvider->hasClass($parent)
                && [] !== $this->reflectionProvider->getClass($parent)->getInterfaces()) {
                return [];
            }
        }

        return [RuleErrorBuilder::message(sprintf(
            'Concrete class %s must implement an interface (RunIt M13.2).',
            $node->name instanceof Node\Identifier ? $node->name->name : 'anonymous',
        ))->identifier('runit.requireInterface')->build()];
    }
}
