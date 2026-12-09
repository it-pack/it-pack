<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use InvalidArgumentException;
use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralSubkind;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(DictionaryNameResolver::class)]
final class DictionaryNameResolverTest extends Unit
{
    private function literal(string $value): StringLiteral
    {
        return new StringLiteral(
            value: $value,
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'f',
            raw: $value,
            subkind: LiteralSubkind::Unknown,
        );
    }

    public function testCreateAndResolveHit(): void
    {
        $resolver = DictionaryNameResolver::create(['admin' => 'ADMIN']);

        $this->assertSame('ADMIN', $resolver->resolve($this->literal('admin')));
    }

    public function testResolveMissReturnsNull(): void
    {
        $resolver = DictionaryNameResolver::create(['admin' => 'ADMIN']);

        $this->assertNull($resolver->resolve($this->literal('other')));
    }

    public function testInlineDictionaryRejectsNonStringValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DictionaryNameResolver::create(['admin' => null]);
    }

    public function testFromFileHappyPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dict');
        file_put_contents($path, (string) json_encode(['admin' => 'ADMIN', 'guest' => 'GUEST']));

        try {
            $resolver = DictionaryNameResolver::fromFile($path);
            $this->assertSame('ADMIN', $resolver->resolve($this->literal('admin')));
            $this->assertSame('GUEST', $resolver->resolve($this->literal('guest')));
        } finally {
            unlink($path);
        }
    }

    public function testFromFileMissingThrows(): void
    {
        $this->expectException(RuntimeException::class);
        DictionaryNameResolver::fromFile('/path/that/does/not/exist.json');
    }

    public function testFromFileReadFailureThrows(): void
    {
        $scheme = 'dictionaryfailread';
        self::assertTrue(stream_wrapper_register($scheme, DictionaryFailReadStreamWrapper::class));
        $path = $scheme . '://dictionary.json';
        set_error_handler(static fn (int $errno, string $errstr): bool => true);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains("Naming dictionary could not be read: {$path}");
            DictionaryNameResolver::fromFile($path);
        } finally {
            restore_error_handler();
            stream_wrapper_unregister($scheme);
        }
    }

    public function testFromFileRejectsMalformedJson(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dict');
        file_put_contents($path, '{invalid');
        try {
            $this->expectException(JsonException::class);
            DictionaryNameResolver::fromFile($path);
        } finally {
            unlink($path);
        }
    }

    public function testFromFileRejectsNonObjectJson(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dict');
        file_put_contents($path, '"just a string"');

        try {
            $this->expectException(RuntimeException::class);
            DictionaryNameResolver::fromFile($path);
        } finally {
            unlink($path);
        }
    }

    public function testFromFileRejectsArray(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dict');
        file_put_contents($path, '[1, 2, 3]');

        try {
            $this->expectException(RuntimeException::class);
            DictionaryNameResolver::fromFile($path);
        } finally {
            unlink($path);
        }
    }

    public function testFromFileRejectsNonStringEntries(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dict');
        file_put_contents($path, (string) json_encode(['admin' => 'ADMIN', 'num' => 5]));

        try {
            $this->expectException(RuntimeException::class);
            DictionaryNameResolver::fromFile($path);
        } finally {
            unlink($path);
        }
    }
}

final class DictionaryFailReadStreamWrapper
{
    public function url_stat(): array
    {
        return ['mode' => 0o100000];
    }

    public function stream_open(): bool
    {
        return false;
    }
}
