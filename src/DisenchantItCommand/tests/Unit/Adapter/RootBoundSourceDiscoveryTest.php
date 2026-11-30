<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\RootBoundSourceDiscovery;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(RootBoundSourceDiscovery::class)]
final class RootBoundSourceDiscoveryTest extends TestCase
{
    /** @return MockObject&ResolvedSourceDiscoveryInterface */
    private function discovery(): MockObject
    {
        return $this->createMock(ResolvedSourceDiscoveryInterface::class);
    }

    public function testDelegatesWhenRootMatches(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->once())->method('discover')->willReturn(['a.php']);

        $bound = new RootBoundSourceDiscovery('/project', $wrapped);
        $result = $bound->discover(['values' => [], 'origins' => []], '/project', '/invocation', '/config');

        self::assertSame(['a.php'], $result);
    }

    public function testRejectsRootMismatch(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');

        $bound = new RootBoundSourceDiscovery('/project', $wrapped);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Discovery root does not match the pinned root.');
        $bound->discover(['values' => [], 'origins' => []], '/other', '/invocation', '/config');
    }
}
