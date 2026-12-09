<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\SemConv;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvCollector;
use ItPack\DisenchantIt\Contract\SemConv\SemConvCollectorInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvStoreInterface;
use ItPack\DisenchantIt\Exception\SemConvCollisionException;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(SemConvCollector::class)]
final class SemConvCollectorTest extends Unit
{
    public function testCollectRendersPlacements(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'FOO',
            value: 'x',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('FOO', $source);
        $this->assertStringContainsString("'x'", $source);
    }

    public function testLowercaseNamesRoundTrip(): void
    {
        $collector = new SemConvCollector(new SemConvConfig(interfaceName: 'SemConv', namespace: 'App'));
        $placement = new ConstantPlacement('C', 'lower_name', 'x', 'string', []);
        $source = $collector->collect([$placement]);

        $this->assertSame($source, $collector->collect([], $source));
    }

    public function testCollisionThrowsException(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement1 = new ConstantPlacement(
            className: 'C',
            constantName: 'FOO',
            value: 'x',
            type: 'string',
            occurrences: [],
        );
        $placement2 = new ConstantPlacement(
            className: 'D',
            constantName: 'FOO',
            value: 'y',
            type: 'string',
            occurrences: [],
        );

        $this->expectException(SemConvCollisionException::class);
        $collector->collect([$placement1, $placement2]);
    }

    public function testCollisionsReportEachNameOnceWithoutSaving(): void
    {
        $store = $this->createMock(SemConvStoreInterface::class);
        $store->method('load')->willReturn(null);
        $store->expects($this->never())->method('save');
        $collector = new SemConvCollector(new SemConvConfig('SemConv', 'App'), $store);

        $this->expectException(SemConvCollisionException::class);
        $this->expectExceptionMessageIsOrContains('FOO, BAR.');
        $collector->collect([
            new ConstantPlacement('C', 'FOO', 'one', 'string', []),
            new ConstantPlacement('C', 'BAR', 'one', 'string', []),
            new ConstantPlacement('D', 'FOO', 'two', 'string', []),
            new ConstantPlacement('E', 'FOO', 'three', 'string', []),
            new ConstantPlacement('D', 'BAR', 'two', 'string', []),
        ]);
    }

    public function testImplementsInterface(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $this->assertInstanceOf(SemConvCollectorInterface::class, new SemConvCollector($config));
    }

    public function testStoreIsOptional(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'BAR',
            value: '1',
            type: 'int',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('BAR', $source);
    }

    public function testStoreLoadAndSaveIntegration(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $existingSource = "<?php\nnamespace App;\ninterface SemConv {\n    public const string FOO = 'x';\n}\n";

        $store = $this->createMock(SemConvStoreInterface::class);
        $store->method('load')->willReturn($existingSource);
        $store->expects($this->once())->method('save')->with($this->stringContains('BAR'));

        $collector = new SemConvCollector($config, $store);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'BAR',
            value: '1',
            type: 'int',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('BAR', $source);
    }

