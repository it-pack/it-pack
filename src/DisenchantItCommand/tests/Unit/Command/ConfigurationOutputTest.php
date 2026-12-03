<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationOutput::class)]
final class ConfigurationOutputTest extends TestCase
{
    #[DataProvider('formats')]
    public function testFormatAndOrigin(?string $override, string $format, string $origin): void
    {
        $input = ['values' => ['output' => ['format' => 'text']], 'origins' => ['output.format' => 'file']];
        [$resolved, $actual] = new ConfigurationOutput()->apply($input, $override);

        self::assertSame($format, $actual);
        self::assertIsArray($resolved['values']['output']);
        self::assertSame($format, $resolved['values']['output']['format']);
        self::assertSame($origin, $resolved['origins']['output.format']);
    }

    /** @return iterable<string, array{?string, string, string}> */
    public static function formats(): iterable
    {
        yield 'configured' => [null, 'text', 'file'];
        yield 'override' => ['json', 'json', 'cli'];
    }

    public function testOverrideDoesNotBypassInvalidOutputShape(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ConfigurationOutput()->apply(['values' => ['output' => 'invalid'], 'origins' => []], 'json');
    }

    public function testRejectsInvalidFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ConfigurationOutput()->apply(['values' => ['output' => ['format' => 'bogus']], 'origins' => []], null);
    }
}
