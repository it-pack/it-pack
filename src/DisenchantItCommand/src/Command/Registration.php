<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use Closure;
use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\CommandIt\Domain\Argument;
use ItPack\CommandIt\Domain\Option;
use ItPack\CommandIt\Domain\ValueObject\ArgumentName;
use ItPack\CommandIt\Domain\ValueObject\OptionName;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;

final readonly class Registration implements RegistrationInterface
{
    /** @param Closure(CommandName, (Closure(Request): Result)|UseCaseInterface): Handler $handlerFactory */
    public function __construct(
        private CommandDefinitionBuilder $builder,
        private Closure $handlerFactory,
    ) {
    }

    /** @param (Closure(Request): Result)|UseCaseInterface $useCase */
    public function register(CommandRegistryInterface $registry, CommandName $name, Closure|UseCaseInterface $useCase): void
    {
        $builder = $this->builder
            ->name($name->value)
            ->option(
                new Option(
                    OptionName::fromString('config'),
                    description: 'Configuration file',
                ),
            );
        if (in_array($name, [CommandName::Detect, CommandName::ConfigValidate, CommandName::ConfigExplain], true)) {
            $builder = $builder->option(
                new Option(OptionName::fromString('format'), description: 'Output format: text or json'),
            );
        }
        if (in_array(
            $name,
            [
                CommandName::Detect,
                CommandName::Check,
                CommandName::Fix],
            true,
        )) {
            $builder = $builder
                ->argument(
                    new Argument(
                        ArgumentName::fromString('paths'),
                        description: 'Source paths',
                    ),
                );
            $builder = $builder
                ->option(
                    new Option(
                        OptionName::fromString('exclude'),
                        description: 'Exclude paths',
                        type: 'string[]',
                    ),
                );
        }
        if ($name === CommandName::Fix) {
            $builder = $builder->option(
                new Option(
                    OptionName::fromString('dry-run'),
                    description: 'Preview changes',
                    type: 'bool',
                ),
            );
        }
        $definition = $builder->build();
        $registry->register(
            $definition,
            fn (): Handler => ($this->handlerFactory)($name, $useCase),
        );
    }
}
