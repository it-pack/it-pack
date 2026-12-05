<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter;

/**
 * Single source of truth for the PHP identifier grammar shared by the naming,
 * rewriting and SemConv adapters. Keeping the pattern in one place prevents
 * constant-collision detection and name validation from drifting apart.
 */
final class PhpIdentifierPattern
{
    /**
     * Unanchored pattern fragment matching a single PHP identifier, including
     * the non-ASCII byte range (\x80-\xff) that PHP permits in identifiers.
     */
    public const string IDENTIFIER = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
}
