<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\PhpSyntaxVerifier;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpSyntaxVerifier::class)]
final class PhpSyntaxVerifierTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function candidates(): iterable
    {
        yield 'valid class' => ['<?php class Example { public function value(): string { return "x"; } }', true];
        yield 'valid with strict types' => ["<?php\n\ndeclare(strict_types=1);\n\nfinal class Example {}\n", true];
        yield 'parse error' => ['<?php class Example { public function value( {', false];
        yield 'missing semicolon' => ['<?php $value = 1', false];
    }

    /** @param string $content */
    #[DataProvider('candidates')]
    #[CodeceptionDataProvider('candidates')]
    public function testItLintsContentWithoutExecutingIt(string $content, bool $expected): void
    {
        $verifier = new PhpSyntaxVerifier();

        self::assertSame($expected, $verifier->isSyntaxValid($content));
    }

    public function testItCleansUpItsPrivateArea(): void
    {
        $before = $this->privateAreas();
        new PhpSyntaxVerifier()->isSyntaxValid('<?php class Example {}');

        self::assertSame($before, $this->privateAreas());
    }

    public function testItBoundsCapturedOutput(): void
    {
        $verifier = new PhpSyntaxVerifier(maxOutputBytes: 1);

        self::assertFalse($verifier->isSyntaxValid('<?php class Example { public function value( {'));
    }

    public function testItRejectsAnInvalidConfiguration(): void
    {
        $this->expectException(VerificationException::class);

        new PhpSyntaxVerifier(phpBinary: '');
    }

    public function testItReportsAnUnavailableLinterAsInfrastructureFailure(): void
    {
        $verifier = new PhpSyntaxVerifier(phpBinary: '/nonexistent/php-binary');

        $this->expectException(VerificationException::class);
        $verifier->isSyntaxValid('<?php class Example {}');
    }

    /** @return list<string> */
    private function privateAreas(): array
    {
        $paths = glob(sys_get_temp_dir() . '/disenchant-lint-*');
        $list = is_array($paths) ? $paths : [];

        return array_values(array_map(static fn (string $path): string => basename($path), $list));
    }
}
