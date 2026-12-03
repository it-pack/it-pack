<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface SyntaxVerifierInterface
{
    /**
     * Verify proposed source bytes without executing, requiring or autoloading them.
     * Returns true when accepted by the verifier and false when rejected. Acceptance
     * does not guarantee PHP compiler or semantic validity. Infrastructure failures
     * are reported by throwing a sanitized VerificationException, not as a verdict.
     */
    public function isSyntaxValid(string $content): bool;
}
