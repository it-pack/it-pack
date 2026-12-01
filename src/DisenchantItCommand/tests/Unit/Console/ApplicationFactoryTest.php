<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use ItPack\DisenchantItCommand\Console\ApplicationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApplicationFactory::class)]
class ApplicationFactoryTest extends TestCase
{
    public function testItCanCreateApplication(): void
    {
        $factory = new ApplicationFactory();
        $application = $factory->build();

        self::assertSame('DisenchantIt', $application->getName());
    }
}
