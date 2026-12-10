<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use Go\ParserReflection\ReflectionClass as ParserReflectionClass;
use ItPack\DisenchantIt\Contract\Inventory\ProjectSymbolInventoryChangesInterface as InventoryChangesInterface;
use ItPack\DisenchantIt\Contract\Inventory\ProjectSymbolInventoryInterface;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RuntimeException;

/** Closed-world validation only: no runtime reflection or expression evaluation. */
final readonly class ProjectSymbolInventory implements ProjectSymbolInventoryInterface, InventoryChangesInterface
{
    public function __construct(
        private ParserFactory                          $parserFactory = new ParserFactory(),
        private InventoryNodeTraverserFactoryInterface $nodeTraverserFactory = new InventoryNodeTraverserFactory(),
        private InventoryNodeFinderInterface           $inventoryNodeFinder = new InventoryNodeFinder(),
    ) {
    }

    public function validate(array $sources): void
    {
        $this->validateRelationships($this->collectSymbols($sources));
    }

    public function validateChanges(array $original, array $proposed): void
    {
        $originalSymbols = $this->collectSymbols($original);
        $proposedSymbols = $this->collectSymbols($proposed);
        $this->validateRelationships($originalSymbols);
        $this->validateRelationships($proposedSymbols);
        $before = $this->collectOverrides($originalSymbols);
        $after = $this->collectOverrides($proposedSymbols);
        if (array_diff_key($after, $before) !== []) {
            throw new RuntimeException('New inherited constant collision in project inventory.');
        }
        // Check for changed or removed overrides
        foreach ($before as $key => $value) {
            if (!isset($after[$key])) {
                throw new RuntimeException('Changed inherited constant collision in project inventory.');
            }
            if ($after[$key] !== $value) {
                throw new RuntimeException('Changed inherited constant collision in project inventory.');
            }
        }
    }

    /**
     * @param array<string, string> $sources
     * @return array<string, array{kind: string, flags: int, relations: list<array{string, string}>, constants: array<string, array{name: string, value: string, declaration: string}>, fingerprint: string}>
     */
    private function collectSymbols(array $sources): array
    {
        if (count($sources) > self::MAX_FILES) {
            throw new RuntimeException('Project inventory file limit exceeded.');
        }

        $parser = $this->parserFactory->createForNewestSupportedVersion();
        /** @var array<string, array{kind: string, flags: int, relations: list<array{string, string}>, constants: array<string, array{name: string, value: string, declaration: string}>, fingerprint: string}> $symbols */
        $symbols = [];
        $shortNames = [];
        $bytes = 0;
        foreach ($sources as $source) {
            $this->validateFileLimits($source);
            $bytes += strlen($source);
            $this->validateMaxBytes($bytes);

            /** @var array<int, int|array{int, string}> $tokens */
            $tokens = token_get_all($source);
            $this->validateTokenLimits($tokens);
            $this->validateTokenNesting($tokens);
            unset($tokens);

            $nodes = $this->parseAndResolveNames($parser, $source);
            $this->checkNestingDepth($nodes);

            $this->validateDynamicCalls($nodes);
            $this->validateStringLiterals($nodes);
            $this->validateMethodCalls($nodes);

            $topLevelTypes = $this->collectTopLevelTypes($nodes);

            foreach ($this->inventoryNodeFinder->findClassLike(...$nodes) as $node) {
                $result = $this->validateTypeNode($node, $topLevelTypes);
                if (isset($symbols[$result['key']])) {
                    throw new RuntimeException('Duplicate type in project inventory: ' . $result['key']);
                }
                if (isset($shortNames[$result['shortName']])) {
                    throw new RuntimeException('Ambiguous short type name in project inventory: ' . $result['shortName']);
                }
                $shortNames[$result['shortName']] = true;
                $symbols[$result['key']] = $result['symbol'];
                if (count($symbols) > self::MAX_SYMBOLS) {
                    throw new RuntimeException('Project inventory symbol limit exceeded.');
                }
            }
        }

        return $symbols;
    }

    private function validateFileLimits(string $source): void
    {
        if (strlen($source) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Project inventory per-file byte limit exceeded.');
        }
    }

    /**
     * @param array<int, int|array{int, string}> $tokens
     */
    private function validateTokenLimits(array $tokens): void
    {
        $meaningfulTokens = 0;
        foreach ($tokens as $token) {
            if (is_array($token)) {
                $id = $token[0];
                if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $meaningfulTokens++;
                }
            } else {
                $meaningfulTokens++;
            }
        }
        if ($meaningfulTokens > self::MAX_TOKENS) {
            throw new RuntimeException('Project inventory meaningful token limit exceeded.');
        }
    }

    /**
     * @param array<int, int|array{int, string}> $tokens
     */
    private function validateTokenNesting(array $tokens): void
    {
        $depth = 0;
        foreach ($tokens as $token) {
            if (is_array($token)) {
                $id = $token[0];
                if (in_array($id, [T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                    if ($depth > self::MAX_NESTING) {
                        throw new RuntimeException('Project inventory nesting limit exceeded.');
                    }
                }
                continue;
            }
            if (!is_string($token)) {
                throw new RuntimeException('Invalid project inventory token.');
            }
            if (str_contains('([{', $token)) {
                $depth++;
                if ($depth > self::MAX_NESTING) {
                    throw new RuntimeException('Project inventory nesting limit exceeded.');
                }
            }
            if (str_contains(')]}', $token)) {
                $depth--;
                if ($depth < 0) {
                    throw new RuntimeException('Invalid project inventory nesting.');
                }
            }
        }
    }

    /**
     * @return list<Node>
     */
    private function parseAndResolveNames(Parser $parser, string $source): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        $nodes = $traverser->traverse($parser->parse($source) ?? []);
        /** @var list<Node> $nodes */
        return array_values($nodes);
    }

    /**
     * @param list<Node> $nodes
     */
    private function validateDynamicCalls(array $nodes): void
    {
        $dynamicCallFunctions = [
            'class_alias',
            'call_user_func',
            'call_user_func_array',
            'forward_static_call',
            'forward_static_call_array',
        ];
        foreach ($this->inventoryNodeFinder->findFuncCall(...$nodes) as $call) {
            $functionName = $call->name instanceof Name ? strtolower($call->name->getLast()) : '';
            if ($functionName !== '' && in_array($functionName, $dynamicCallFunctions, true)) {
                throw new RuntimeException('Dynamic class alias or call in project inventory: ' . $functionName);
            }
            if (!$call->name instanceof Name) {
                throw new RuntimeException(
                    'Dynamic class alias or call in project inventory: variable function call',
                );
            }
        }
    }

    /**
     * @param list<Node> $nodes
     */
    private function validateStringLiterals(array $nodes): void
    {
        foreach ($this->inventoryNodeFinder->findFuncCall(...$nodes) as $call) {
            $functionName = $call->name instanceof Name ? strtolower($call->name->getLast()) : '';
            if ($functionName === 'class_alias') {
                throw new RuntimeException('Dynamic class alias in project inventory.');
            }
        }
    }

    /**
     * @param list<Node> $nodes
     */
    private function validateMethodCalls(array $nodes): void
    {
        $dynamicMethodNames = [
            'fromcallable',
            '__invoke',
            'invoke',
            'invokeargs',
        ];
        foreach ($this->inventoryNodeFinder->findMethodCall(...$nodes) as $call) {
            if (!$call instanceof MethodCall && !$call instanceof NullsafeMethodCall
                && !$call instanceof StaticCall) {
                continue;
            }
            if (!$call->name instanceof Identifier) {
                throw new RuntimeException('Dynamic callable in project inventory: dynamic method name');
            }
            $methodName = strtolower($call->name->toString());
            $this->validateStaticCall($call, $methodName);
            if (in_array($methodName, $dynamicMethodNames, true)) {
                throw new RuntimeException('Dynamic callable in project inventory: ' . $methodName);
            }
        }
    }

    private function validateStaticCall(
        MethodCall|NullsafeMethodCall|StaticCall $call,
        string $methodName,
    ): void {
        if (!$call instanceof StaticCall || !$call->class instanceof Name) {
            return;
        }
        $className = strtolower($call->class->getLast());
        if ($className === 'closure' && $methodName === 'fromcallable') {
            throw new RuntimeException('Dynamic callable in project inventory: Closure::fromCallable');
        }
        if ($className === 'reflectionfunction' && $methodName === 'fromcallable') {
            throw new RuntimeException(
                'Dynamic callable in project inventory: ReflectionFunction::fromCallable',
            );
        }
    }

    /**
     * @param list<Node> $nodes
     * @return array<int, bool>
     */
    private function collectTopLevelTypes(array $nodes): array
    {
        $topLevelTypes = [];
        foreach ($nodes as $statement) {
            foreach ($statement instanceof Namespace_ ? $statement->stmts : [$statement] as $topLevel) {
                if ($topLevel instanceof ClassLike) {
                    $topLevelTypes[spl_object_id($topLevel)] = true;
                }
            }
        }
        return $topLevelTypes;
    }

    /**
     * @param array<int, bool> $topLevelTypes
     * @return array{key: string, symbol: array{kind: string, flags: int, relations: list<array{string, string}>, constants: array<string, array{name: string, value: string, declaration: string}>, fingerprint: string}, shortName: string}
     */
    private function validateTypeNode(
        ClassLike $node,
        array $topLevelTypes,
    ): array {
        if (!$node->name instanceof Identifier || !isset($node->namespacedName)) {
            throw new RuntimeException('Anonymous or unresolved type in project inventory.');
        }
        if (!isset($topLevelTypes[spl_object_id($node)])) {
            throw new RuntimeException('Conditional or nested type in project inventory.');
        }

        $reflection = new ParserReflectionClass($node->namespacedName->toString(), $node);
        $key = strtolower($reflection->getName());
        $shortName = strtolower($reflection->getShortName());

        $relations = $this->collectRelations($node);
        $constants = $this->collectConstants($node);
        $docComment = $node->getDocComment();
        $docCommentText = $docComment instanceof \PhpParser\Comment\Doc ? $docComment->getText() : '';
        $fingerprint = hash('xxh64', $docCommentText . serialize($constants));

        $kind = match (true) {
            $node instanceof Class_ => 'class',
            $node instanceof Interface_ => 'interface',
            $node instanceof Trait_ => 'trait',
            default => 'enum',
        };
        $symbol = [
            'kind' => $kind,
            'flags' => $node instanceof Class_ ? $node->flags : 0,
            'relations' => $relations,
            'constants' => $constants,
            'fingerprint' => $fingerprint,
        ];
        return ['key' => $key, 'symbol' => $symbol, 'shortName' => $shortName];
    }

    /**
     * @return list<array{string, string}>
     */
    private function collectRelations(ClassLike $node): array
    {
        $relations = [];
        if ($node instanceof Class_ && $node->extends instanceof Name) {
            $relations[] = [$node->extends->toString(), 'class'];
        }
        if ($node instanceof Class_ || $node instanceof Enum_) {
            foreach ($node->implements as $interface) {
                $relations[] = [$interface->toString(), 'interface'];
            }
        } elseif ($node instanceof Interface_) {
            foreach ($node->extends as $interface) {
                $relations[] = [$interface->toString(), 'interface'];
            }
        }
        // Collect trait uses for classes, enums, and traits
        if ($node instanceof Class_ || $node instanceof Enum_ || $node instanceof Trait_) {
            foreach ($node->stmts as $statement) {
                if ($statement instanceof TraitUse) {
                    foreach ($statement->traits as $trait) {
                        $relations[] = [$trait->toString(), 'trait'];
                    }
                }
            }
        }
        return $relations;
    }

    /**
     * @return array<string, array{name: string, value: string, declaration: string}>
     */
    private function collectConstants(ClassLike $node): array
    {
        $constants = [];
        $printer = new Standard();
        foreach ($node->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                // TraitUse relations are collected in collectRelations, not here
                continue;
            }

            if ($statement instanceof ClassConst) {
                $declaration = $printer->prettyPrint([$statement]);
                foreach ($statement->consts as $constant) {
                    $name = $constant->name->toString();
                    if (isset($constants[$name])) {
                        throw new RuntimeException('Duplicate constant in project inventory: ' . $name);
                    }
                    $value = $printer->prettyPrint([$constant]);
                    $constants[$name] = ['name' => $name, 'value' => $value, 'declaration' => $declaration];
                }

                continue;
            }

            if ($statement instanceof EnumCase) {
                $name = $statement->name->toString();
                if (isset($constants[$name])) {
                    throw new RuntimeException('Duplicate enum member in project inventory: ' . $name);
                }
                $declaration = $printer->prettyPrint([$statement]);
                $constants[$name] = ['name' => $name, 'value' => $declaration, 'declaration' => $declaration];
            }
        }
        return $constants;
    }

    /**
     * @param list<Node> $nodes
     */
    private function checkNestingDepth(array $nodes): void
    {
        $this->nodeTraverserFactory->build()
            ->traverse($nodes);
    }

    private function validateMaxBytes(int $bytes): void
    {
        if ($bytes > self::MAX_BYTES) {
            throw new RuntimeException('Project inventory byte limit exceeded.');
        }
    }

    /**
     * @param array<string, array{kind: string, flags: int, relations: list<array{string, string}>, constants: array<string, array{name: string, value: string, declaration: string}>, fingerprint: string}> $symbols
     * @return array<string, string>
     */
    private function collectOverrides(array $symbols): array
    {
        // Build parent map to identify true roots (classes with no class parents)
        /** @var array<string, bool> $hasParent */
        $hasParent = [];
        /** @var array<string, list<string>> $children */
        $children = [];
        foreach ($symbols as $class => $info) {
            $hasParent[$class] = false;
            $children[$class] = [];
            foreach ($info['relations'] as [$relation, $kind]) {
                $key = strtolower($relation);
                if (isset($symbols[$key]) && $kind === 'class') {
                    $hasParent[$class] = true;
                    $children[$key][] = $class;
                }
            }
        }

        // True roots: classes with no class parents
        $roots = array_keys(array_filter($hasParent, static fn (bool $v): bool => !$v), true, true);

        // Single comprehensive traversal from all true roots
        $visits = 0;
        $overrides = [];
        $globalSeen = [];
        $globalActive = [];

        /**
         * @param string $class
         * @param list<string> $path
         * @param array<string, array{owner: string, viaTrait: bool}> $constantOwners
         * @return array<string, array{owner: string, viaTrait: bool}>
         */
        $traverse = function (string $class, array $path, array $constantOwners) use (
            &$traverse,
            &$visits,
            &$overrides,
            &$globalSeen,
            &$globalActive,
            $symbols,
            $children
        ): array {
            if (isset($globalSeen[$class])) {
                return $constantOwners;
            }
            if (++$visits > self::MAX_RELATIONSHIP_VISITS) {
                throw new RuntimeException('Project inventory relationship limit exceeded.');
            }
            if (isset($globalActive[$class])) {
                throw new RuntimeException('Repeated or cyclic project type relationship: ' . $class);
            }
            if (!isset($symbols[$class])) {
                throw new RuntimeException('Unresolved project type relationship: ' . $class);
            }
            $globalSeen[$class] = true;
            $globalActive[$class] = true;
            /** @var list<string> $newPath */
            $newPath = [...$path, $class];

            // Process constants in this class
            foreach ($symbols[$class]['constants'] as $name => $constInfo) {
                /** @var array{owner: string, viaTrait: bool} $ownerInfo */
                $ownerInfo = $constantOwners[$name] ?? ['owner' => '', 'viaTrait' => false];
                if (isset($constantOwners[$name])) {
                    $owner = $ownerInfo['owner'];
                    $ownerViaTrait = $ownerInfo['viaTrait'];
                    $currentViaTrait = false;
                    // Record ALL overrides with path for comparison
                    /** @var list<string> $subPath */
                    $subPath = array_slice($newPath, (int) array_search($owner, $newPath, true));
                    $pathKey = implode('>', $subPath);
                    $key = "{$owner}|{$class}|{$name}|{$pathKey}";
                    $ownerDecl = $symbols[$owner]['constants'][$name]['declaration'] ?? '';
                    $currentDecl = $constInfo['declaration'] ?? '';
                    $overrides[$key] = $ownerDecl . '|' . $currentDecl;
                } else {
                    $constantOwners[$name] = ['owner' => $class, 'viaTrait' => false];
                }
            }

            // Traverse children (class inheritance only)
            foreach ($children[$class] as $child) {
                $constantOwners = $traverse($child, $newPath, $constantOwners);
            }

            unset($globalActive[$class]);
            return $constantOwners;
        };

        foreach ($roots as $root) {
            $constantOwners = [];
            $traverse($root, [], $constantOwners);
        }

        // Handle any unvisited classes (disconnected components, cycles)
        foreach ($symbols as $class => $_) {
            if (!isset($globalSeen[$class])) {
                $constantOwners = [];
                $traverse($class, [], $constantOwners);
            }
        }

        return $overrides;
    }

    /**
     * @param array<string, array{kind: string, flags: int, relations: list<array{string, string}>, constants: array<string, array{name: string, value: string, declaration: string}>, fingerprint: string}> $symbols
     */
    private function validateRelationships(array $symbols): void
    {
        // Distinguish shared interface ancestors from cycles and distinct declarations.
        $visits = 0;
        foreach ($symbols as $root => $_) {
            /** @var list<array{string, bool, string, list<string>}> $pending */
            $pending = [[$root, false, 'root', []]];
            $seen = [];
            $active = [];
            /** @var array<string, array{owner: string, viaTrait: bool}> $constantOwners */
            $constantOwners = [];
            while ($pending !== []) {
                if (++$visits > self::MAX_RELATIONSHIP_VISITS) {
                    throw new RuntimeException('Project inventory relationship limit exceeded.');
                }
                $entry = array_pop($pending);
                if (!is_array($entry) || !isset($entry[0], $entry[1], $entry[2], $entry[3])
                    || !is_string($entry[0]) || !is_bool($entry[1]) || !is_string($entry[2]) || !is_array($entry[3])) {
                    throw new RuntimeException('Invalid project type relationship.');
                }
                [$current, $leaving, $viaKind, $path] = $entry;
                if ($leaving) {
                    unset($active[$current]);
                    continue;
                }
                if (isset($active[$current])) {
                    throw new RuntimeException('Repeated or cyclic project type relationship: ' . $current);
                }
                if (!isset($symbols[$current])) {
                    throw new RuntimeException('Unresolved project type relationship: ' . $current);
                }
                if (isset($seen[$current])) {
                    if ($symbols[$current]['kind'] !== 'interface') {
                        throw new RuntimeException('Repeated project type relationship: ' . $current);
                    }
                    continue;
                }
                $seen[$current] = true;
                $active[$current] = true;
                $newPath = [...$path, $current];
                $pending[] = [$current, true, $viaKind, $path];
                foreach ($symbols[$current]['constants'] as $name => $constInfo) {
                    if (isset($constantOwners[$name])) {
                        $ownerInfo = $constantOwners[$name];
                        $owner = $ownerInfo['owner'];
                        $ownerViaTrait = $ownerInfo['viaTrait'];
                        $currentViaTrait = $viaKind === 'trait';
                        // Allow override only for class inheritance (not trait composition)
                        // If owner was via trait, or current is via trait, reject the collision
                        if ($ownerViaTrait || $currentViaTrait || !isset($active[$owner])) {
                            throw new RuntimeException('Inherited or trait constant collision: ' . $name);
                        }
                    } else {
                        $constantOwners[$name] = ['owner' => $current, 'viaTrait' => $viaKind === 'trait'];
                    }
                }
                foreach ($symbols[$current]['relations'] as [$relation, $kind]) {
                    $key = strtolower($relation);
                    if (isset($symbols[$key]) && $symbols[$key]['kind'] !== $kind) {
                        throw new RuntimeException('Invalid project type relationship: ' . $relation);
                    }
                    $pending[] = [$key, false, $kind, $newPath];
                }
            }
        }
    }
}
