<?php

declare(strict_types=1);

use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\While_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\LogicalXor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require __DIR__ . '/../../vendor/autoload.php';

// Each executable function-like, including property hooks, starts at 1. Decisions add 1: if/elseif,
// loops, catch, non-default case and match arms, ternary, coalesce, and
// boolean/logical and/or. Nested function-likes are scored separately.
$root = $argv[1] ?? __DIR__ . '/../../src/Command';
$parser = new ParserFactory()->createForNewestSupportedVersion();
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
                            $node instanceof PropertyHook => sprintf(
                                'property $%s %s hook',
                                $node->getAttribute('propertyName'),
                                $node->name->toString(),
                            ),
                            $node instanceof ClassMethod,
                            $node instanceof Function_ => $node->name->toString(),
                            $node instanceof ArrowFunction => 'arrow function',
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
                return $node instanceof If_ || $node instanceof ElseIf_
                    || $node instanceof For_ || $node instanceof Foreach_
                    || $node instanceof While_ || $node instanceof Do_
                    || $node instanceof Catch_ || ($node instanceof Case_ && $node->cond instanceof Expr)
                    || ($node instanceof MatchArm && $node->conds !== null)
                    || $node instanceof Ternary || $node instanceof Coalesce
                    || $node instanceof Expr\AssignOp\Coalesce
                    || $node instanceof BooleanAnd || $node instanceof BooleanOr
                    || $node instanceof LogicalAnd || $node instanceof LogicalOr
                    || $node instanceof LogicalXor;
            }
        };
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($parser->parse($source) ?? []);
        array_push($violations, ...$visitor->violations);
    }
} catch (Throwable $throwable) {
    fwrite(STDERR, "Complexity check failed: " . $throwable->getMessage() . PHP_EOL);
    exit(2);
}

foreach ($violations as $violation) {
    fwrite(STDERR, $violation . PHP_EOL);
}
printf("Complexity: %d violation(s), maximum 5\n", count($violations));
exit($violations === [] ? 0 : 1);
