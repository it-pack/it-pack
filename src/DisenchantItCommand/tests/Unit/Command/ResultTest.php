<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantItCommand\Command\Change;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\Finding;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Result::class)]
final class ResultTest extends TestCase
{
    public function testResultSerialization(): void
    {
        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: ['files' => 3],
            findings: [new Finding('src/a.php', 1, 'key')],
            changes: [new Change('src/b.php', 'rewrite')],
        );
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"command":"detect"', $json);
        self::assertStringContainsString('"status":"success"', $json);
        self::assertStringContainsString('"complete":true', $json);
    }

    public function testResultJsonIncludesConfiguration(): void
    {
        $explanation = new ConfigurationExplanation(
            ['paths' => ['src']],
            ['paths' => 'default'],
        );
        $result = new Result(
            CommandName::ConfigExplain,
            Status::Success,
            true,
            configuration: $explanation,
        );
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"configuration"', $json);
    }
}
