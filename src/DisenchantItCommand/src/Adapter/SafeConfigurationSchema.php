<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Exception;
use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ValidationResultInterface;
use ItPack\ConfigureIt\ValueObject\ValidationResult;
use Throwable;

final readonly class SafeConfigurationSchema implements ConfigurationSchemaInterface
{
    public function __construct(private ConfigurationSchemaInterface $inner)
    {
    }

    public function name(): string
    {
        return 'command-schema';
    }

    public function validate(ConfigurationGraphInterface $graph): ValidationResultInterface
    {
        try {
            $valid = $this->inner->validate($graph)->valid();
        } catch (Throwable) {
            throw new Exception('Configuration validation failed.');
        }
        if (!$valid) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return new ValidationResult(true);
    }

}
