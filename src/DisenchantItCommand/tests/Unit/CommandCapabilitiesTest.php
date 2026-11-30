<?php

declare(strict_types=1);

namespace Tests\Unit;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\Contract\Command\ArgumentInterface;
use ItPack\CommandIt\Contract\Command\OptionInterface;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\Handler;
use ItPack\DisenchantItCommand\Command\OutputFormat;
use ItPack\DisenchantItCommand\Command\Registration;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\UseCaseInterface;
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
        foreach ($formats as $format) {
            self::assertIsString($format);
            self::assertTrue(OutputFormat::isValid($format));
            self::assertSame($format, new Request(CommandName::Detect, format: $format)->format);
        }
    }

    public function testRegistrationAndRequestCapabilitiesAgree(): void
    {
        foreach (CommandName::cases() as $name) {
            $bus = CommandItFactory::create();
            new Registration(
                new CommandDefinitionBuilder(),
                static fn (
                    CommandName $command,
                    Closure|UseCaseInterface $useCase,
                ): Handler => new Handler($command, $useCase),
            )->register(
                $bus->registry(),
                $name,
                static fn (Request $request): Result => new Result($request->command, Status::Success, true),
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

            foreach (
                [
                    ['format',
                        in_array('format', $options, true),
                        static fn (): Request => new Request($name, format: 'json'),
                    ],
                    ['paths',
                        in_array('paths', $arguments, true),
                        static fn (): Request => new Request($name, paths: []),
                    ],
                    ['exclude',
                        in_array('exclude', $options, true),
                        static fn (): Request => new Request($name, excludes: []),
                    ],
                    ['dry-run',
                        in_array('dry-run', $options, true),
                        static fn (): Request => new Request($name, dryRun: false),
                    ],
                ] as [$field, $registered, $construct]
            ) {
                try {
                    $construct();
                    $accepted = true;
                } catch (InvalidArgumentException) {
                    $accepted = false;
                }
                self::assertSame($registered, $accepted, $name->value . ': ' . $field);
            }
        }
    }
}
