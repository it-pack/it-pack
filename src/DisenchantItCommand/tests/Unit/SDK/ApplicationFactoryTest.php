<?php

declare(strict_types=1);

namespace Tests\Unit\SDK;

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
}
