<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Dispatch;

use Closure;
use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\CommandIt\Domain\Argument;
use ItPack\CommandIt\Domain\Option;
use ItPack\CommandIt\Domain\ValueObject\ArgumentName;
use ItPack\CommandIt\Domain\ValueObject\OptionName;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;

final readonly class Registration implements RegistrationInterface
{
    /** @param Closure(CommandName, (Closure(RequestInterface): ResultInterface)|UseCaseInterface): Handler $handlerFactory */
    public function __construct(
        private CommandDefinitionBuilder $builder,
        private Closure $handlerFactory,
    ) {
    }

    /** @param (Closure(RequestInterface): ResultInterface)|UseCaseInterface $useCase */
    public function register(
        CommandRegistryInterface $registry,
        CommandName $name,
        Closure|UseCaseInterface $useCase,
    ): void {
        $builder = $this->builder->name($name->value);
        if ($name->supportsConfig()) {
            $builder = $builder->option(
                new Option(
                    OptionName::fromString('config'),
                    description: 'Configuration file',
                ),
            );
        }
        if ($name->supportsDirectory()) {
            $builder = $builder->argument(
                new Argument(ArgumentName::fromString('dir'), description: 'Destination directory'),
            );
        }
        if ($name->supportsFormat()) {
            $builder = $builder->option(
                new Option(OptionName::fromString('format'), description: 'Output format: text or json'),
            );
        }
        $builder = $this->addPathOptions($builder, $name);
        if ($name->supportsDryRun()) {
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

    private function addPathOptions(CommandDefinitionBuilder $builder, CommandName $name): CommandDefinitionBuilder
    {
        if ($name->supportsPaths()) {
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
        return $builder;
    }
}
