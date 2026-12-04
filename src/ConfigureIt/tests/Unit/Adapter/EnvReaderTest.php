<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\ConfigureIt\Adapter\EnvLoader;
use ItPack\ConfigureIt\Adapter\EnvReader;
use ItPack\ConfigureIt\Exception\ReadException;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;

class EnvReaderTest extends Unit
{
    public function testPrecedenceEmptyValuesAndLosslessTransport(): void
    {
        $env = $_ENV;
        $server = $_SERVER;
        $previous = getenv('CFG_PROCESS_TEST');
        try {
            $_ENV = ['CFG_FIRST' => "  value\nINJECTED=yes\r\n ", 'CFG_EMPTY' => ''];
            $_SERVER = ['CFG_FIRST' => 'server', 'CFG_EMPTY' => 'fallback', 'CFG_SERVER' => 'server'];
            putenv('CFG_PROCESS_TEST=process');
            $names = ['CFG_FIRST', 'CFG_EMPTY', 'CFG_SERVER', 'CFG_PROCESS_TEST', 'CFG_ABSENT'];
            $raw = new EnvReader($names)->read(new ConfigurationResource('env://environment', Format::ENV));
            self::assertSame([
                'CFG_FIRST' => "  value\nINJECTED=yes\r\n ",
                'CFG_EMPTY' => '',
                'CFG_SERVER' => 'server',
                'CFG_PROCESS_TEST' => 'process',
            ], new EnvLoader()->load($raw)->toArray());
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            false === $previous ? putenv('CFG_PROCESS_TEST') : putenv('CFG_PROCESS_TEST=' . $previous);
        }
    }

    public function testUnrestrictedEnumerationAndAllowlistIsolation(): void
    {
        $env = $_ENV;
        $server = $_SERVER;
        $previous = getenv('CFG_PROCESS_TEST');
        try {
            $_ENV = ['CFG_ENV' => 'env', 'CFG_IGNORED' => ['sensitive']];
            $_SERVER = ['CFG_SERVER' => 'server'];
            putenv('CFG_PROCESS_TEST=process');
            $resource = new ConfigurationResource('env://environment', Format::ENV);
            $allowed = new EnvReader(['CFG_ENV'])->read($resource);
            self::assertSame(['CFG_ENV' => 'env'], new EnvLoader()->load($allowed)->toArray());
            unset($_ENV['CFG_IGNORED']);
            $all = new EnvLoader()->load(new EnvReader()->read($resource))->toArray();
            self::assertSame('env', $all['CFG_ENV']);
            self::assertSame('server', $all['CFG_SERVER']);
            self::assertSame('process', $all['CFG_PROCESS_TEST']);
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            false === $previous ? putenv('CFG_PROCESS_TEST') : putenv('CFG_PROCESS_TEST=' . $previous);
        }
    }

    public function testNonStringValueFailsWithoutDisclosure(): void
    {
        $env = $_ENV;
        try {
            $_ENV['CFG_SECRET'] = ['secret-value'];
            $this->expectException(ReadException::class);
            $this->expectExceptionMessage('Environment variable has a non-string value.');
            new EnvReader(['CFG_SECRET'])->read(new ConfigurationResource('env://environment', Format::ENV));
        } finally {
            $_ENV = $env;
        }
    }

    public function testUnrestrictedEnumerationSkipsNonStringServerEntries(): void
    {
        $env = $_ENV;
        $server = $_SERVER;
        $previous = getenv('CFG_PROCESS_TEST');
        try {
            $_ENV = ['CFG_ENV' => 'env'];
            $_SERVER = [
                'CFG_SERVER' => 'server',
                'argv' => ['disenchant', 'detect'],
                'argc' => 2,
                'REQUEST_TIME' => 1234567890,
                'REQUEST_TIME_FLOAT' => 1234567890.123,
            ];
            putenv('CFG_PROCESS_TEST=process');
            $resource = new ConfigurationResource('env://environment', Format::ENV);
            $all = new EnvLoader()->load(new EnvReader()->read($resource))->toArray();
            self::assertSame('env', $all['CFG_ENV']);
            self::assertSame('server', $all['CFG_SERVER']);
            self::assertSame('process', $all['CFG_PROCESS_TEST']);
            self::assertArrayNotHasKey('argv', $all);
            self::assertArrayNotHasKey('argc', $all);
            self::assertArrayNotHasKey('REQUEST_TIME', $all);
            self::assertArrayNotHasKey('REQUEST_TIME_FLOAT', $all);
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            false === $previous ? putenv('CFG_PROCESS_TEST') : putenv('CFG_PROCESS_TEST=' . $previous);
        }
    }

    public function testServerValuePrecedesProcessValue(): void
    {
        $env = $_ENV;
        $server = $_SERVER;
        $previous = getenv('CFG_PROCESS_TEST');
        try {
            unset($_ENV['CFG_PROCESS_TEST']);
            $_SERVER['CFG_PROCESS_TEST'] = '';
            putenv('CFG_PROCESS_TEST=process');
            $raw = new EnvReader(['CFG_PROCESS_TEST'])->read(new ConfigurationResource('env://environment', Format::ENV));
            self::assertSame(['CFG_PROCESS_TEST' => ''], new EnvLoader()->load($raw)->toArray());
        } finally {
            $_ENV = $env;
            $_SERVER = $server;
            false === $previous ? putenv('CFG_PROCESS_TEST') : putenv('CFG_PROCESS_TEST=' . $previous);
        }
    }

    public function testRejectsOtherResources(): void
    {
        $this->expectException(ReadException::class);
        new EnvReader()->read(new ConfigurationResource('x', Format::JSON));
    }
}
