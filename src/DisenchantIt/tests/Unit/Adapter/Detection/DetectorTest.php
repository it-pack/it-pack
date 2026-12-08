<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Detection;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Detection\Detector;
use ItPack\DisenchantIt\Adapter\Detection\ParsedSourceCache;
use ItPack\DisenchantIt\Adapter\Detection\RoleClassifier;
use ItPack\DisenchantIt\Contract\Detection\MagicLiteralVisitorInterface;
use ItPack\DisenchantIt\Contract\Detection\MagicStringVisitorFactoryInterface;
use ItPack\DisenchantIt\Contract\Detection\ParsedSourceCacheInterface;
use ItPack\DisenchantIt\Contract\Detection\ParserFactoryInterface;
use ItPack\DisenchantIt\Contract\Detection\TraverserFactoryInterface;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\SourceTooLargeException;
use ItPack\DisenchantIt\Factory\MagicStringVisitorFactory;
use ItPack\DisenchantIt\Factory\NikicParserFactory;
use ItPack\DisenchantIt\Factory\NikicTraverserFactory;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use ItPack\DisenchantIt\ValueObject\Source\SourceCode;
use PhpParser\Error as ParserError;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(Detector::class)]
final class DetectorTest extends Unit
{
    public function testDuplicateShortNamesRetainNamespaceIdentity(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );

        $source = <<<'PHP'
            <?php
            namespace First { class Item { function value() { return 'same'; } } }
            namespace Second { trait item { function value() { return 'same'; } } }
            PHP;

        $literals = $detector->scanSource(new SourceCode($source));
        self::assertSame(['\\First\\Item', '\\Second\\item'], array_map(
            static fn (LiteralInterface $literal): string => $literal->className,
            $literals,
        ));
    }

    public function testNestedNamedClassRestoresOuterContextAndSkipsAnonymousBody(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );
        $source = <<<'PHP'
            <?php
            namespace App;
            class OuterType {
                function outer() {
                    class InnerType { function inner() { return 'inner-value'; } }
                    $anonymous = new class { function method() { return 'anonymous-value'; } };
                    return 'outer-value';
                }
            }
            PHP;
        $literals = $detector->scanSource(new SourceCode($source));
        self::assertSame(['\\App\\InnerType', '\\App\\OuterType'], array_map(
            static fn (LiteralInterface $literal): string => $literal->className,
            $literals,
        ));
        self::assertSame(['inner', 'outer'], array_map(
            static fn (LiteralInterface $literal): string => $literal->methodName,
            $literals,
        ));
    }

    public function testScanSourceReturnsEmptyWhenParserReturnsNull(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->method('parse')->willReturn(null);

        $parserFactory = $this->createMock(ParserFactoryInterface::class);
        $parserFactory->method('build')->willReturn($parser);

        $cache = $this->createMock(ParsedSourceCacheInterface::class);
        $cache->method('get')->willReturn(null);

        $visitorFactory = $this->createMock(MagicStringVisitorFactoryInterface::class);
        $visitor = $this->createMock(MagicLiteralVisitorInterface::class);
        $visitor->method('getFound')->willReturn([]);
        $visitorFactory->method('build')->willReturn($visitor);

        $traverserFactory = $this->createMock(TraverserFactoryInterface::class);
        $traverser = $this->createMock(NodeTraverser::class);
        $traverserFactory->method('build')->willReturn($traverser);

        $detector = new Detector(
            new RoleClassifier(),
            $parserFactory,
            $traverserFactory,
            $visitorFactory,
            $cache,
        );

        $this->assertSame([], $detector->scanSource(new SourceCode('<?php echo 1;')));
    }

    public function testParserErrorIsWrappedWithSafeMessageAndOriginalCause(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );
        try {
            $detector->scanSource(new SourceCode('<?php class Secret { function broken( {'));
            self::fail('Expected a parse failure.');
        } catch (ParseFailureException $parseFailureException) {
            self::assertSame('Source could not be parsed into an AST.', $parseFailureException->getMessage());
            self::assertInstanceOf(ParserError::class, $parseFailureException->getPrevious());
        }
    }

    public function testNonParserFailureFromParserIsNotWrapped(): void
    {
        $failure = new RuntimeException('unexpected');
        $parser = $this->createMock(Parser::class);
        $parser->method('parse')->willThrowException($failure);
        $factory = $this->createMock(ParserFactoryInterface::class);
        $factory->method('build')->willReturn($parser);
        $detector = new Detector(
            new RoleClassifier(),
            $factory,
            $this->createMock(TraverserFactoryInterface::class),
            $this->createMock(MagicStringVisitorFactoryInterface::class),
            new ParsedSourceCache(),
        );
        try {
            $detector->scanSource(new SourceCode('<?php'));
            self::fail('Expected the original failure.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($failure, $runtimeException);
        }
    }

    public function testScanSourceThrowsOnSourceTooLarge(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            $this->createMock(ParserFactoryInterface::class),
            $this->createMock(TraverserFactoryInterface::class),
            $this->createMock(MagicStringVisitorFactoryInterface::class),
            $this->createMock(ParsedSourceCacheInterface::class),
            maxSourceBytes: 10,
        );

        $this->expectException(SourceTooLargeException::class);
        $detector->scanSource(new SourceCode(str_repeat('x', 100)));
    }

    public function testScanSourceFindsLiteralsWithRealParser(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );

        $code = new SourceCode('<?php class C { public function f(): string { return "hello"; } }');
        $literals = $detector->scanSource($code);

        $this->assertCount(1, $literals);
        $this->assertSame('hello', $literals[0]->value);
    }

    public function testScanSourceCachesResult(): void
    {
        $cache = new ParsedSourceCache();
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            $cache,
        );

        $code = new SourceCode('<?php class C { public function f(): string { return "hello"; } }');

        $first = $detector->scanSource($code);
        $second = $detector->scanSource($code);

        $this->assertSame($first, $second);
        $this->assertCount(1, $first);
    }

    public function testScanSourceStreamsLiterals(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );

        $code = new SourceCode('<?php class C { public function f(): string { return "hello"; } }');
        $literals = iterator_to_array($detector->scanSourceStreaming($code));

        $this->assertCount(1, $literals);
        $this->assertSame('hello', $literals[0]->value);
    }

    public function testScanSourceCacheHitReturnsCachedResult(): void
    {
        $cache = new ParsedSourceCache();
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            $cache,
        );

        $code = new SourceCode('<?php class C { public function f(): string { return "hello"; } }');

        // First call populates cache
        $first = $detector->scanSource($code);
        $this->assertCount(1, $first);

        // Second call should hit cache (line 80-82 in Detector.php)
        $second = $detector->scanSource($code);

        $this->assertSame($first, $second);
        // Verify cache was actually used by checking the cache directly
        $this->assertSame($first, $cache->get($code));
    }

    public function testScanSourceStreamingYieldsFromScanSource(): void
    {
        $detector = new Detector(
            new RoleClassifier(),
            NikicParserFactory::create(),
            NikicTraverserFactory::create(),
            MagicStringVisitorFactory::create(),
            new ParsedSourceCache(),
        );

        $code = new SourceCode('<?php class C { public function f(): string { return "hello"; } }');

        // scanSourceStreaming uses yield from scanSource (line 106)
        $literals = [];
        foreach ($detector->scanSourceStreaming($code) as $literal) {
            $literals[] = $literal;
        }

        $this->assertCount(1, $literals);
        $this->assertSame('hello', $literals[0]->value);
    }
}
