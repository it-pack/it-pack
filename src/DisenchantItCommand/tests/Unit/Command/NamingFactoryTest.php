<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider;
use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Factory\DetectionDisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DisenchanterFactory::class)]
#[CoversClass(DetectionDisenchanterFactory::class)]
final class NamingFactoryTest extends TestCase
{
    #[DataProvider('recorderModes')]
    public function testDetectionFactoryAppliesNaming(bool $withRecorder): void
    {
        $recorder = $withRecorder ? self::createStub(ExecutionRecorderInterface::class) : null;
        $factory = new DetectionDisenchanterFactory($recorder);
        $disenchanter = $factory->buildWithNaming(new DisenchantScope(), [
            'naming' => ['prefix' => 'STATE_', 'suffix' => '_VALUE', 'casing' => 'upper_snake'],
            'dictionary' => ['active' => 'enabled'],
            'promotion' => ['flagSets' => false, 'backedEnums' => false],
        ]);
        $found = $disenchanter->detect('<?php class Example { function value() { return "active"; } }');
        self::assertSame('STATE_ENABLED_VALUE', $found['active']->constantName);
    }

    /** @return array<string, array{bool}> */
    public static function recorderModes(): array
    {
        return ['without recorder' => [false], 'with recorder' => [true]];
    }

    public function testNamingFactoryAcceptsDefaults(): void
    {
        $disenchanter = new DisenchanterFactory()->buildWithNaming(new DisenchantScope(), []);
        $found = $disenchanter->detect('<?php class Example { function value() { return "active"; } }');
        self::assertSame('ACTIVE', $found['active']->constantName);
    }

    public function testDetectionFactoryRejectsInvalidRecorderLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid recorder delivery limit.');
        new DetectionDisenchanterFactory(limit: 0);
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('invalidSettings')]
    public function testNamingFactoryRejectsInvalidSettings(array $values, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new DisenchanterFactory()->buildWithNaming(new DisenchantScope(), $values);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): array
    {
        return [
            'naming section' => [['naming' => 'bad'], 'Invalid naming configuration.'],
            'dictionary section' => [['dictionary' => 'bad'], 'Invalid naming configuration.'],
            'promotion section' => [['promotion' => 'bad'], 'Invalid naming configuration.'],
            'prefix' => [['naming' => ['prefix' => 1]], 'Invalid naming configuration.'],
            'dictionary value' => [['dictionary' => ['active' => 1]], 'Dictionary values must be strings.'],
            'flag sets' => [['promotion' => ['flagSets' => 'yes']], 'Invalid promotion configuration.'],
            'backed enums' => [['promotion' => ['backedEnums' => 1]], 'Invalid promotion configuration.'],
        ];
    }
}