    public function testExistingSourceIsParsed(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $existingSource = "<?php\nnamespace App;\ninterface SemConv {\n"
            . "    public const int MASK = 31;\n"
            . "    public const string NAME = 'foo';\n"
            . "}\n";

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'NEW',
            value: 'value',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement], existingSource: $existingSource);

        $this->assertStringContainsString('MASK', $source);
        $this->assertStringContainsString('NAME', $source);
        $this->assertStringContainsString('NEW', $source);
    }

    public function testNullExistingSourceReturnsEmptyEntries(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'ONLY',
            value: 'only',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('ONLY', $source);
    }

    /** @dataProvider escapedValues */
    public function testGeneratedValuesSurviveMergeAndDetectCollisions(string $value): void
    {
        $collector = new SemConvCollector(new SemConvConfig(interfaceName: 'SemConv', namespace: 'App'));
        $placement = new ConstantPlacement('C', 'VALUE', $value, 'string', []);
        $original = $collector->collect([$placement]);

        $this->assertSame($original, $collector->collect([], $original));
        $this->assertSame($original, $collector->collect([$placement], $original));

        $this->expectException(SemConvCollisionException::class);
        $collector->collect([new ConstantPlacement('C', 'VALUE', $value . 'different', 'string', [])], $original);
    }

    /** @dataProvider invalidRegistries */
    public function testInvalidRegistryNeverSaves(string $source): void
    {
        $store = $this->createMock(SemConvStoreInterface::class);
        $store->method('load')->willReturn($source);
        $store->expects($this->never())->method('save');
        $collector = new SemConvCollector(new SemConvConfig(interfaceName: 'SemConv', namespace: 'App'), $store);

        $this->expectException(RuntimeException::class);
        $collector->collect([]);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRegistries(): iterable
    {
        yield 'empty' => [''];
        yield 'syntax error' => ['<?php namespace App; interface SemConv { public const string A ='];
        yield 'wrong namespace' => ["<?php namespace Other; interface SemConv { public const string A = 'x'; }"];
        yield 'wrong interface' => ["<?php namespace App; interface Other { public const string A = 'x'; }"];
        yield 'extra statement' => ['<?php namespace App; interface SemConv {} function extra() {}'];
        yield 'method' => ['<?php namespace App; interface SemConv { public function foo(); }'];
        yield 'expression' => ['<?php namespace App; interface SemConv { public const int A = 1 + 2; }'];
        yield 'type mismatch' => ["<?php namespace App; interface SemConv { public const int A = '1'; }"];
        yield 'untyped constant' => ["<?php namespace App; interface SemConv { public const A = 'x'; }"];
        yield 'duplicate' => ['<?php namespace App; interface SemConv { '
            . "public const string A = 'x'; public const string A = 'y'; }"];
        yield 'file comment' => ["<?php // owner\nnamespace App; interface SemConv {}"];
        yield 'interface docblock' => ['<?php namespace App; /** custom metadata */ interface SemConv {}'];
        yield 'constant docblock' => ['<?php namespace App; interface SemConv { /** metadata */ '
            . "public const string A = 'x'; }"];
        yield 'inline expression comment' => ['<?php namespace App; interface SemConv { '
            . "public const string A = 'x' /* note */ . 'y'; }"];
        yield 'trailing comment' => ["<?php namespace App; interface SemConv {} // keep\n"];
        yield 'interface attribute' => ['<?php namespace App; #[Custom] interface SemConv {}'];
        yield 'constant attribute' => ['<?php namespace App; interface SemConv { #[Custom] '
            . "public const string A = 'x'; }"];
    }

    public function testFloatPrecisionIsIndependentOfSerializePrecision(): void
    {
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '3');
        try {
            $collector = new SemConvCollector(new SemConvConfig(interfaceName: 'SemConv', namespace: 'App'));
            $placement = new ConstantPlacement(
                'C',
                'VALUE',
                '1.2345678901234567',
                'float',
                [],
            );
            $source = $collector->collect([$placement]);
            $this->assertStringContainsString('1.2345678901234567', $source);
            $this->assertSame($source, $collector->collect([$placement], $source));
            $different = new ConstantPlacement('C', 'VALUE', '1.2345678901234569', 'float', []);
            $this->expectException(SemConvCollisionException::class);
            $collector->collect([$different], $source);
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
    }

    public function testGlobalNamespaceRegistryRoundTrips(): void
    {
        $collector = new SemConvCollector(new SemConvConfig(interfaceName: 'SemConv', namespace: null));
        $source = $collector->collect([new ConstantPlacement('C', 'VALUE', 'x', 'string', [])]);

        $this->assertSame($source, $collector->collect([], $source));
    }

    /** @return iterable<string, array{string}> */
    public static function escapedValues(): iterable
    {
        yield 'backslash n' => ['\\n'];
        yield 'quotes and backslashes' => ["'\\'\\end'"];
        yield 'escaped quote with semicolon' => ["it's; fine"];
        yield 'escaped backslash with newline' => ["a\\b\nc"];
        yield 'semicolon' => ['before;after'];
        yield 'newline' => ["before\nafter"];
        yield 'nul' => ["before\0after"];
    }
}
