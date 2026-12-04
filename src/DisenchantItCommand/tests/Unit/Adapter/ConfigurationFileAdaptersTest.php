<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileLoader;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileReader;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileSource;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ValueError;

#[CoversClass(ConfigurationFileSource::class)]
#[CoversClass(ConfigurationFileReader::class)]
#[CoversClass(ConfigurationFileLoader::class)]
#[CoversClass(ConfigurationJsonDecoder::class)]
final class ConfigurationFileAdaptersTest extends TestCase
{
    public function testMissingDefaultHasNoResource(): void
    {
        $directory = sys_get_temp_dir() . '/config-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            self::assertSame([], iterator_to_array(new ConfigurationFileSource($directory, null)->discover()));
        } finally {
            rmdir($directory);
        }
    }

    public function testMissingExplicitFileFails(): void
    {
        $this->expectException(RuntimeException::class);
        $source = new ConfigurationFileSource(sys_get_temp_dir(), uniqid('missing-', true) . '.json');
        iterator_to_array($source->discover());
    }

    public function testEmptyFileIsReadAndRejectedAsInvalidJson(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'config-');
        self::assertIsString($path);
        try {
            $raw = new ConfigurationFileReader($path)->read(new ConfigurationResource('file', Format::JSON));
            self::assertSame('', $raw);
            $this->expectException(ValueError::class);
            new ConfigurationJsonDecoder(new Validator())->decode($raw);
        } finally {
            unlink($path);
        }
    }

    public function testLoaderNormalizesFilePaths(): void
    {
        $loader = new ConfigurationFileLoader(
            new ConfigurationJsonDecoder(new Validator()),
            '/project/config',
            static function (mixed $paths, string $base, bool $absolute, bool $exclusion): array {
                if (!is_array($paths) || !isset($paths[0]) || !is_string($paths[0])) {
                    throw new RuntimeException('Invalid paths.');
                }

                return [$base . '/' . $paths[0]];
            },
        );
        self::assertSame(
            ['version' => 1, 'paths' => ['/project/config/src']],
            $loader->load('{"version":1,"paths":["src"],"output":{}}')->toArray(),
        );
    }

    public function testReaderRejectsSymlink(): void
    {
        $path = sys_get_temp_dir() . '/config-link-' . bin2hex(random_bytes(8));
        symlink(__FILE__, $path);
        try {
            $this->expectException(RuntimeException::class);
            new ConfigurationFileReader($path)->read(new ConfigurationResource('file', Format::JSON));
        } finally {
            unlink($path);
        }
    }
}
