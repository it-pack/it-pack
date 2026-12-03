<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface SyntaxVerifierInterface
{
    /**
     * Lint proposed source bytes without executing, requiring or autoloading them.
     * Returns true when the content is syntactically valid and false when it is not.
     * Infrastructure failures (unable to start the linter, timeout) are reported by
     * throwing a VerificationException rather than as a syntax verdict.
     */
    public function isSyntaxValid(string $content): bool;
}
