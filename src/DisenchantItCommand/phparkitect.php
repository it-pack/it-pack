<?php

declare(strict_types=1);

$sharedHelpers = __DIR__ . '/../../tools/qa/phparkitect/base.php';
require_once is_file($sharedHelpers) ? $sharedHelpers : __DIR__ . '/tools/phparkitect.php';

use Arkitect\Analyzer\ClassDescription;
use Arkitect\Analyzer\FullyQualifiedClassName;
use Arkitect\ClassSet;
use Arkitect\CLI\Config;
use Arkitect\Expression\Description;
use Arkitect\Expression\Expression;
use Arkitect\Expression\ForClasses\HaveNameMatching;
use Arkitect\Expression\ForClasses\IsFinal;
use Arkitect\Expression\ForClasses\IsInterface;
use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespacesExactly;
use Arkitect\Rules\Rule;
use Arkitect\Rules\Violation;
use Arkitect\Rules\ViolationMessage;
use Arkitect\Rules\Violations;
use function ItPack\Qa\PhpArkitect\forbidSibling;
use function ItPack\Qa\PhpArkitect\layeredArchitecture;

return static function (Config $config): void {
    $classSet = ClassSet::fromDir(__DIR__ . '/src');

    $layeredRules = layeredArchitecture('ItPack\\DisenchantItCommand', [
        'Contract'    => 'Contract\\*',
        'ValueObject' => 'ValueObject\\*',
        'Core'        => 'Core\\*',
        'Adapter'     => 'Adapter\\*',
        'Command'     => 'Command\\*',
        'Factory'     => 'Factory\\*',
        'Console'     => 'Console\\*',
        'SDK'         => 'SDK\\*',
    ], [
        'Contract'    => [],
        'ValueObject' => [],
        'Core'        => ['Contract', 'ValueObject'],
        'Adapter'     => ['Contract', 'ValueObject'],
        'Command'     => ['Contract', 'ValueObject'],
        'Factory'     => ['Contract', 'ValueObject', 'Core', 'Adapter', 'Command'],
        'Console'     => ['Contract', 'ValueObject', 'Command'],
        'SDK'         => ['Contract', 'ValueObject', 'Core', 'Adapter', 'Command', 'Console', 'Factory'],
    ]);

    // ---------------------------------------------------------------------
    // Rule: interfaces should only depend on interfaces (keeps Contract pure).
    // ---------------------------------------------------------------------
    $interfaceDependencyRule = Rule::allClasses()
        ->that(new IsInterface())
        ->should(new class implements Expression {
            public function describe(ClassDescription $theClass, string $because): Description
            {
                return new Description('interfaces should only depend on interfaces', $because);
            }

            public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
            {
                foreach ($theClass->getDependencies() as $dependency) {
                    $fqcn = $dependency->getFQCN()->toString();

                    // Interfaces may depend on other interfaces, on our own
                    // closed value-object enums (e.g., LiteralRole, LiteralKind),
                    // and on external library types (e.g., nikic AST node types
                    // used as parameter types) — only flag dependencies on our
                    // OWN concrete classes.
                    if (interface_exists($fqcn) || enum_exists($fqcn) || !str_starts_with($fqcn, 'ItPack\\DisenchantItCommand\\')) {
                        continue;
                    }

                    // The analyzer resolves a generic in a PHPDoc (e.g. 'array<string, mixed>') to a class
                    // in the current namespace. PHP built-in type names are not our classes and must not be flagged.
                    $short = substr($fqcn, strrpos($fqcn, '\\') + 1);
                    if (in_array($short, [
                        'mixed', 'array', 'string', 'int', 'float', 'bool',
                        'null', 'void', 'object', 'callable', 'iterable',
                        'self', 'static', 'parent', 'false', 'true', 'never',
                    ], true)) {
                        continue;
                    }

                    $violations->add(Violation::createWithErrorLine(
                        $theClass->getFQCN(),
                        ViolationMessage::withDescription(
                            $this->describe($theClass, $because),
                            "depends on class {$fqcn}",
                        ),
                        $dependency->getLine(),
                        $theClass->getFilePath(),
                    ));
                }
            }
        })
        ->because('we want clean layered architecture (Contract depends only on interfaces)');

    // ---------------------------------------------------------------------
    // Rule: concrete classes should be final (composition over inheritance).
    // ---------------------------------------------------------------------
    $classesMustBeFinalRule = Rule::namespace('ItPack\DisenchantItCommand')
        ->should(new readonly class (false) implements Expression {
            public function __construct(private bool $flagExceptions = false)
            {
            }

            public function describe(ClassDescription $theClass, string $because): Description
            {
                return new Description('concrete classes should be final', $because);
            }

            public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
            {
                if ($theClass->isFinal() || $theClass->isInterface() || $theClass->isTrait() || $theClass->isEnum()) {
                    return;
                }

                if (!$this->flagExceptions && is_a($theClass->getFQCN(), Throwable::class, true)) {
                    return;
                }

                $violations->add(Violation::create(
                    $theClass->getFQCN(),
                    ViolationMessage::selfExplanatory($this->describe($theClass, $because)),
                    $theClass->getFilePath(),
                ));
            }
        })
        ->because('we want to enforce composition over inheritance');

    // ---------------------------------------------------------------------
    // Rule: final classes must be backed by an interface (mockable / ports).
    // This is what makes the hexagonal split real — every concrete adapter,
    // strategy, factory and collector implements a port.
    // ---------------------------------------------------------------------
    $finalClassesMustBeBackedRule = Rule::allClasses()
        ->that(new IsFinal())
        ->should(new readonly class (false, false, false) implements Expression {
            public function __construct(
                private bool $flagStaticMethods = false,
                private bool $flagExceptions = false,
                private bool $flagEnums = false,
            ) {
            }

            public function describe(ClassDescription $theClass, string $because): Description
            {
                return new Description('final classes should be backed by an interface', $because);
            }

            public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
            {
                if ($theClass->isInterface() || $theClass->isTrait()) {
                    return;
                }

                if (!$this->flagExceptions && is_a($theClass->getFQCN(), Throwable::class, true)) {
                    return;
                }

                if (!$this->flagEnums && $theClass->isEnum()) {
                    return;
                }

                $classMethods = array_unique(array_merge(
                    get_class_methods($theClass->getFQCN()),
                    ...array_map(
                        static fn (string $ancestor) => get_class_methods($ancestor),
                        array_map(
                            static fn (FullyQualifiedClassName $fqcn) => $fqcn->toString(),
                            $theClass->getExtends(),
                        ),
                    ),
                ), SORT_REGULAR);

                $interfaceMethods = array_unique(array_merge(...array_map(
                    static fn (string $interface) => get_class_methods($interface),
                    array_map(
                        static fn (FullyQualifiedClassName $fqcn) => $fqcn->toString(),
                        $theClass->getInterfaces(),
                    ),
                )));

                // Methods inherited/overridden from a parent class (e.g. a framework
                // abstract base's lifecycle hooks like NodeVisitorAbstract::enterNode)
                // belong to that base's contract, not this class's own port surface —
                // do not require them to appear on our port interface.
                $inheritedMethods = [];
                foreach ($theClass->getExtends() as $parentFqcn) {
                    foreach (get_class_methods($parentFqcn->toString()) as $inherited) {
                        $inheritedMethods[strtolower($inherited)] = true;
                    }
                }

                $reflectionClass = new ReflectionClass($theClass->getFQCN());

                foreach ($classMethods as $classMethod) {
                    if (str_starts_with($classMethod, '__') && $classMethod !== '__invoke') {
                        continue;
                    }

                    if (isset($inheritedMethods[strtolower($classMethod)])) {
                        continue;
                    }

                    if (!$this->flagStaticMethods && $reflectionClass->getMethod($classMethod)->isStatic()) {
                        continue;
                    }

                    if (!in_array($classMethod, $interfaceMethods, true)) {
                        $violations->add(Violation::create(
                            $theClass->getFQCN(),
                            ViolationMessage::withDescription(
                                $this->describe($theClass, $because),
                                "implements no interface for {$classMethod}",
                            ),
                            $theClass->getFilePath(),
                        ));
                    }
                }
            }
        })
        ->because('we want all classes to be mockable behind a port');

    // ---------------------------------------------------------------------
    // Rule: factories are final (and, per REFACTORING_PLAN §0, instantiated
    // and expose build(); the no-static-product-create discipline is enforced
    // by review until an Expression is added).
    // ---------------------------------------------------------------------
    $factoryFinalRule = Rule::allClasses()
        ->that(new HaveNameMatching('*Factory'))
        ->should(new IsFinal())
        ->because('factories are final and composed, never subclassed');

    // ---------------------------------------------------------------------
    // Rule: Core must never depend on RunIt (future base execution layer).
    // DisenchantItCommand stays RunIt-free; RunIt is wired in later via a bridge
    // package (REFACTORING_PLAN §17 / ADR-0005). Implemented via the shared
    // it-pack phparkitect helper (tools/qa/phparkitect/forbid-sibling.php),
    // making DisenchantItCommand the first consumer of the consolidated base.
    // ---------------------------------------------------------------------
    $coreNotRunItRule = forbidSibling(
        'ItPack\DisenchantItCommand\Core',
        'ItPack\RunIt\*',
        'Core must not depend on the future RunIt execution layer',
    );

    $commandNotRunItRule = forbidSibling(
        'ItPack\DisenchantItCommand\Command',
        'ItPack\RunIt\*',
        'Command handling must not depend on RunIt',
    );
    $commandDirectionRules = [];
    foreach ([
        'Request' => ['Report', 'UseCase', 'Dispatch'],
        'Report' => ['UseCase', 'Dispatch'],
        'UseCase' => ['Dispatch'],
    ] as $source => $forbidden) {
        foreach ($forbidden as $target) {
            $commandDirectionRules[] = forbidSibling(
                'ItPack\\DisenchantItCommand\\Command\\' . $source,
                'ItPack\\DisenchantItCommand\\Command\\' . $target . '\\*',
                'command dependencies must follow request, report, use case, dispatch direction',
            );
        }
    }
    $consoleNotRunItRule = forbidSibling(
        'ItPack\DisenchantItCommand\Console',
        'ItPack\RunIt\*',
        'Console projection must not depend on RunIt',
    );
    $applicationNotSdkFactoryRules = [];
    foreach (['Core', 'Command'] as $layer) {
        $applicationNotSdkFactoryRules[] = forbidSibling(
            'ItPack\\DisenchantItCommand\\' . $layer,
            'ItPack\DisenchantIt\Factory\DisenchanterFactory',
            'application code must not depend on the concrete SDK factory',
        );
    }
    $rootBoundaryRule = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespacesExactly('ItPack\DisenchantItCommand'))
        ->should(new NotDependsOnTheseNamespaces([
            'ItPack\DisenchantItCommand\Adapter',
            'ItPack\DisenchantItCommand\Console',
            'ItPack\DisenchantItCommand\Factory',
            'ItPack\RunIt',
        ]))
        ->because('root-level classes must not bypass integration boundaries');

    $config->add(
        $classSet,
        ...[
            ...$layeredRules,
            $interfaceDependencyRule,
            $classesMustBeFinalRule,
            $finalClassesMustBeBackedRule,
            $factoryFinalRule,
            $coreNotRunItRule,
            $commandNotRunItRule,
            ...$commandDirectionRules,
            $consoleNotRunItRule,
            ...$applicationNotSdkFactoryRules,
            $rootBoundaryRule,
        ],
    );
};
