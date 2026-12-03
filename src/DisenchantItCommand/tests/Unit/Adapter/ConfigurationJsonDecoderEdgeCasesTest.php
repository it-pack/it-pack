<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use ValueError;

#[CoversClass(ConfigurationJsonDecoder::class)]
final class ConfigurationJsonDecoderEdgeCasesTest extends TestCase
{
    public function testJsonDecodeExceptionIsConvertedToValueError(): void
    {
        $decoder = new ConfigurationJsonDecoder(new Validator());
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $decoder->decode('{"version":1');
    }

    public function testDecodedNotStdClassThrowsValueError(): void
    {
        $decoder = new ConfigurationJsonDecoder(new Validator());
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $decoder->decode('["not", "an", "object"]');
    }

    public function testValidatorFailureThrowsValueError(): void
    {
        $validator = $this->createMock(Validator::class);
        $validator->method('validate')->willReturn(999);
        $decoder = new ConfigurationJsonDecoder($validator);
        $this->expectException(ValueError::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $decoder->decode('{"version":1}');
    }

    public function testDecodeReturnsStdClass(): void
    {
        $decoder = new ConfigurationJsonDecoder(new Validator());
        $result = $decoder->decode('{"version":1,"paths":["src"]}');
        self::assertInstanceOf(stdClass::class, $result);
        self::assertSame(1, $result->version);
    }
}

#[CoversClass(ConfigurationResolver::class)]
final class ConfigurationResolverEdgeCasesTest extends TestCase
{
    /** @return MockObject&ConfigurationJsonDecoderInterface */
    private function decoder(): MockObject
    {
        return $this->createMock(ConfigurationJsonDecoderInterface::class);
    }

    /** @return MockObject&ConfigurationDocumentFactoryInterface */
    private function factory(): MockObject
    {
        return $this->createMock(ConfigurationDocumentFactoryInterface::class);
    }

    /** @return MockObject&ConfigurationPipelineInterface */
    private function pipeline(): MockObject
    {
        return $this->createMock(ConfigurationPipelineInterface::class);
    }

    public function testMissingExplicitFileThrowsRuntimeException(): void
    {
        $decoder = $this->decoder();
        $decoder->expects($this->never())->method('decode');
        $pipeline = $this->pipeline();
        $pipeline->expects($this->never())->method('run');
        $resolver = new ConfigurationResolver($decoder, $this->factory(), $pipeline);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $resolver->resolve(sys_get_temp_dir(), 'missing-' . bin2hex(random_bytes(8)) . '.json');
    }

    public function testLoadFileNonStringKeyThrowsInvalidArgumentException(): void
    {
        $temporary = sys_get_temp_dir() . '/config-' . bin2hex(random_bytes(8)) . '.json';
        try {
            file_put_contents($temporary, '{"version":1,"1":2}');
            $decoder = $this->decoder();
            $decoder->expects($this->once())->method('decode')->with('{"version":1,"1":2}')
                ->willReturn((object) ['version' => 1, '1' => 2]);
            $pipeline = $this->pipeline();
            $pipeline->expects($this->never())->method('run');
            $resolver = new ConfigurationResolver($decoder, $this->factory(), $pipeline);
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Invalid configuration.');
            $resolver->resolve(sys_get_temp_dir(), basename($temporary));
        } finally {
            @unlink($temporary);
        }
    }
}
