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
use ItPack\DisenchantIt\Exception\SourceTooLargeException;
use ItPack\DisenchantIt\Factory\MagicStringVisitorFactory;
use ItPack\DisenchantIt\Factory\NikicParserFactory;
use ItPack\DisenchantIt\Factory\NikicTraverserFactory;
use ItPack\DisenchantIt\ValueObject\Source\SourceCode;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Detector::class)]
final class DetectorTest extends Unit
{
    public function testScanSourceReturnsEmptyOnParseFailure(): void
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
}
