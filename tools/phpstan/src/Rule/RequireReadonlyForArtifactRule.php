<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Domain artifacts (Execution, Activity, Measurement, Observation, Occurrence,
 * Snapshot and their refinements) are immutable by definition (RunIt ADR-002,
 * M13.2) and therefore must be declared `readonly`. This guards the artifact
 * contracts against accidental mutability.
 *
 * @implements Rule<Node\Stmt\Class_>
 */
final class RequireReadonlyForArtifactRule extends AbstractSrcRule implements Rule
{
    /**
     * Canonical fully qualified artifact interface names, matching the resolved
     * names PHPStan produces for `implements` clauses (direct and inherited).
     *
     * @var list<string>
     */
    private const array ARTIFACT_INTERFACES = [
        'ItPack\RunIt\Contract\Domain\ExecutionInterface',
        'ItPack\RunIt\Contract\Domain\ActivityInterface',
        'ItPack\RunIt\Contract\Domain\MeasurementInterface',
        'ItPack\RunIt\Contract\Domain\ObservationInterface',
        'ItPack\RunIt\Contract\Domain\OccurrenceInterface',
        'ItPack\RunIt\Contract\Domain\SnapshotInterface',
        'ItPack\RunIt\Contract\Domain\ExecutionSnapshotInterface',
    ];

    public function __construct(
        string $srcRoot,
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
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

        if ($node->isReadonly()) {
            return [];
        }

        if (!str_starts_with($this->relativePath($scope), 'src/Domain/')) {
            return [];
        }

        $implemented = [];

        foreach ($node->implements as $name) {
            $interfaceName = $scope->resolveName($name);
            $implemented[] = $interfaceName;
            // Also collect all parent interfaces in the hierarchy
            $implemented = array_merge($implemented, $this->getParentInterfaces($interfaceName));
        }

        $matched = array_values(array_intersect($implemented, self::ARTIFACT_INTERFACES));

        if ([] === $matched) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf(
            'Domain artifact %s implements %s and must be declared readonly (RunIt M13.2).',
            $node->name instanceof Node\Identifier ? $node->name->name : 'anonymous',
            implode(', ', $matched),
        ))->identifier('runit.requireReadonlyArtifact')->build()];
    }

    /**
     * @return list<string>
     */
    private function getParentInterfaces(string $interfaceName): array
    {
        if (!$this->reflectionProvider->hasClass($interfaceName)) {
            return [];
        }

        $reflection = $this->reflectionProvider->getClass($interfaceName);
        $parents = [];

        foreach ($reflection->getInterfaces() as $parentReflection) {
            $parentName = $parentReflection->getName();
            $parents[] = $parentName;
            // Recursively get parent interfaces
            $parents = array_merge($parents, $this->getParentInterfaces($parentName));
        }

        return $parents;
    }
}
