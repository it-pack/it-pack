<?php

declare(strict_types=1);

namespace Tests\Unit\ValueObject;

use ItPack\DisenchantItCommand\ValueObject\ConfigurationDefaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationDefaults::class)]
final class ConfigurationDefaultsTest extends TestCase
{
    public function testInitReturnsTheCanonicalDefaultGraph(): void
    {
        $defaults = ConfigurationDefaults::init();

        self::assertSame(1, $defaults['version']);
        self::assertSame(['src'], $defaults['paths']);
        self::assertSame([], $defaults['exclude']);
        self::assertSame(1, $defaults['minOccurrences']);
        self::assertSame(
            ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
            $defaults['promotion'],
        );
        self::assertSame(
            [
                'format' => 'text',
                'includeSourceDetails' => false,
                'maxFindings' => 10000,
                'maxReportBytes' => 10485760,
                'maxDiagnostics' => 1000,
                'maxRecorderEvents' => 10000,
            ],
            $defaults['output'],
        );
        self::assertSame(['syntax' => false], $defaults['verification']);
        self::assertSame(['enabled' => false, 'path' => null], $defaults['semconv']);
    }

    public function testInitReturnsAFreshArrayEachCall(): void
    {
        $first = ConfigurationDefaults::init();
        $first['paths'][] = 'mutated';

        self::assertSame(['src'], ConfigurationDefaults::init()['paths']);
    }
}
