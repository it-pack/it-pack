<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;

/** Metadata only: no source text or literal values. */
final readonly class Finding implements FindingInterface
{
    use ReportMetadataValidation;

    public function __construct(
        public ?string $path = null,
        public ?int $line = null,
        public ?string $role = null,
    ) {
        if ($path !== null && !self::isSafePath($path)) {
            throw new InvalidArgumentException('Finding location must be relative and valid.');
        }
        self::validateLineAndRole($line, $role);
    }

    private static function validateLineAndRole(?int $line, ?string $role): void
    {
        if (($line !== null && $line < 1) || ($role !== null && !self::isSafeIdentifier($role))) {
            throw new InvalidArgumentException('Finding location must be relative and valid.');
        }
    }

    /** @return array{path: ?string, line: ?int, role: ?string} */
    public function jsonSerialize(): array
    {
        return ['path' => $this->path, 'line' => $this->line, 'role' => $this->role];
    }
}
