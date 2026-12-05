<?php /** @noinspection PhpIllegalPsrClassPathInspection */

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Support\Fixture\RequireInterface;

interface Contract
{
}

class ParentWithInterface implements Contract
{
}

class Intermediate extends ParentWithInterface
{
}

class Direct implements Contract
{
}

class Inherited extends Intermediate
{
}

class ParentWithoutInterface // error: Concrete class ParentWithoutInterface must implement an interface (RunIt M13.2).
{
}

class Missing extends ParentWithoutInterface // error: Concrete class Missing must implement an interface (RunIt M13.2).
{
}
