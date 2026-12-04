<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Exception;
use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Core\ConfigurationGraph;
use ItPack\ConfigureIt\Core\ConfigurationNode;
use ItPack\ConfigureIt\ValueObject\ValidationResult;
use ItPack\DisenchantItCommand\Adapter\SafeConfigurationSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SafeConfigurationSchema::class)]
final class SafeConfigurationSchemaTest extends TestCase
{
    public function testValidGraphReturnsSuccessfulResult(): void
    {
        $inner = $this->createMock(ConfigurationSchemaInterface::class);
        $inner->expects($this->once())->method('validate')->willReturn(new ValidationResult(true));
        $schema = new SafeConfigurationSchema($inner);
        $graph = new ConfigurationGraph([new ConfigurationNode('key', 'value', 'source', 0, [])]);

        $result = $schema->validate($graph);

        self::assertTrue($result->valid());
    }

    public function testInvalidGraphThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $inner = $this->createMock(ConfigurationSchemaInterface::class);
        $inner->expects($this->once())->method('validate')->willReturn(new ValidationResult(false));
        $schema = new SafeConfigurationSchema($inner);
        $graph = new ConfigurationGraph([new ConfigurationNode('key', 'value', 'source', 0, [])]);

        $schema->validate($graph);
    }

    public function testThrowingInnerThrowsGenericException(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Configuration validation failed.');
        $inner = $this->createMock(ConfigurationSchemaInterface::class);
        $inner->expects($this->once())->method('validate')->willThrowException(new RuntimeException('inner failure'));
        $schema = new SafeConfigurationSchema($inner);
        $graph = new ConfigurationGraph([new ConfigurationNode('key', 'value', 'source', 0, [])]);

        $schema->validate($graph);
    }

    public function testNameReturnsCommandSchema(): void
    {
        $inner = $this->createMock(ConfigurationSchemaInterface::class);
        $schema = new SafeConfigurationSchema($inner);

        self::assertSame('command-schema', $schema->name());
    }

    /**
     * @return iterable<string, array{valid: bool}>
     */
    public static function validCases(): iterable
    {
        yield 'valid' => ['valid' => true];
        yield 'invalid' => ['valid' => false];
    }
}
