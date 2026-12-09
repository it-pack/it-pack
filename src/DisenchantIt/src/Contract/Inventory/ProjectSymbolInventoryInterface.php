<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Contract\Inventory;

interface ProjectSymbolInventoryInterface
{
    public const int MAX_FILES = 10000;

    public const int MAX_BYTES = 50000000;

    public const int MAX_FILE_BYTES = 1000000;

    public const int MAX_TOKENS = 100000;

    public const int MAX_NESTING = 256;

    public const int MAX_SYMBOLS = 100000;

    public const int MAX_RELATIONSHIP_VISITS = 1000000;

    /**
     * Validate a complete, closed-world set of proposed PHP sources before applying edits.
     *
     * The caller must include every relevant project and dependency declaration. No source
     * is loaded or executed. Unknown relationships and ambiguous declarations are rejected.
     *
     * @param array<string, string> $sources Source paths mapped to proposed source text.
     */
    public function validate(array $sources): void;
}
