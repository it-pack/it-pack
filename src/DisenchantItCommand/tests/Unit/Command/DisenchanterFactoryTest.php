<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Naming\NameCasing;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DisenchanterFactory::class)]
final class DisenchanterFactoryTest extends TestCase
{
    public function testNamingCollaboratorsReachDefaultAndScopedFactories(): void
    {
        $factory = new DisenchanterFactory(
            namePolicy: new NamePolicy('STATE_', '', NameCasing::UpperSnake),
            dictionary: DictionaryNameResolver::create(['active' => 'enabled']),
        );
        $code = '<?php class Example { public function value(): string { return "active"; } }';
        self::assertSame('STATE_ENABLED', $factory->build()->detect($code)['active']->constantName);
        $scoped = $factory->buildWithScope(new DisenchantScope());
        self::assertSame('STATE_ENABLED', $scoped->detect($code)['active']->constantName);
    }

    public function testDefaultRecorderAllowsDetection(): void
    {
        $disenchanter = new DisenchanterFactory()->build();

        $disenchanter->detect('<?php class Example { public function value(): string { return "example"; } }');
    }

    public function testInjectedRecorderReceivesArtifacts(): void
    {
        $recorder = self::createStub(ExecutionRecorderInterface::class);
        $factory = new DisenchanterFactory($recorder);
        $disenchanter = $factory->build();

        $disenchanter->detect('<?php class Example { public function value(): string { return "example"; } }');
    }

    public function testScopedFactoryUsesInjectedRecorder(): void
    {
        $recorder = self::createStub(ExecutionRecorderInterface::class);
        $scope = new DisenchantScope(includePaths: ['src']);
        $factory = new DisenchanterFactory($recorder);
        $disenchanter = $factory->buildWithScope($scope);

        $disenchanter->detect('<?php class Example { public function value(): string { return "example"; } }');
    }
}
