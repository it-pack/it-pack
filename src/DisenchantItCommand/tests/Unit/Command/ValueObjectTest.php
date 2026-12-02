<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Change::class)]
#[CoversClass(Finding::class)]
#[CoversClass(Diagnostic::class)]
#[CoversClass(DiagnosticCode::class)]
final class ValueObjectTest extends TestCase
{
    public function testChangeConstruction(): void
    {
        $change = new Change('src/Example.php', 'rewrite');
        self::assertSame('src/Example.php', $change->path);
        self::assertSame('rewrite', $change->kind);
    }

    public function testFindingConstruction(): void
    {
        $finding = new Finding('src/Example.php', 42, 'array_key');
        self::assertSame('src/Example.php', $finding->path);
        self::assertSame(42, $finding->line);
        self::assertSame('array_key', $finding->role);
    }

    public function testChangeRejectsInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('../secret', 'rewrite');
    }

    public function testChangeRejectsInvalidKind(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('src/file.php', 'bad kind');
    }

    public function testFindingRejectsInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding('../secret');
    }

    public function testFindingRejectsInvalidRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding(role: 'bad role');
    }

    public function testChangeJsonSerialize(): void
    {
        $change = new Change('src/Example.php', 'rewrite');
        self::assertSame(['path' => 'src/Example.php', 'kind' => 'rewrite'], $change->jsonSerialize());
    }

    public function testFindingJsonSerialize(): void
    {
        $finding = new Finding('src/Example.php', 42, 'array_key');
        self::assertSame(['path' => 'src/Example.php', 'line' => 42, 'role' => 'array_key'], $finding->jsonSerialize());
    }

    public function testFindingJsonSerializeWithNulls(): void
    {
        $finding = new Finding();
        self::assertSame(['path' => null, 'line' => null, 'role' => null], $finding->jsonSerialize());
    }

    public function testDiagnosticJsonSerialize(): void
    {
        $diagnostic = new Diagnostic(DiagnosticCode::Internal);
        self::assertSame(['code' => 'DIC_INTERNAL'], $diagnostic->jsonSerialize());
    }

    #[DataProvider('diagnosticCodes')]
    #[CodeceptionDataProvider('diagnosticCodes')]
    public function testDiagnosticHasReadableMessage(DiagnosticCode $code): void
    {
        self::assertNotSame('', $code->message());
        self::assertStringNotContainsString('DIC_', $code->message());
    }

    /** @return iterable<string, array{DiagnosticCode}> */
    public static function diagnosticCodes(): iterable
    {
        foreach (DiagnosticCode::cases() as $code) {
            yield $code->name => [$code];
        }
    }
}
