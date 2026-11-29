<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(ConfigurationJsonDecoder::class)]
final class ConfigurationJsonDecoderTest extends TestCase
{
    public function testPreservesObjectsAndLists(): void
    {
        $decoded = new ConfigurationJsonDecoder()->decode('{"emptyObject":{},"emptyList":[],"nested":[{"x":1}]}');
        self::assertInstanceOf(stdClass::class, $decoded->emptyObject);
        self::assertSame([], $decoded->emptyList);
        self::assertIsArray($decoded->nested);
        self::assertInstanceOf(stdClass::class, $decoded->nested[0]);
    }

    public function testRejectsEscapedDuplicate(): void
    {
        $this->assertInvalid('{"secret":1,"\u0073ecret":2}');
    }
    public function testRejectsNestedDuplicate(): void
    {
        $this->assertInvalid('{"a":[{"b":1,"b":2}]}');
    }
    public function testRejectsArrayRoot(): void
    {
        $this->assertInvalid('[]');
    }
    public function testRejectsMalformedJson(): void
    {
        $this->assertInvalid('{"secret":');
    }
    public function testRejectsOversizedInput(): void
    {
        $this->assertInvalid(str_repeat(' ', 262145));
    }

    public function testAcceptsExactByteLimit(): void
    {
        self::assertInstanceOf(stdClass::class, new ConfigurationJsonDecoder()->decode('{}' . str_repeat(' ', 262142)));
    }
    public function testRejectsExcessiveDepth(): void
    {
        $this->assertInvalid('{"a":' . str_repeat('[', 32) . '0' . str_repeat(']', 32) . '}');
    }

    public function testAcceptsExactlyThirtyTwoContainers(): void
    {
        $decoded = new ConfigurationJsonDecoder()->decode('{"a":' . str_repeat('[', 31) . '0' . str_repeat(']', 31) . '}');
        self::assertInstanceOf(stdClass::class, $decoded);
    }

    public function testRootObjectIdentityIsPreserved(): void
    {
        self::assertInstanceOf(stdClass::class, new ConfigurationJsonDecoder()->decode('{}'));
        $decoded = new ConfigurationJsonDecoder()->decode('{"0":"value"}');
        self::assertSame('value', $decoded->{'0'});
    }

    private function assertInvalid(string $json): void
    {
        try {
            new ConfigurationJsonDecoder()->decode($json);
            self::fail('Expected invalid configuration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid configuration.', $exception->getMessage());
        }
    }

    public function testSameKeyInDifferentObjectsIsAllowed(): void
    {
        $decoded = new ConfigurationJsonDecoder()->decode('{"a":{"x":1},"b":{"x":2}}');
        self::assertInstanceOf(stdClass::class, $decoded->a);
        self::assertInstanceOf(stdClass::class, $decoded->b);
        self::assertSame(1, $decoded->a->x);
        self::assertSame(2, $decoded->b->x);
    }
}
