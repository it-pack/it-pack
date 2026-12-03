<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use PhpParser\Error;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Throwable;

/**
 * Parses proposed source in process without executing it. Parser acceptance is
 * not a PHP compiler guarantee, and has no subprocess isolation or timeout.
 * Parsing consumes memory and runtime in the calling process.
 */
final readonly class PhpSyntaxVerifier implements SyntaxVerifierInterface
{
    private Parser $parser;

    public function __construct(ParserFactory $parserFactory = new ParserFactory())
    {
        try {
            $this->parser = $parserFactory->createForNewestSupportedVersion();
        } catch (Throwable) {
            throw new VerificationException('Unable to initialize the syntax parser.');
        }
    }

    public function isSyntaxValid(string $content): bool
    {
        try {
            $this->parser->parse($content);

            return true;
        } catch (Error) {
            return false;
        } catch (Throwable) {
            throw new VerificationException('Unable to run the syntax parser.');
        }
    }
}
