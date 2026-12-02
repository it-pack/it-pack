<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require __DIR__ . '/../../vendor/autoload.php';

// Each executable function-like, including property hooks, starts at 1. Decisions add 1: if/elseif,
// loops, catch, non-default case and match arms, ternary, coalesce, and
// boolean/logical and/or. Nested function-likes are scored separately.
$root = $argv[1] ?? __DIR__ . '/../../src/Command';
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$violations = [];

try {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $paths = [];
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $paths[] = $file->getPathname();
        }
    }
    sort($paths);

    foreach ($paths as $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException("Cannot read $path");
        }
        $visitor = new class($path) extends NodeVisitorAbstract {
            /** @var list<array{node: FunctionLike, score: int}> */
            private array $stack = [];
            /** @var list<string> */
            public array $violations = [];

            public function __construct(private readonly string $path) {}

            public function enterNode(Node $node): null
            {
                if ($node instanceof FunctionLike) {
                    if ($node->getStmts() !== null) {
                        $this->stack[] = ['node' => $node, 'score' => 1];
                    }
                    return null;
                }
                if ($this->stack !== [] && $this->isDecision($node)) {
                    ++$this->stack[array_key_last($this->stack)]['score'];
                }
                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof FunctionLike && $node->getStmts() !== null) {
                    $item = array_pop($this->stack);
                    if ($item['score'] > 5) {
                        $name = match (true) {
                            $node instanceof Node\PropertyHook => sprintf(
                                'property $%s %s hook',
                                $node->getAttribute('propertyName'),
                                $node->name->toString(),
                            ),
                            $node instanceof Stmt\ClassMethod,
                            $node instanceof Stmt\Function_ => $node->name->toString(),
                            $node instanceof Expr\ArrowFunction => 'arrow function',
                            default => 'closure',
                        };
                        $this->violations[] = sprintf(
                            '%s:%d: %s has complexity %d (maximum 5)',
                            $this->path,
                            $node->getStartLine(),
                            $name,
                            $item['score'],
                        );
                    }
                }
                return null;
            }

            private function isDecision(Node $node): bool
            {
                return $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_
                    || $node instanceof Stmt\For_ || $node instanceof Stmt\Foreach_
                    || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_
                    || $node instanceof Stmt\Catch_ || ($node instanceof Stmt\Case_ && $node->cond !== null)
                    || ($node instanceof Node\MatchArm && $node->conds !== null)
                    || $node instanceof Expr\Ternary || $node instanceof Expr\BinaryOp\Coalesce
                    || $node instanceof Expr\AssignOp\Coalesce
                    || $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
                    || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr
                    || $node instanceof Expr\BinaryOp\LogicalXor;
            }
        };
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($parser->parse($source) ?? []);
        array_push($violations, ...$visitor->violations);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Complexity check failed: " . $error->getMessage() . PHP_EOL);
    exit(2);
}

foreach ($violations as $violation) {
    fwrite(STDERR, $violation . PHP_EOL);
}
printf("Complexity: %d violation(s), maximum 5\n", count($violations));
exit($violations === [] ? 0 : 1);
