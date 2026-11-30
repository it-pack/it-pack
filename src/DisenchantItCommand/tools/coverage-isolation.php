<?php

declare(strict_types=1);

/**
 * Coverage isolation gate for Unit test classes.
 *
 * Verifies that every Unit test class declares at least one class-level
 * #[CoversClass], #[CoversTrait] or #[CoversNothing] attribute so coverage
 * can be attributed to the class under test.
 *
 * Class-level attributes are inspected with the PHP tokenizer. Comments and
 * string literals are ignored, so a comment such as
 * `// #\[CoversClass(Foo::class)]` cannot satisfy the gate. Method-level
 * attributes are ignored as well. Fully qualified names
 * (`#\PHPUnit\Framework\Attributes\CoversClass`), qualified names and the
 * imported short spelling are all accepted, including grouped attributes.
 *
 * Usage: php tools/coverage-isolation.php [tests/Unit directory]
 *
 * Exits 0 when every Unit test class has class-level coverage metadata,
 * nonzero otherwise.
 */

$testsDirArg = $argv[1] ?? __DIR__ . '/../tests/Unit';
$testsDir = realpath($testsDirArg);

if ($testsDir === false || !is_dir($testsDir)) {
    fwrite(STDERR, "FAIL: tests directory not found: $testsDirArg\n");
    exit(2);
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testsDir, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);

$missing = [];
$checked = 0;

foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $basename = $file->getBasename('.php');
    if (!preg_match('/Test$/', $basename)) {
        continue;
    }
    $content = file_get_contents($path);
    if ($content === false) {
        fwrite(STDERR, "FAIL: could not read $path\n");
        exit(2);
    }
    ++$checked;
    if (!hasClassLevelCoverageMetadata($content)) {
        $missing[] = $path;
    }
}

if ($missing !== []) {
    fwrite(STDERR, "FAIL: $checked Unit test class(es) checked, " . count($missing)
        . " missing class-level #[CoversClass]/#[CoversTrait]/#[CoversNothing]:\n");
    foreach ($missing as $path) {
        fwrite(STDERR, "  - $path\n");
    }
    exit(1);
}

fwrite(STDOUT, "PASS: $checked Unit test class(es) all declare class-level coverage metadata\n");
exit(0);

/**
 * @return array<int, array{0: int, 1: string, 2: int}|string>
 */
function cleanTokens(array $tokens): array
{
    $clean = [];
    foreach ($tokens as $token) {
        if (is_array($token)) {
            [$id] = $token;
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            $clean[] = $token;
        } else {
            $clean[] = $token;
        }
    }
    return $clean;
}

/**
 * Collect the attribute names declared inside one #[...] group.
 *
 * Tokens that are part of a `Foo::class` constant reference are skipped, so
 * only genuine attribute names are returned.
 *
 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
 * @return list<string>
 */
function collectAttributeNames(array $tokens, int $start): array
{
    $names = [];
    $count = count($tokens);

    for ($i = $start + 1; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token === ']') {
            break;
        }
        if (!is_array($token)) {
            continue; // '(', ')', ',', ';'
        }
        [$id, $text] = $token;
        if ($id === T_DOUBLE_COLON) {
            continue;
        }
        $followsDoubleColon = $i > $start + 1
            && is_array($tokens[$i - 1])
            && $tokens[$i - 1][0] === T_DOUBLE_COLON;
        $precedesDoubleColon = $i + 1 < $count
            && is_array($tokens[$i + 1])
            && $tokens[$i + 1][0] === T_DOUBLE_COLON;
        if ($followsDoubleColon || $precedesDoubleColon) {
            continue; // part of a Foo::class reference, not an attribute name
        }
        if ($id === T_STRING || $id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
            $names[] = $text;
        }
    }

    return $names;
}

/**
 * Resolve an attribute name to a fully qualified class name.
 *
 * @param array<string, string> $useImports short-or-alias name => FQ name
 */
function resolveAttributeName(string $name, array $useImports, string $namespace): string
{
    if ($name === '') {
        return $name;
    }
    if ($name[0] === '\\') {
        return ltrim($name, '\\');
    }
    if (str_contains($name, '\\')) {
        return $name;
    }
    if (isset($useImports[$name])) {
        return $useImports[$name];
    }
    return $namespace !== '' ? $namespace . '\\' . $name : $name;
}

