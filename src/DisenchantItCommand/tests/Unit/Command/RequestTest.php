<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Request::class)]
final class RequestTest extends TestCase
{
    public function testRequestJsonSerialization(): void
    {
        $request = new Request(CommandName::Detect, ['src'], 'config.json', null, ['vendor'], 'json');
        $json = json_encode($request, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"command":"detect"', $json);
        self::assertStringContainsString('"paths":["src"]', $json);
        self::assertStringContainsString('"config":"config.json"', $json);
        self::assertStringContainsString('"dryRun":null', $json);
        self::assertStringContainsString('"excludes":["vendor"]', $json);
        self::assertStringContainsString('"format":"json"', $json);
    }

    public function testRequestNullFieldsAreAbsent(): void
    {
        $request = new Request(CommandName::Detect);
        $json = json_encode($request, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"paths":null', $json);
        self::assertStringContainsString('"config":null', $json);
    }
}
