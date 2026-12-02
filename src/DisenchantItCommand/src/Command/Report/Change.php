<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;

/** A planned destination, never proposed source bytes. */
final readonly class Change implements ChangeInterface
{
    use ReportMetadataValidation;

    public function __construct(public string $path, public string $kind)
    {
        if (!self::isSafePath($path) || !self::isSafeIdentifier($kind)) {
            throw new InvalidArgumentException('Change requires a relative destination and kind.');
        }
    }

    /** @return array{path: string, kind: string} */
    public function jsonSerialize(): array
    {
        return ['path' => $this->path, 'kind' => $this->kind];
    }
}
