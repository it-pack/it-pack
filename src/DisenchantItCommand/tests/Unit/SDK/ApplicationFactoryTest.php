<?php

declare(strict_types=1);

namespace Tests\Unit\SDK;

use Codeception\Attribute\DataProvider;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Execution\ExecutionArtifactInterface;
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

    public function testEachRequestReloadsFileButUsesBuildTimeEnvironment(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $previous = getenv('DISENCHANT_MIN_OCCURRENCES');
        $previousEnv = $_ENV;
        $previousServer = $_SERVER;
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertTrue(chdir($directory));
            unset($_ENV['DISENCHANT_MIN_OCCURRENCES'], $_SERVER['DISENCHANT_MIN_OCCURRENCES']);
            self::assertTrue(putenv('DISENCHANT_MIN_OCCURRENCES=3'));
            self::assertNotFalse(file_put_contents('disenchant.json', '{"version":1,"promotion":{"fqcn":false}}'));
            $application = new ApplicationFactory()->build();
            self::assertTrue(putenv('DISENCHANT_MIN_OCCURRENCES=5'));

            $reports = [];
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            $output->method('writeln')->willReturnCallback(static function (mixed $message) use (&$reports): void {
                $reports[] = $message;
            });
            self::assertSame(0, $application->doRun(
                new ArgvInput(['disenchant', 'config:explain', '--format=json']),
                $output,
            ));
            self::assertNotFalse(file_put_contents('disenchant.json', '{"version":1,"promotion":{"fqcn":true}}'));
            self::assertSame(0, $application->doRun(
                new ArgvInput(['disenchant', 'config:explain', '--format=json']),
                $output,
            ));

            self::assertCount(2, $reports);
            self::assertIsString($reports[0]);
            self::assertIsString($reports[1]);
            $first = json_decode($reports[0], true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode($reports[1], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($first);
            self::assertIsArray($second);
            self::assertIsArray($first['configuration']);
            self::assertIsArray($second['configuration']);
            self::assertSame(['value' => false, 'origin' => 'file'], $first['configuration']['promotion.fqcn']);
            self::assertSame(['value' => true, 'origin' => 'file'], $second['configuration']['promotion.fqcn']);
            self::assertSame(['value' => 3, 'origin' => 'environment'], $first['configuration']['minOccurrences']);
            self::assertSame(['value' => 3, 'origin' => 'environment'], $second['configuration']['minOccurrences']);
        } finally {
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
            putenv($previous === false ? 'DISENCHANT_MIN_OCCURRENCES' : 'DISENCHANT_MIN_OCCURRENCES=' . $previous);
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @rmdir($directory);
        }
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

    public function testConfiguredRecorderLimitBoundsDeliveriesAndReportsTruncation(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents(
                $directory . '/disenchant.json',
                '{"version":1,"output":{"maxRecorderEvents":1}}',
            ));
            self::assertNotFalse(file_put_contents(
                $directory . '/a.php',
                '<?php class A { public function x(): string { return "alpha_value"; } }',
            ));
            self::assertNotFalse(file_put_contents(
                $directory . '/b.php',
                '<?php class B { public function y(): string { return "beta_value"; } }',
            ));
            self::assertTrue(chdir($directory));
            $recorder = new class () implements ExecutionRecorderInterface {
                public int $deliveries = 0;

                public function record(ExecutionArtifactInterface $artifact): void
                {
                    ++$this->deliveries;
                }
            };
            $health = [];
            $application = new ApplicationFactory(
                recorder: $recorder,
                recorderHealth: static function (string $code) use (&$health): void {
                    $health[] = $code;
                },
            )->build();
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            $input = new ArgvInput(['disenchant', 'detect', 'a.php', 'b.php']);
            self::assertSame(0, $application->doRun($input, $output));
            self::assertSame(1, $recorder->deliveries);
            self::assertContains('recording_truncated', $health);
        } finally {
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @unlink($directory . '/a.php');
            @unlink($directory . '/b.php');
            @rmdir($directory);
        }
    }

    /** @param list<string> $options */
    #[DataProvider('checkFixCases')]
    public function testCheckAndFixRunThroughFactoryWiringWithoutWriting(
        string $command,
        array $options,
    ): void {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        $contents = "<?php\n"
            . "class Example\n"
            . "{\n"
            . "    public function value(): string\n"
            . "    {\n"
            . "        return \"magic_value\";\n"
            . "    }\n"
            . "}\n";
        try {
            self::assertNotFalse(file_put_contents($directory . '/sample.php', $contents));
            self::assertTrue(chdir($directory));
            $application = new ApplicationFactory()->build();
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            self::assertSame(1, $application->doRun(new ArgvInput(['disenchant', $command, ...$options]), $output));
            self::assertSame($contents, file_get_contents($directory . '/sample.php'));
        } finally {
            chdir($original);
            @unlink($directory . '/sample.php');
            @rmdir($directory);
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function checkFixCases(): array
    {
        return [
            'check reports changes' => ['check', ['sample.php']],
            'fix dry-run reports changes' => ['fix', ['--dry-run', 'sample.php']],
        ];
    }

    public function testDetectRejectsInvalidFormatOption(): void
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
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            self::assertSame(2, $application->doRun(
                new ArgvInput(['disenchant', 'detect', '--format=xml', 'sample.php']),
                $output,
            ));
        } finally {
            chdir($original);
            @unlink($directory . '/sample.php');
            @rmdir($directory);
        }
    }

    public function testCheckPreservesConfiguredJsonFormatWithSyntaxVerification(): void
    {
        $original = getcwd();
        self::assertIsString($original);
        $directory = sys_get_temp_dir() . '/disenchant-factory-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertNotFalse(file_put_contents(
                $directory . '/disenchant.json',
                '{"version":1,"output":{"format":"json"},"verification":{"syntax":true}}',
            ));
            self::assertNotFalse(file_put_contents(
                $directory . '/sample.php',
                "<?php\nclass Example {\n    public function value(): string {\n"
                . "        return \"magic_value\";\n    }\n}\n",
            ));
            self::assertTrue(chdir($directory));
            $application = new ApplicationFactory()->build();
            $actual = '';
            $output = $this->createMock(ConsoleOutputInterface::class);
            $output->method('writeln')->willReturnCallback(static function (string $message) use (&$actual): void {
                $actual = $message;
            });
            $output->method('getErrorOutput')->willReturn(new BufferedOutput());
            $exit = $application->doRun(new ArgvInput(['disenchant', 'check', 'sample.php']), $output);
            self::assertContains($exit, [0, 1]);
            self::assertStringContainsString('"status"', $actual);
            self::assertStringNotContainsString('check: ', $actual);
        } finally {
            chdir($original);
            @unlink($directory . '/disenchant.json');
            @unlink($directory . '/sample.php');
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