function isCoverageTarget(string $resolvedName): bool
{
    $pos = strrpos($resolvedName, '\\');
    $short = $pos === false ? $resolvedName : substr($resolvedName, $pos + 1);

    return $short === 'CoversClass'
        || $short === 'CoversTrait'
        || $short === 'CoversNothing';
}

/**
 * @return list<string> short-or-alias name => FQ name (as list with string keys)
 */
function collectUseImports(array $tokens): array
{
    $useImports = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_USE) {
            continue;
        }
        $j = $i + 1;
        if (!isset($tokens[$j]) || !is_array($tokens[$j])) {
            continue;
        }
        [$nameId, $fullName] = $tokens[$j];
        if ($nameId !== T_NAME_QUALIFIED && $nameId !== T_NAME_FULLY_QUALIFIED && $nameId !== T_STRING) {
            continue;
        }
        $j++;
        if (isset($tokens[$j])
            && is_array($tokens[$j])
            && $tokens[$j][0] === T_AS
        ) {
            $j++;
            if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                $useImports[$tokens[$j][1]] = $fullName;
            }
        } else {
            $short = substr($fullName, strrpos($fullName, '\\') + 1);
            $useImports[$short] = $fullName;
        }
    }

    return $useImports;
}

function collectNamespace(array $tokens): string
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_NAMESPACE) {
            continue;
        }
        $j = $i + 1;
        if (!isset($tokens[$j]) || !is_array($tokens[$j])) {
            continue;
        }
        [$nsId, $ns] = $tokens[$j];
        if ($nsId === T_NAME_QUALIFIED || $nsId === T_NAME_FULLY_QUALIFIED || $nsId === T_STRING) {
            return ltrim($ns, '\\');
        }
    }

    return '';
}

/**
 * Determine whether a source file declares a class-level coverage attribute.
 *
 * Only attribute groups immediately preceding a class/interface/trait
 * declaration at brace depth zero count. Method-level attributes, comments
 * and string literals do not.
 */
function hasClassLevelCoverageMetadata(string $content): bool
{
    $tokens = token_get_all($content, TOKEN_PARSE);
    if ($tokens === []) {
        return false;
    }

    $clean = cleanTokens($tokens);
    $useImports = collectUseImports($clean);
    $namespace = collectNamespace($clean);

    $braceDepth = 0;
    $pendingAttrs = null;

    $count = count($clean);
    $i = 0;
    while ($i < $count) {
        $token = $clean[$i];

        if ($token === '{') {
            $braceDepth++;
            $pendingAttrs = null;
            $i++;
            continue;
        }
        if ($token === '}') {
            $braceDepth--;
            $pendingAttrs = null;
            $i++;
            continue;
        }
        if ($braceDepth > 0) {
            $pendingAttrs = null;
            $i++;
            continue;
        }

        if (is_array($token) && $token[0] === T_ATTRIBUTE) {
            $attrs = collectAttributeNames($clean, $i);
            // Advance past the attribute's closing ']' so its inner tokens are
            // not re-scanned as top-level tokens (which would reset $pendingAttrs).
            for ($j = $i + 1; $j < $count; $j++) {
                if ($clean[$j] === ']') {
                    $i = $j;
                    break;
                }
            }
            if ($pendingAttrs === null) {
                $pendingAttrs = $attrs;
            } else {
                $pendingAttrs = array_merge($pendingAttrs, $attrs);
            }
            $i++;
            continue;
        }

        if ($pendingAttrs !== null) {
            if (is_array($token)
                && ($token[0] === T_CLASS || $token[0] === T_INTERFACE || $token[0] === T_TRAIT)
            ) {
                foreach ($pendingAttrs as $name) {
                    if (isCoverageTarget(resolveAttributeName($name, $useImports, $namespace))) {
                        return true;
                    }
                }
                $pendingAttrs = null;
                $i++;
                continue;
            }
            if (is_array($token)
                && in_array($token[0], [T_FINAL, T_ABSTRACT, T_READONLY, T_STATIC], true)
            ) {
                $i++;
                continue;
            }
            $pendingAttrs = null;
        }

        $i++;
    }

    return false;
}
