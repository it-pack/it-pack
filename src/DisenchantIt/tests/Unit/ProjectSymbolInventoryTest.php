<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Closure;
use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Inventory\ProjectSymbolInventory;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(ProjectSymbolInventory::class)]
final class ProjectSymbolInventoryTest extends Unit
{
    public function testResolvesNamesAcrossSourcesWithoutExecutingThem(): void
    {
        $inventory = new ProjectSymbolInventory();
        $inventory->validate([
            'base.php' => '<?php namespace Lib; throw new \Exception(); class Base { const BASE = 1; }'
                . ' trait Shared { const SHARED = 2; } interface Contract { const KEY = 3; }',
            'child.php' => '<?php namespace App; use Lib\Base as ParentClass; use Lib\Shared;'
                . ' class Child extends ParentClass implements \Lib\Contract { use Shared; const OWN = 4; }',
        ]);
        self::assertTrue(true);
    }

    public function testResolvesNamespaceRelativeParentAndTrait(): void
    {
        new ProjectSymbolInventory()->validate([
            'base.php' => '<?php namespace App\Lib; class Base {} trait Shared {}',
            'child.php' => '<?php namespace App; class Child extends Lib\Base { use Lib\Shared; }',
        ]);
        self::assertTrue(true);
    }

    public function testAcceptsAttributesAndInterpolatedStrings(): void
    {
        new ProjectSymbolInventory()->validate([
            'a' => '<?php #[Example([1])] class ExampleType { function value($x) { return "{$x}"; } }',
        ]);
        self::assertTrue(true);
    }

    public function testAcceptsDiamondInterfaceInheritance(): void
    {
        new ProjectSymbolInventory()->validate(['a' => '<?php interface Root { const KEY = 1; }'
            . ' interface Left extends Root {} interface Right extends Root {}'
            . ' class Implementation implements Left, Right {}']);
        self::assertTrue(true);
    }

    public function testAcceptsParentConstantOverride(): void
    {
        new ProjectSymbolInventory()->validate([
            'a' => '<?php class ParentType { const KEY = 1; }',
            'b' => '<?php class Child extends ParentType { const KEY = 2; }',
        ]);
        self::assertTrue(true);
    }

    public function testChangeValidationAcceptsExistingOverridesWithoutExecutingSources(): void
    {
        $original = [
            'a' => '<?php throw new \Exception(); class ParentType { const KEY = 1; }',
            'b' => '<?php class Child extends ParentType { const KEY = 2; }',
        ];
        $proposed = $original;
        $proposed['a'] = '<?php throw new \Exception(); class ParentType { const KEY = 1; const OTHER = 3; }';

        new ProjectSymbolInventory()->validateChanges($original, $proposed);
        self::assertTrue(true);
    }

    public function testChangeValidationRejectsNewAncestorCollision(): void
    {
        $original = [
            'a' => '<?php class ParentType {} class Middle extends ParentType {}',
            'b' => '<?php class Child extends Middle { private const KEY = 2; }',
        ];
        $proposed = $original;
        $proposed['a'] = '<?php class ParentType { private const KEY = 1; } class Middle extends ParentType {}';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('New inherited constant collision');
        new ProjectSymbolInventory()->validateChanges($original, $proposed);
    }

