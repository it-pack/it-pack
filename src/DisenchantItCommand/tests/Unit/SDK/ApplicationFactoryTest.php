<?php

declare(strict_types=1);

namespace Tests\Unit\SDK;

use Codeception\Attribute\DataProvider;
use ItPack\DisenchantItCommand\SDK\ApplicationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

#[CoversClass(ApplicationFactory::class)]
class ApplicationFactoryTest extends TestCase
{
    public function testItCanCreateApplication(): void
    {
        $factory = new ApplicationFactory();
        $application = $factory->build();

        self::assertSame('DisenchantIt', $application->getName());
    }

    public function testDetectUsesFactoryWiringForSourceInWorkingDirectory(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents($directory . '/sample.php', '<?php $value = 42;'));
            self::assertTrue(chdir($directory));
            $application = new ApplicationFactory()->build();
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->expects($this->once())->method('writeln')->with(self::stringContains('detect: success'));
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            self::assertSame(0, $application->doRun(new ArgvInput(['disenchant', 'detect', 'sample.php']), $output));
        } finally {
            chdir($original);
            @unlink($directory . '/sample.php');
            @rmdir($directory);
        }
    }

    public function testDetectReportsFailureWhenFactoryRootDisappears(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertTrue(chdir($directory));
            $application = new ApplicationFactory()->build();
            self::assertTrue(chdir($original));
            self::assertTrue(rmdir($directory));
            $errors = new BufferedOutput();
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn($errors);
            $output->expects($this->once())->method('writeln')->with(self::stringContains('detect: failed'));
            self::assertSame(3, $application->doRun(new ArgvInput(['disenchant', 'detect']), $output));
            self::assertStringContainsString('An unexpected error occurred.', $errors->fetch());
        } finally {
            chdir($original);
            @rmdir($directory);
        }
    }

    /** @param list<string> $options */
    #[DataProvider('formatCases')]
    public function testFactoryResolvesFormatForEachRequest(
        string $command,
        string $configuration,
        array $options,
        int $expectedExit,
        string $expectedOutput,
    ): void {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents($directory . '/disenchant.json', $configuration));
            self::assertNotFalse(file_put_contents($directory . '/sample.php', '<?php $value = 42;'));
            self::assertTrue(chdir($directory));
            $application = new ApplicationFactory()->build();
            $actual = '';
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('writeln')->willReturnCallback(static function (string $message) use (&$actual): void {
                $actual = $message;
            });
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            self::assertSame($expectedExit, $application->doRun(new ArgvInput([
                'disenchant', $command, ...$options,
            ]), $output));
            self::assertStringContainsString($expectedOutput, $actual);
        } finally {
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @unlink($directory . '/sample.php');
            @rmdir($directory);
        }
    }

    /** @return array<string, array{string, string, list<string>, int, string}> */
    public static function formatCases(): array
    {
        return [
            'validate configured json' => [
                'config:validate', '{"version":1,"output":{"format":"json"}}', [], 0, '"status":"success"',
            ],
            'explain explicit text' => [
                'config:explain', '{"version":1,"output":{"format":"json"}}', ['--format=text'], 0,
                'config:explain: success',
            ],
            'validate invalid config' => ['config:validate', '{', ['--format=json'], 2, '"status":"invalid"'],
            'detect configured json' => [
                'detect', '{"version":1,"output":{"format":"json"}}', ['sample.php'], 0, '"status":"success"',
            ],
            'detect explicit text' => [
                'detect', '{"version":1,"output":{"format":"json"}}', ['sample.php', '--format=text'], 0,
                'detect: success',
            ],
            'detect invalid config' => ['detect', '{', ['--format=json'], 2, '"status":"invalid"'],
        ];
    }

    public function testConfigurationIsResolvedAgainForEachRequest(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        $previous = getenv('DISENCHANT_MIN_OCCURRENCES');
        try {
            self::assertTrue(chdir($directory));
            putenv('DISENCHANT_MIN_OCCURRENCES=3');
            $application = new ApplicationFactory()->build();
            $actual = '';
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('writeln')->willReturnCallback(static function (string $message) use (&$actual): void {
                $actual = $message;
            });
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            self::assertNotFalse(file_put_contents(
                $directory . '/disenchant.json',
                '{"version":1,"output":{"format":"json"}}',
            ));
            self::assertSame(0, $application->doRun(new ArgvInput(['disenchant', 'config:explain']), $output));
            self::assertStringContainsString('"output.format":{"value":"json"', $actual);
            self::assertStringContainsString('"minOccurrences":{"value":3', $actual);
            self::assertNotFalse(file_put_contents(
                $directory . '/disenchant.json',
                '{"version":1,"output":{"format":"text"}}',
            ));
            self::assertSame(0, $application->doRun(new ArgvInput(['disenchant', 'config:explain']), $output));
            self::assertStringContainsString('output.format: "text" (file)', $actual);
        } finally {
            $previous === false
                ? putenv('DISENCHANT_MIN_OCCURRENCES')
                : putenv('DISENCHANT_MIN_OCCURRENCES=' . $previous);
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @rmdir($directory);
        }
    }
}
