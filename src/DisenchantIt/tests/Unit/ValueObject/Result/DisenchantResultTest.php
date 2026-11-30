<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Result;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Result\DisenchantResult;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantResult::class)]
final class DisenchantResultTest extends Unit
{
    public function testConstructorStoresCodeAndSemconvSource(): void
    {
        $result = new DisenchantResult(
            code: '<?php class C {}',
            semconvSource: 'interface SemConv {}',
        );

        $this->assertSame('<?php class C {}', $result->code);
        $this->assertSame('interface SemConv {}', $result->semconvSource);
    }

    public function testEmptyValuesAreAllowed(): void
    {
        $result = new DisenchantResult(code: '', semconvSource: '');

        $this->assertSame('', $result->code);
        $this->assertSame('', $result->semconvSource);
    }
}
