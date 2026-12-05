<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Support\Fixture\NoEmptyCatch;

use Throwable;

function emptyCatch(): void
{
    try {
        risky();
    } catch (Throwable) {} // error: Empty catch block silently swallows the exception; handle, report, or rethrow it (RunIt M13.2).
}

function commentOnlyCatch(): void
{
    try {
        risky();
    } catch (Throwable) { // error: Empty catch block silently swallows the exception; handle, report, or rethrow it (RunIt M13.2).
        // swallowed intentionally
    }
}

function exemptCatch(): void
{
    try {
        risky();
    } catch (Throwable) {
        // @runit-allow-empty-catch last-resort sink
    }
}

function handledCatch(): void
{
    try {
        risky();
    } catch (Throwable) {
        report();
    }
}

function risky(): void
{
}

function report(): void
{
}