<?php

declare(strict_types=1);

namespace ItPack\Qa\PhpArkitect;

use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\RuleBuilders\Architecture\Architecture;
use Arkitect\Rules\DSL\ArchRule;
use Arkitect\Rules\Rule;

// Development-only fallback for split checkouts without the monorepo QA tools.
/**
 * @param array<string, string> $components
 * @param array<string, list<string>> $dependencies
 * @return array<ArchRule>
 */
function layeredArchitecture(string $root, array $components, array $dependencies): array
{
    $arch = Architecture::withComponents();
    foreach ($components as $name => $glob) {
        $arch = $arch->component($name)->definedBy($root . '\\' . $glob);
    }
    foreach ($dependencies as $from => $mayDependOn) {
        $arch = $arch->where($from)->mayDependOnComponents(...$mayDependOn);
    }

    return iterator_to_array($arch->rules());
}

function forbidSibling(string $namespace, string $forbiddenPrefix, string $because): ArchRule
{
    return Rule::namespace($namespace)
        ->should(new NotDependsOnTheseNamespaces([$forbiddenPrefix]))
        ->because($because);
}
