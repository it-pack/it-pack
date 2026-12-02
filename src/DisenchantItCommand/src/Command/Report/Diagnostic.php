<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

/** Diagnostics contain codes only; renderers own safe, fixed messages. */
final readonly class Diagnostic implements DiagnosticInterface
{
    public function __construct(public DiagnosticCode $code)
    {
    }

    /** @return array{code: string} */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code->value];
    }
}