    /** @dataProvider inheritanceSourceOrders */
    public function testChangeValidationRejectsCollisionRegardlessOfSourceOrder(array $original): void
    {
        $proposed = $original;
        $proposed['parent'] = '<?php class ParentType { private const KEY = 1; }';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('New inherited constant collision');
        new ProjectSymbolInventory()->validateChanges($original, $proposed);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function inheritanceSourceOrders(): iterable
    {
        $parent = '<?php class ParentType {}';
        $middle = '<?php class Middle extends ParentType {}';
        $child = '<?php class Child extends Middle { private const KEY = 2; }';
        yield 'parent first' => [['parent' => $parent, 'middle' => $middle, 'child' => $child]];
        yield 'child first' => [['child' => $child, 'middle' => $middle, 'parent' => $parent]];
        yield 'middle first' => [['middle' => $middle, 'parent' => $parent, 'child' => $child]];
    }

    public function testChangeValidationDoesNotTreatSiblingConstantsAsInherited(): void
    {
        $original = [
            'first' => '<?php class FirstChild extends ParentType { private const KEY = 1; }',
            'second' => '<?php class SecondChild extends ParentType {}',
            'parent' => '<?php class ParentType {}',
        ];
        $proposed = $original;
        $proposed['second'] = '<?php class SecondChild extends ParentType { private const KEY = 2; }';

        new ProjectSymbolInventory()->validateChanges($original, $proposed);
        self::assertTrue(true);
    }

    public function testChangeValidationTracksMultiConstantDeclarations(): void
    {
        $members = [];
        for ($i = 0; $i < 128; $i++) {
            $members[] = 'KEY_' . $i . ' = ' . $i;
        }
        $prefix = '<?php class ParentType { public const ';
        $suffix = '; } class Child extends ParentType { public const KEY_127 = 200; }';
        $original = $prefix . implode(', ', $members) . $suffix;
        new ProjectSymbolInventory()->validateChanges(['a' => $original], ['a' => $original]);

        $members[127] = 'KEY_127 = 128';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('inherited constant collision');
        new ProjectSymbolInventory()->validateChanges(
            ['a' => $original],
            ['a' => $prefix . implode(', ', $members) . $suffix],
        );
    }

    /** @dataProvider changedOverrideProjects */
    public function testChangeValidationRejectsChangedOverride(string $proposed): void
    {
        $original = '<?php class A { public const KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle { public const KEY = 2; }';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('inherited constant collision');
        new ProjectSymbolInventory()->validateChanges(['a' => $original], ['a' => $proposed]);
    }

    /** @return iterable<string, array{string}> */
    public static function changedOverrideProjects(): iterable
    {
        yield 'final parent constant' => ['<?php class A { final public const KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle { public const KEY = 2; }'];
        yield 'child visibility' => ['<?php class A { public const KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle { protected const KEY = 2; }'];
        yield 'parent type' => ['<?php class A { public const int KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle { public const KEY = 2; }'];
        yield 'child value' => ['<?php class A { public const KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle { public const KEY = 3; }'];
        yield 'removed declaration' => ['<?php class A { public const KEY = 1; }'
            . ' class Middle extends A {} class B extends Middle {}'];
        yield 'changed inheritance path' => ['<?php class A { public const KEY = 1; }'
            . ' class Middle extends A {} class B extends A { public const KEY = 2; }'];
    }

    public function testRejectsTraitConstantOverride(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('constant collision');
        new ProjectSymbolInventory()->validate([
            'a' => '<?php trait Shared { const KEY = 1; } class Child { use Shared; const KEY = 2; }',
        ]);
    }

    /**
     * @dataProvider unsafeProjects
     * @param array<string, string> $sources
     */
    public function testRejectsUnsafeProjects(array $sources, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains($message);
        new ProjectSymbolInventory()->validate($sources);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function unsafeProjects(): iterable
    {
        yield 'duplicate types are case insensitive' => [
            ['a' => '<?php namespace N; class Foo {}', 'b' => '<?php namespace N; enum FOO {}'],
            'Duplicate type',
        ];
        yield 'ambiguous short names' => [
            ['a' => '<?php namespace One; class Example {}', 'b' => '<?php namespace Two; class Example {}'],
            'Ambiguous short type name',
        ];
        yield 'dynamic class alias' => [
            ['a' => "<?php class_alias('One', 'Two');"], 'Dynamic class alias',
        ];
        yield 'indirect class alias' => [
            ['a' => "<?php call_user_func('class_alias', 'One', 'Two');"], 'Dynamic class alias',
        ];
        yield 'variable function call' => [
            ['a' => '<?php $function = $_GET["function"]; $function("One", "Two");'], 'Dynamic class alias',
        ];
        yield 'computed callable closure' => [[
            'a' => '<?php class Original {} enum Status {} '
                . (Closure::class . '::fromCallable("class_" . "alias")->__invoke(Original::class, "Status");'),
        ], 'Dynamic callable'];
        yield 'dynamic method' => [['a' => '<?php $object->{$method}();'], 'Dynamic callable'];
        yield 'reflective invocation' => [['a' => '<?php $function->invokeArgs([]);'], 'Dynamic callable'];
        yield 'conditional declaration' => [
            ['a' => '<?php if ($enabled) { class ParentType {} } class Child extends ParentType {}'],
            'Conditional or nested type',
        ];
        yield 'function scoped declaration' => [
            ['a' => '<?php function loadType() { class ParentType {} }'], 'Conditional or nested type',
        ];
        yield 'missing parent' => [['a' => '<?php class Child extends Missing {}'], 'Unresolved'];
        yield 'missing interface' => [['a' => '<?php class Child implements Missing {}'], 'Unresolved'];
        yield 'missing trait' => [['a' => '<?php class Child { use Missing; }'], 'Unresolved'];
        yield 'wrong relationship kind' => [
            ['a' => '<?php trait ParentType {} class Child extends ParentType {}'], 'Invalid project type',
        ];
        yield 'cycle' => [['a' => '<?php class A extends B {} class B extends A {}'], 'cyclic'];
        yield 'interface cycle' => [['a' => '<?php interface A extends B {} interface B extends A {}'], 'cyclic'];
        yield 'diamond distinct collision' => [[
            'a' => '<?php interface Root {} interface Left extends Root { const KEY = 1; }'
                . ' interface Right extends Root { const KEY = 2; } class Child implements Left, Right {}',
        ], 'constant collision'];
        yield 'diamond override collision' => [[
            'a' => '<?php interface Root { const KEY = 1; } interface Left extends Root { const KEY = 2; }'
                . ' interface Right extends Root {} class Child implements Left, Right {}',
        ], 'constant collision'];
        yield 'anonymous' => [['a' => '<?php $x = new class {};'], 'Anonymous'];
    }

    public function testRejectsFileLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('file limit');

        new ProjectSymbolInventory()->validate(array_fill_keys(range(0, 10000), '<?php'));
    }

    public function testRejectsOversizedSourceBeforeParsing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('per-file byte limit');
        new ProjectSymbolInventory()->validate(['a' => '<?php ' . str_repeat(' ', 1000000)]);
    }

