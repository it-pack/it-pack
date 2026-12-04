<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\ConfigureIt\Adapter\EnvSource;
use ItPack\ConfigureIt\ValueObject\Format;

class EnvSourceTest extends Unit
{
    public function testDiscoversSingleEnvResource(): void
    {
        $source = new EnvSource();
        $count = 0;

        foreach ($source->discover() as $resource) {
            $count++;
            verify($resource->format())->equals(Format::ENV);
        }

        verify($count)->equals(1);
    }
}
