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

    public function testItCleansUpPrivateAreaAfterInvalidSyntax(): void
    {
        $before = $this->privateAreas();
        new PhpSyntaxVerifier()->isSyntaxValid('<?php class Example { public function value( {');

        self::assertSame($before, $this->privateAreas());
    }

    public function testItDoesNotExecuteStagedSource(): void
    {
        $marker = sys_get_temp_dir() . '/disenchant-marker-' . bin2hex(random_bytes(8));
        $content = '<?php file_put_contents(' . var_export($marker, true) . ', "executed");';
        try {
            self::assertFileDoesNotExist($marker);
            new PhpSyntaxVerifier()->isSyntaxValid($content);
            self::assertFileDoesNotExist($marker);
        } finally {
            @unlink($marker);
        }
    }

    public function testItTimesOutOnLongRunningLinter(): void
    {
        $script = sys_get_temp_dir() . '/disenchant-sleep-' . bin2hex(random_bytes(8));
        file_put_contents($script, "#!/bin/sh\nexec sleep 30\n");
        chmod($script, 0o700);
        try {
            $verifier = new PhpSyntaxVerifier(phpBinary: $script, timeoutSeconds: 1);
            $this->expectException(VerificationException::class);
            $this->expectExceptionMessage('The syntax linter timed out.');
            $verifier->isSyntaxValid('<?php class Example {}');
        } finally {
            @unlink($script);
        }
    }

    public function testItDoesNotLeakPathsOrSourceInExceptions(): void
    {
        $verifier = new PhpSyntaxVerifier(phpBinary: '/nonexistent/php-binary');
        try {
            $verifier->isSyntaxValid('<?php $source = "secret-payload";');
            self::fail('Expected infrastructure failure.');
        } catch (VerificationException $exception) {
            $message = $exception->getMessage();
            self::assertStringNotContainsString('/nonexistent/php-binary', $message);
            self::assertStringNotContainsString('secret-payload', $message);
            self::assertStringNotContainsString(sys_get_temp_dir(), $message);
        }
    }

    public function testItDiscardsOutputWithoutBuffering(): void
    {
        $verifier = new PhpSyntaxVerifier(maxOutputBytes: 1);
        $methods = '';
        for ($i = 0; $i < 1000; ++$i) {
            $methods .= ' public function v' . $i . '() { return 1; }';
        }
        $largeContent = '<?php class Example {' . $methods . '}';
        self::assertTrue($verifier->isSyntaxValid($largeContent));
    }

    /** @return list<string> */
    private function privateAreas(): array
    {
        $paths = glob(sys_get_temp_dir() . '/disenchant-lint-*');
        $list = is_array($paths) ? $paths : [];

        return array_values(array_map(basename(...), $list));
    }
}
