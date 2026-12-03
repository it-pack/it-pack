<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Closure;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\SelectedConfigurationFile;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(SelectedConfigurationFile::class)]
final class SelectedConfigurationFileTest extends TestCase
{
    /**
     * @param array<string, mixed> $data
     */
    private function decoder(array $data): ConfigurationJsonDecoderInterface
    {
        /**
         * @param array<string, mixed> $data
         */
        return new class ($data) implements ConfigurationJsonDecoderInterface {
            /** @param array<string, mixed> $data */
            public function __construct(private readonly array $data)
            {
            }

            public function decode(string $json): stdClass
            {
                return (object) $this->data;
            }
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function file(
        string $directory,
        ?string $file = null,
        array $data = [],
        ?Closure $normalize = null,
    ): SelectedConfigurationFile {
        $normalize ??= static fn (array $paths, string $base, bool $includeLeadingSlash, bool $exclude): array
            => $paths;

        return new SelectedConfigurationFile($directory, $file, $this->decoder($data), $normalize);
    }

    public function testDiscoverReturnsFileResource(): void
    {
        $subject = $this->file(sys_get_temp_dir());

        $resources = iterator_to_array($subject->discover());

        self::assertCount(1, $resources);
        self::assertSame('file', $resources[0]->uri());
        self::assertSame(Format::JSON, $resources[0]->format());
    }

    public function testSupportsJsonFormatAndFileUri(): void
    {
        $subject = $this->file(sys_get_temp_dir());

        self::assertTrue($subject->supports(Format::fromString('json')));
        self::assertTrue($subject->supports(new ConfigurationResource('file', Format::JSON)));
        self::assertFalse($subject->supports(Format::fromString('yaml')));
        self::assertFalse($subject->supports(new ConfigurationResource('other', Format::JSON)));
    }

    public function testReadMissingDefaultFileReturnsEmpty(): void
    {
        $directory = sys_get_temp_dir() . '/disenchant-missing-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o700, true);
        $subject = $this->file($directory);

        $result = $subject->read(new ConfigurationResource('file', Format::JSON));

        self::assertSame('', $result);
    }

    public function testReadMissingExplicitFileThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = $this->file(sys_get_temp_dir(), 'nonexistent-' . bin2hex(random_bytes(4)) . '.json');

        $subject->read(new ConfigurationResource('file', Format::JSON));
    }

    public function testReadRejectsNonDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = $this->file(__FILE__);

        $subject->read(new ConfigurationResource('file', Format::JSON));
    }

    public function testReadRejectsInvalidPath(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = $this->file(sys_get_temp_dir(), 'notjson');

        $subject->read(new ConfigurationResource('file', Format::JSON));
    }

    public function testReadRejectsPathOverByteLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = $this->file(sys_get_temp_dir(), str_repeat('a', 4090) . '.json');

        $subject->read(new ConfigurationResource('file', Format::JSON));
    }

    public function testLoadMissingReturnsEmptyDocument(): void
    {
        $directory = sys_get_temp_dir() . '/disenchant-missing-' . bin2hex(random_bytes(4));
        $subject = $this->file($directory);

        $document = $subject->load('');

        self::assertSame([], $document->toArray());
        self::assertSame('file', $document->origin());
    }

    public function testLoadDecodesAndNormalizesPaths(): void
    {
        $normalize = static function (array $paths, string $base, bool $includeLeadingSlash, bool $exclude): array {
            $result = [];
            foreach ($paths as $p) {
                /** @var string $p */
                $result[] = $p . '/normalized';
            }

            return $result;
        };
        $subject = $this->file(
            sys_get_temp_dir(),
            'config.json',
            ['paths' => ['src'], 'exclude' => ['vendor']],
            $normalize,
        );
        $document = $subject->load('{}');

        self::assertSame(['paths' => ['src/normalized'], 'exclude' => ['vendor/normalized']], $document->toArray());
    }

    public function testLoadRejectsNonStringKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $badDecoder = new class () implements ConfigurationJsonDecoderInterface {
            public function decode(string $json): stdClass
            {
                return (object) [0 => 'bad'];
            }
        };
        $subject = new SelectedConfigurationFile(sys_get_temp_dir(), null, $badDecoder, static fn (): array => []);

        $subject->load('{}');
    }

    public function testLoadEmptyFileIsTreatedAsMissing(): void
    {
        $directory = sys_get_temp_dir() . '/disenchant-empty-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o700, true);
        $subject = $this->file($directory);
        $subject->read(new ConfigurationResource('file', Format::JSON));

        $document = $subject->load('');

        self::assertSame([], $document->toArray());
    }

    public function testReadActualJsonFile(): void
    {
        $directory = sys_get_temp_dir() . '/disenchant-read-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o700, true);
        $path = $directory . '/config.json';
        file_put_contents($path, '{"paths":["src"],"exclude":["vendor"]}');
        $subject = $this->file($directory, 'config.json');

        $result = $subject->read(new ConfigurationResource('file', Format::JSON));

        self::assertSame('{"paths":["src"],"exclude":["vendor"]}', $result);
    }

    public function testLoadConvertsStdClassObjectsAndRemovesEmptyArrays(): void
    {
        $subject = $this->file(sys_get_temp_dir(), 'config.json', [
            'paths' => ['src'],
            'promotion' => new stdClass(),
            'output' => [],
            'verification' => ['syntax' => true],
            'semconv' => ['enabled' => false, 'path' => null],
        ]);
        $document = $subject->load('{}');

        self::assertSame(
            ['paths' => ['src'], 'verification' => ['syntax' => true],
                'semconv' => ['enabled' => false, 'path' => null]],
            $document->toArray(),
        );
    }

    public function testNameReturnsSelectedJson(): void
    {
        $subject = $this->file(sys_get_temp_dir());

        self::assertSame('selected-json', $subject->name());
    }
}
