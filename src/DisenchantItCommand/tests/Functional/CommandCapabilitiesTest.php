<?php

declare(strict_types=1);

namespace Tests\Functional;

use Closure;
use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\Contract\Command\ArgumentInterface;
use ItPack\CommandIt\Contract\Command\OptionInterface;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandCapabilitiesTest extends TestCase
{
    public function testFormatRecognitionMatchesSchema(): void
    {
        $contents = file_get_contents(__DIR__ . '/../../schema/configuration.schema.json');
        self::assertIsString($contents);
        $schema = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);
        self::assertIsArray($schema['properties']);
        self::assertIsArray($schema['properties']['output']);
        self::assertIsArray($schema['properties']['output']['properties']);
        self::assertIsArray($schema['properties']['output']['properties']['format']);
        $formats = $schema['properties']['output']['properties']['format']['enum'];
        self::assertIsArray($formats);
        self::assertEqualsCanonicalizing(['text', 'json'], $formats);
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'text' => ['text'];
        yield 'json' => ['json'];
    }

    #[DataProvider('formats')]
    #[CodeceptionDataProvider('formats')]
    public function testFormatIsAccepted(string $format): void
    {
        self::assertTrue(OutputFormat::isValid($format));
        self::assertSame($format, new Request(CommandName::Detect, format: $format)->format);
    }

    /** @return iterable<string, array{CommandName, string}> */
    public static function capabilities(): iterable
    {
        foreach (CommandName::cases() as $name) {
            foreach (['format', 'paths', 'exclude', 'dry-run'] as $field) {
                yield $name->value . ' ' . $field => [$name, $field];
            }
        }
    }

    #[DataProvider('capabilities')]
    #[CodeceptionDataProvider('capabilities')]
    public function testRegistrationAndRequestCapabilitiesAgree(CommandName $name, string $field): void
    {
        $bus = CommandItFactory::create();
        new Registration(
            new CommandDefinitionBuilder(),
            static fn (
                CommandName              $command,
                Closure|UseCaseInterface $useCase,
            ): Handler => new Handler($command, $useCase),
        )->register(
            $bus->registry(),
            $name,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        $definition = $bus->registry()->definition($name->value);
        $options = array_map(
            static fn (OptionInterface $option): string => $option->name()->toString(),
            $definition->options(),
        );
        $arguments = array_map(
            static fn (ArgumentInterface $argument): string => $argument->name()->toString(),
            $definition->arguments(),
        );

        $registered = in_array($field, $field === 'paths' ? $arguments : $options, true);
        try {
            match ($field) {
                'format' => new Request($name, format: 'json'),
                'paths' => new Request($name, paths: []),
                'exclude' => new Request($name, excludes: []),
                'dry-run' => new Request($name, dryRun: false),
                default => self::fail('Unknown capability.'),
            };
            $accepted = true;
        } catch (InvalidArgumentException) {
            $accepted = false;
        }
        self::assertSame($registered, $accepted, $name->value . ': ' . $field);
    }
}
