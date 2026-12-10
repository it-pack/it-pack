<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Contract\Inventory;

interface ProjectSymbolInventoryChangesInterface
{
    /**
     * Validate both snapshots and reject newly introduced inherited constant collisions.
     * Existing collisions are accepted only while their declarations and inheritance
     * paths remain unchanged. This conservative comparison does not evaluate expressions
     * or execute the supplied sources and is not full PHP semantic validation.
     * Both snapshots must contain all relevant project and dependency declarations.
     *
     * @param array<string, string> $original Complete original source snapshot.
     * @param array<string, string> $proposed Complete proposed source snapshot.
     */
    public function validateChanges(array $original, array $proposed): void;
}
