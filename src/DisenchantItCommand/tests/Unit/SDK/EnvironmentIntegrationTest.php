<?php

declare(strict_types=1);

namespace Tests\Unit\SDK;

use ItPack\DisenchantItCommand\Adapter\ConfigurationEnvironment;
use ItPack\DisenchantItCommand\SDK\ApplicationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

#[CoversClass(ApplicationFactory::class)]
#[CoversClass(ConfigurationEnvironment::class)]
final class EnvironmentIntegrationTest extends TestCase
{
    public function testSuperglobalValueIsSnapshottedWithEnvironmentOrigin(): void
    {
        $key = 'DISENCHANT_MIN_OCCURRENCES';
        $previous = $_ENV;
        try {
            $_ENV[$key] = '7';
            $application = new ApplicationFactory()->build();
            $_ENV[$key] = '9';
            $reports = [];
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            $output->method('writeln')->willReturnCallback(static function (mixed $message) use (&$reports): void {
                $reports[] = $message;
            });

            self::assertSame(
                0,
                $application->doRun(new ArgvInput(['disenchant', 'config:explain', '--format=json']), $output),
            );
            self::assertIsString($reports[0]);
            $report = json_decode($reports[0], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($report);
            self::assertIsArray($report['configuration']);
            self::assertSame(['value' => 7, 'origin' => 'environment'], $report['configuration']['minOccurrences']);
        } finally {
            $_ENV = $previous;
        }
    }

    public function testInvalidSuperglobalFailsOnlyWhenConfigurationIsResolved(): void
    {
        $previous = $_ENV;
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-env-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertTrue(chdir($directory));
            $_ENV['DISENCHANT_MIN_OCCURRENCES'] = ['secret-value'];
            $application = new ApplicationFactory()->build();
            unset($_ENV['DISENCHANT_MIN_OCCURRENCES']);
            $errors = new BufferedOutput();
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn($errors);
            self::assertSame(0, $application->doRun(new ArgvInput(['disenchant', 'init']), $output));
            self::assertSame(3, $application->doRun(new ArgvInput(['disenchant', 'config:validate']), $output));
            self::assertStringNotContainsString('secret-value', $errors->fetch());
        } finally {
            $_ENV = $previous;
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @rmdir($directory);
        }
    }
}
