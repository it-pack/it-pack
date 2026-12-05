<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\ValueObject\Literal;

/**
 * Shared read-only helper for literal value objects. Holds no state of its own
 * (a trait must not introduce hidden dependencies) — only a `needle()` default
 * that turns a literal into the substring the rewriter looks for on an
 * occurrence line, using its original token when available.
 *
 * @phpstan-require-implements LiteralInterface
 */
trait LiteralValueObjectTrait
{
    public function needle(): string
    {
        if ($this->kind === LiteralKind::String->value) {
            return $this->raw !== '' ? $this->raw : var_export($this->value, true);
        }

        return $this->raw;
    }
}
