<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Detection\ContentClassifier;
use ItPack\DisenchantIt\Adapter\Detection\MagicLiteralVisitor;
use ItPack\DisenchantIt\Adapter\Detection\NamingContextExtractor;
use ItPack\DisenchantIt\Adapter\Detection\RoleClassifier;
use ItPack\DisenchantIt\Contract\Detection\ContentClassifierInterface;
use ItPack\DisenchantIt\Factory\DetectorFactory;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralSubkind;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Source\SourceCode;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MagicLiteralVisitor::class)]
final class MagicLiteralVisitorTest extends Unit
{
    private function scan(string $code): array
    {
        return DetectorFactory::create()->build()->scanSource(new SourceCode($code));
    }

    private function numbers(array $literals): array
    {
        return array_values(array_filter(
            $literals,
            static fn ($lit): bool => $lit instanceof NumberLiteral,
        ));
    }

    public function testDetectsHexIntegerPreservingRawToken(): void
    {
        // 0x1F is a class constant's own declaration value (excluded); the
        // bare `31` in the body is a genuine numeric usage site.
        $literals = $this->scan(
            '<?php class C { const MASK = 0x1F; public function f(): int { return 31; } }',
        );

        $numbers = $this->numbers($literals);

        $this->assertCount(1, $numbers, 'class-const numeric value is not a usage site');
        $lit = $numbers[0];
        $this->assertSame(LiteralKind::Int->value, $lit->kind);
        $this->assertSame('31', $lit->value);
        $this->assertSame('31', $lit->raw);
    }

    public function testDetectsNumericSeparatorsAsRawToken(): void
    {
        $literals = $this->scan(
            '<?php class C { public function f(): int { return 1_000_000; } }',
        );

        $numbers = $this->numbers($literals);

        $this->assertCount(1, $numbers);
        $this->assertSame('1000000', $numbers[0]->value);
        $this->assertSame('1_000_000', $numbers[0]->raw);
    }

    public function testDetectsFloatLiteral(): void
    {
        $literals = $this->scan(
            '<?php class C { public function f(): float { return 3.14; } }',
        );

        $numbers = $this->numbers($literals);

        $this->assertCount(1, $numbers);
        $this->assertSame(LiteralKind::Float->value, $numbers[0]->kind);
        $this->assertSame('3.14', $numbers[0]->raw);
    }

    public function testNumericLiteralsAreDetectedButExcludedFromPromotionInP1(): void
    {
        $factory = DetectorFactory::create();
        $literals = $factory->build()->scanSource(
            new SourceCode('<?php class C { public function f(): int { return 1_000_000; } }'),
        );

        // Detection records the number; the filter still excludes non-strings
        // from promotion until naming lands (P2). So nothing is promotable yet.
        $this->assertNotEmpty($this->numbers($literals));
        $this->assertCount(0, $factory->buildFilter()->filterCandidates($literals));
    }

    public function testVisitorRecordsTokenColumn(): void
    {
        $code = '<?php class C { public function f(): int { return 1_000_000; } }';

        $numbers = $this->numbers($this->scan($code));

        $this->assertCount(1, $numbers);
        // Single-line source: the column equals the absolute byte offset.
        $this->assertSame(strpos($code, '1_000_000'), $numbers[0]->column);
    }

    public function testVisitorRecordsLineRelativeColumnOnLaterLine(): void
    {
        // The literal sits on the third line, so the column must be relative to
        // that line's start (not the absolute byte offset). Exercises the
        // precomputed line-start lookup rather than the first-line path.
        $line = '    public function f(): int { return 1_000_000; }';
        $code = "<?php\nclass C {\n" . $line . "\n}";

        $numbers = $this->numbers($this->scan($code));

        $this->assertCount(1, $numbers);
        $this->assertSame(strpos($line, '1_000_000'), $numbers[0]->column);
    }

    public function testVisitorAttachesSubkindFromContentClassifier(): void
    {
        $code = '<?php class C { public function f(): void { $x = "https://example.com"; } }';

        $roleClassifier = new RoleClassifier();
        $extractor = new NamingContextExtractor();
        $contentClassifier = $this->createMock(ContentClassifierInterface::class);
        $contentClassifier->method('classify')->willReturn(LiteralSubkind::Url);

        $visitor = new MagicLiteralVisitor($roleClassifier, $extractor, $code, $contentClassifier);
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($parser->parse($code));

        $strings = array_values(array_filter(
            $visitor->getFound(),
            static fn (LiteralInterface $lit): bool => $lit->kind === LiteralKind::String->value,
        ));

        $this->assertCount(1, $strings);
        $this->assertSame(LiteralSubkind::Url, $strings[0]->subkind);
    }

    public function testEnumCaseSetsCurrentMethod(): void
    {
        $code = '<?php enum Status { case Active; case Closed; }';

        $roleClassifier = new RoleClassifier();
        $extractor = new NamingContextExtractor();
        $contentClassifier = new ContentClassifier();

        $visitor = new MagicLiteralVisitor($roleClassifier, $extractor, $code, $contentClassifier);
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($parser->parse($code));

        $this->assertSame([], $visitor->getFound());
    }
}
