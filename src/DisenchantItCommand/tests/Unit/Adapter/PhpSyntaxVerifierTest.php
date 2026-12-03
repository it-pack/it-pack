<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\PhpSyntaxVerifier;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(PhpSyntaxVerifier::class)]
final class PhpSyntaxVerifierTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function candidates(): iterable
    {
        yield 'valid class' => ['<?php class Example { public function value(): string { return "x"; } }', true];
        yield 'strict types' => ["<?php\n\ndeclare(strict_types=1);\n\nfinal class Example {}\n", true];
        yield 'modern syntax' => ['<?php enum Status: string { case Ready = "ready"; }', true];
        yield 'empty input' => ['', true];
        yield 'parse error' => ['<?php class Example { public function value( {', false];
        yield 'missing semicolon' => ['<?php $value = 1', false];
        // The parser accepts this, while PHP rejects duplicate method declarations at compile time.
        // However, disenchant-it throws an exception on duplicate constants
        /** @see \ItPack\DisenchantIt\Exception\DuplicateConstantException */
        /** @see \ItPack\DisenchantIt\Adapter\Rewriting\LineBasedRewriter */
        yield 'parser accepts compiler error' => [
            "<?php class Example { const FOO = 'foo'; const FOO = 'foo'; }",
            true,
        ];
    }

    #[DataProvider('candidates')]
    #[CodeceptionDataProvider('candidates')]
    public function testItParsesContent(string $content, bool $expected): void
    {
        self::assertSame($expected, new PhpSyntaxVerifier()->isSyntaxValid($content));
    }

    public function testItDoesNotExecuteSource(): void
    {
        $marker = sys_get_temp_dir() . '/disenchant-marker-' . bin2hex(random_bytes(8));
        $content = '<?php file_put_contents(' . var_export($marker, true) . ', "executed");';
        try {
            self::assertFileDoesNotExist($marker);
            self::assertTrue(new PhpSyntaxVerifier()->isSyntaxValid($content));
            self::assertFileDoesNotExist($marker);
        } finally {
            @unlink($marker);
        }
    }

    public function testItSanitizesParserInfrastructureFailures(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->method('parse')
            ->willThrowException(new RuntimeException('/private/path secret-payload'));

        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('createForNewestSupportedVersion')
            ->willReturn($parser);

        $verifier = new PhpSyntaxVerifier($parserFactory);

        try {
            $verifier->isSyntaxValid('<?php $source = "secret-payload";');
            self::fail('Expected infrastructure failure.');
        } catch (VerificationException $verificationException) {
            self::assertSame('Unable to run the syntax parser.', $verificationException->getMessage());
            self::assertNull($verificationException->getPrevious());
        }
    }
}
