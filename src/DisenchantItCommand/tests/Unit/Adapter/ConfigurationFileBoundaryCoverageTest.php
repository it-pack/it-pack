<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileReader;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ConfigurationFileReader::class)]
#[CoversClass(ConfigurationFileSource::class)]
final class ConfigurationFileBoundaryCoverageTest extends TestCase
{
    public function testSourceDiscoversExplicitJson(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'config-');
        self::assertIsString($path);
        $json = $path . '.json';
        rename($path, $json);
        try {
            $resources = iterator_to_array(new ConfigurationFileSource('/tmp', $json)->discover());
            self::assertCount(1, $resources);
            $reader = new ConfigurationFileReader($json);
            self::assertTrue($reader->supports($resources[0]));
            self::assertFalse($reader->supports(new ConfigurationResource('other', Format::JSON)));
            self::assertFalse($reader->supports(new ConfigurationResource('file', Format::ENV)));
        } finally {
            unlink($json);
        }
    }

    #[DataProvider('invalidNames')]
    public function testSourceRejectsUnsafeNames(string $directory, string $name): void
    {
        $this->expectException(RuntimeException::class);
        iterator_to_array(new ConfigurationFileSource($directory, $name)->discover());
    }

    /** @return array<string, array{string, string}> */
    public static function invalidNames(): array
    {
        return [
            'missing directory' => ['/missing-' . bin2hex(random_bytes(8)), 'config.json'],
            'empty' => ['/tmp', ''],
            'stream wrapper' => ['/tmp', 'bad://config.json'],
            'control' => ['/tmp', "bad\n.json"],
            'wrong extension' => ['/tmp', 'config.txt'],
        ];
    }

    public function testReaderRejectsOversizedFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'config-');
        self::assertIsString($path);
        file_put_contents($path, str_repeat('x', 262145));
        try {
            $this->expectException(RuntimeException::class);
            new ConfigurationFileReader($path)->read(new ConfigurationResource('file', Format::JSON));
        } finally {
            unlink($path);
        }
    }
}