    public function testRejectsExcessiveNestingBeforeParsing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('nesting limit');
        new ProjectSymbolInventory()->validate(['a' => '<?php ' . str_repeat('(', 257)]);
    }

    public function testRejectsExcessiveTokensBeforeParsing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('token limit');
        new ProjectSymbolInventory()->validate(['a' => '<?php ' . str_repeat('$a;', 50001)]);
    }

    public function testRejectsNestingWithAttributes(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('nesting limit');
        // Attributes with deep nesting
        new ProjectSymbolInventory()->validate(['a' => '<?php ' . str_repeat('#[', 257) . str_repeat(']', 257)]);
    }

    public function testRejectsDynamicClassAliasInString(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Dynamic class alias or call in project inventory: class_alias');
        new ProjectSymbolInventory()->validate(['a' => '<?php class_alias("One", "Two");']);
    }

    public function testAcceptsHarmlessClassAliasString(): void
    {
        // A string literal containing "class_alias" that is not a dynamic call should be accepted
        new ProjectSymbolInventory()->validate(['a' => '<?php $x = "class_alias";']);
        self::assertTrue(true);
    }

    public function testRejectsDynamicMethodName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Dynamic callable in project inventory: dynamic method name');
        new ProjectSymbolInventory()->validate(['a' => '<?php class C { function test() { $obj->{$method}(); } }']);
    }

    public function testRejectsClosureFromCallable(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Closure::fromCallable');
        new ProjectSymbolInventory()->validate(['a' => '<?php Closure::fromCallable("foo");']);
    }

    public function testRejectsReflectionFunctionFromCallable(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('ReflectionFunction::fromCallable');
        new ProjectSymbolInventory()->validate(['a' => '<?php ReflectionFunction::fromCallable("foo");']);
    }

    public function testAcceptsEnum(): void
    {
        new ProjectSymbolInventory()->validate(['a' => '<?php enum Status { case Active; case Inactive; }']);
        self::assertTrue(true);
    }

    public function testRejectsSymbolLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('symbol limit');
        // Create multiple files with many classes to exceed symbol limit (MAX_SYMBOLS = 100000)
        // Stay under MAX_FILES (10000) and MAX_FILE_BYTES (1000000)
        $classes = [];
        for ($i = 0; $i < 5000; $i++) {
            $code = '<?php ';
            for ($j = 0; $j < 25; $j++) {
                $code .= "class Class{$i}_{$j} {} ";
            }
            $classes["file$i"] = $code;
        }
        new ProjectSymbolInventory()->validate($classes);
    }

    public function testRejectsDuplicateEnumMember(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Duplicate enum member');
        new ProjectSymbolInventory()->validate(['a' => '<?php enum E { case A; case A; }']);
    }

    public function testRejectsByteLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Project inventory byte limit exceeded.');
        // Create 51 sources each ~981KB (individually below MAX_FILE_BYTES=1MB) to exceed MAX_BYTES=50MB
        $sources = [];
        $content = '<?php ' . str_repeat(' ', 981000);
        for ($i = 0; $i < 51; $i++) {
            $sources["file{$i}.php"] = $content;
        }
        new ProjectSymbolInventory()->validate($sources);
    }

    public function testRejectsInvalidRelationshipStructure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Unresolved project type relationship');
        new ProjectSymbolInventory()->validate([
            'a' => '<?php class A {}',
            'b' => '<?php class B extends NonExistent {}',
        ]);
    }

    public function testRejectsKindMismatchInRelationship(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Invalid project type relationship');
        // Class extending interface (kind mismatch)
        new ProjectSymbolInventory()->validate(['a' => '<?php interface I {} class C extends I {}']);
    }
}
