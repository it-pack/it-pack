<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Detection\RoleClassifier;
use ItPack\DisenchantIt\Contract\Detection\MagicLiteralVisitorInterface;
use ItPack\DisenchantIt\Factory\MagicStringVisitorFactory;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MagicStringVisitorFactory::class)]
final class MagicStringVisitorFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = MagicStringVisitorFactory::create();

        $this->assertInstanceOf(MagicStringVisitorFactory::class, $factory);
    }

    public function testCreateWithMaxHeredocBodyChars(): void
    {
        $factory = MagicStringVisitorFactory::create(maxHeredocBodyChars: 1024);

        $this->assertInstanceOf(MagicStringVisitorFactory::class, $factory);
    }

    public function testBuildReturnsMagicLiteralVisitor(): void
    {
        $factory = MagicStringVisitorFactory::create();

        $visitor = $factory->build(new RoleClassifier(), '<?php echo 1;');

        $this->assertInstanceOf(MagicLiteralVisitorInterface::class, $visitor);
    }
}
