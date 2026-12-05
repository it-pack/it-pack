<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\UseCase\SourceConfigurationValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SourceConfigurationValidator::class)]
final class SourceConfigurationValidatorTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array{format: string, fqcn: bool, minimum: int, extra: bool, scope: array<string, mixed>}}> */
    public static function validConfigurations(): iterable
    {
        yield 'defaults' => [
            self::values(),
            ['format' => 'text', 'fqcn' => false, 'minimum' => 1, 'extra' => false, 'scope' => []],
        ];
        yield 'json format' => [self::values(output: ['format' => 'json', 'includeSourceDetails' => false]), [
            'format' => 'json', 'fqcn' => false, 'minimum' => 1, 'extra' => false, 'scope' => [],
        ]];
        yield 'fqcn enabled' => [
            self::values(promotion: ['fqcn' => true]),
            ['format' => 'text', 'fqcn' => true, 'minimum' => 1, 'extra' => false, 'scope' => []],
        ];
        yield 'promotion switches disabled' => [
            self::values(promotion: ['fqcn' => false, 'flagSets' => false, 'backedEnums' => false]),
            ['format' => 'text', 'fqcn' => false, 'minimum' => 1, 'extra' => false, 'scope' => []],
        ];
        yield 'semconv enabled with path' => [
            self::values(semconv: ['enabled' => true, 'path' => '/project/registry.php']),
            ['format' => 'text', 'fqcn' => false, 'minimum' => 1, 'extra' => false, 'scope' => []],
        ];
        yield 'syntax verification enabled' => [self::values(verification: ['syntax' => true]), [
            'format' => 'text', 'fqcn' => false, 'minimum' => 1, 'extra' => true, 'scope' => [],
        ]];
        yield 'higher threshold' => [
            self::values(minOccurrences: 5),
            ['format' => 'text', 'fqcn' => false, 'minimum' => 5, 'extra' => false, 'scope' => []],
        ];
    }

    /** @param array<string, mixed> $values
     *  @param array{format: string, fqcn: bool, minimum: int, extra: bool, scope: array<string, mixed>} $expected
     */
    #[DataProvider('validConfigurations')]
    #[CodeceptionDataProvider('validConfigurations')]
    public function testItAcceptsSupportedConfigurations(array $values, array $expected): void
    {
        self::assertSame($expected, new SourceConfigurationValidator()->validate($values));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'invalid format' => [self::values(output: ['format' => 'xml', 'includeSourceDetails' => false])];
        yield 'output not array' => [self::values(output: 'text')];
        yield 'promotion not array' => [self::values(promotion: true)];
        yield 'fqcn not bool' => [self::values(promotion: ['fqcn' => 'yes'])];
        yield 'flag sets not bool' => [self::values(promotion: ['fqcn' => false, 'flagSets' => 'false'])];
        yield 'flag sets null' => [self::values(promotion: ['fqcn' => false, 'flagSets' => null])];
        yield 'backed enums not bool' => [self::values(promotion: ['fqcn' => false, 'backedEnums' => 0])];
        yield 'backed enums null' => [self::values(promotion: ['fqcn' => false, 'backedEnums' => null])];
        yield 'source details enabled' => [self::values(output: ['format' => 'text', 'includeSourceDetails' => true])];
        yield 'missing minimum' => [self::values(minOccurrences: null)];
        yield 'zero minimum' => [self::values(minOccurrences: 0)];
        yield 'verification not array' => [self::values(verification: false)];
        yield 'semconv not array' => [self::values(semconv: false)];
        yield 'semconv enabled' => [self::values(semconv: ['enabled' => true, 'path' => null])];
        yield 'semconv enabled non-string path' => [self::values(semconv: ['enabled' => true, 'path' => 1])];
        yield 'semconv enabled not bool' => [self::values(semconv: ['enabled' => 'true', 'path' => 'registry.php'])];
        yield 'syntax not bool' => [self::values(verification: ['syntax' => 'true'])];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('invalidConfigurations')]
    #[CodeceptionDataProvider('invalidConfigurations')]
    public function testItRejectsUnsupportedConfigurations(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SourceConfigurationValidator()->validate($values);
    }

    /** @return array<string, mixed> */
    private static function values(
        mixed $output = null,
        mixed $promotion = null,
        mixed $verification = null,
        mixed $semconv = null,
        ?int $minOccurrences = 1,
    ): array {
        return [
            'output' => $output ?? ['format' => 'text', 'includeSourceDetails' => false],
            'promotion' => $promotion ?? ['fqcn' => false],
            'verification' => $verification ?? ['syntax' => false],
            'semconv' => $semconv ?? ['enabled' => false, 'path' => null],
            'minOccurrences' => $minOccurrences,
        ];
    }
}
