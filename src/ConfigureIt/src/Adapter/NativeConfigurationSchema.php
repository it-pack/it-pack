<?php

declare(strict_types=1);

namespace ItPack\ConfigureIt\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Contract\DeclaresScalarTypesInterface;
use ItPack\ConfigureIt\Contract\ProcessorInterface;
use ItPack\ConfigureIt\Contract\SchemaInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ValidationResultFactoryInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ValidationResultInterface;
use ItPack\ConfigureIt\ValueObject\ValidationResult;
use Nette\Schema\Elements\Structure;
use Nette\Schema\Elements\Type;
use Nette\Schema\Schema as Ne;
use Nette\Schema\ValidationException;
use ReflectionClass;
use ReflectionException;

/**
 * Validates a configuration graph against a Nette Schema definition.
 *
 * Isolates the `nette/schema` dependency behind the `ConfigurationSchema` port
 * (ADR-0002). The Core never sees Nette types; vendor exceptions are translated
 * into the domain {@see ValidationResult}.
 *
 * @see docs/architecture/MODEL.md "Configuration Schema"
 */
final readonly class NativeConfigurationSchema implements ConfigurationSchemaInterface, DeclaresScalarTypesInterface
{
    private SchemaInterface $schema;
    public function __construct(
        Ne                                                      $schema,
        private ProcessorInterface                             $processor,
        private ValidationResultFactoryInterface              $resultFactory,
    ) {
        $this->schema = new Schema($schema);
    }

    public function name(): string
    {
        return 'nette-schema';
    }

    public function validate(ConfigurationGraphInterface $graph): ValidationResultInterface
    {
        try {
            $this->processor->process($this->schema, $graph->toArray());
        } catch (ValidationException $e) {
            $issues = [
                ...$this->normalizeErrors($e),
                ...$this->normalizeWarnings($this->processor->getWarnings()),
            ];

            return $this->resultFactory->build(false, $issues);
        }

        $warnings = $this->normalizeWarnings($this->processor->getWarnings());

        // Warnings are non-blocking: a warning-only result is still valid.
        return $this->resultFactory->build(true, $warnings);
    }

    /**
     * Enumerate expected scalar types by introspecting the Nette definition.
     *
     * Walks {@see Structure} shapes recursively and maps {@see Type} elements to
     * the ConfigureIt scalar vocabulary. Nullable scalar types are supported;
     * {@see AnyOf}, other unions and open-ended types are intentionally omitted so the freeze-time
     * {@see \ItPack\ConfigureIt\Core\TypedSnapshot} only validates what is known.
     *
     * @return array<string, string>
     */
    public function scalarTypes(): array
    {
        return $this->walk($this->schema->getAdaptee(), '');
    }

    /**
     * @return array<string, string>
     */
    private function walk(Ne $schema, string $prefix): array
    {
        if ($schema instanceof Structure) {
            /** @var array<string, Ne> $items */
            $items = $this->readPrivate($schema, 'items');
            $map = [];

            foreach ($items as $name => $child) {
                $path = '' === $prefix ? $name : $prefix . '.' . $name;
                $map = [...$map, ...$this->walk($child, $path)];
            }

            return $map;
        }

        if ($schema instanceof Type) {
            if ('' === $prefix) {
                return [];
            }

            /** @var string $type */
            $type = $this->readPrivate($schema, 'type');
            $declared = $this->mapNetteType($type);

            return null === $declared ? [] : [$prefix => $declared];
        }

        return [];
    }

    private function mapNetteType(string $type): ?string
    {
        $nullable = false;
        $types = [];
        foreach (explode('|', $type) as $part) {
            if (str_starts_with($part, '?')) {
                $nullable = true;
                $part = substr($part, 1);
            }
            if ('null' === $part) {
                $nullable = true;
            } else {
                $types[] = $part;
            }
        }

        if (1 !== count($types)) {
            return null;
        }

        $mapped = match ($types[0]) {
            'int', 'integer' => 'int',
            'bool', 'boolean' => 'bool',
            'float' => 'float',
            'string' => 'string',
            'list' => 'list',
            'email', 'unicode' => 'string',
            default => null,
        };

        return null !== $mapped && $nullable ? '?' . $mapped : $mapped;
    }

    /**
     * @return mixed
     */
    private function readPrivate(object $object, string $property): mixed
    {
        $reflection = new ReflectionClass($object);
        do {
            try {
                $prop = $reflection->getProperty($property);
                $prop->setAccessible(true);

                return $prop->getValue($object);
            } catch (ReflectionException) {
                // property not declared on this class; keep walking up the hierarchy
            }
        } while ($reflection = $reflection->getParentClass());

        throw new ReflectionException(
            'Property ' . $property . ' does not exist on ' . $object::class,
        );
    }

    /**
     * @return list<array{path: string, message: string, severity: 'error'|'warning'}>
     */
    private function normalizeErrors(ValidationException $e): array
    {
        $errors = [];

        foreach ($e->getMessageObjects() as $message) {
            $path = implode('.', $message->path);

            $errors[] = [
                'path' => '' !== $path ? $path : '(root)',
                'message' => $message->toString(),
                'severity' => 'error',
            ];
        }

        return $errors;
    }

    /**
     * Nette keeps deprecations/soft-assertions in a separate warning channel,
     * surfaced after processing without aborting resolution.
     *
     * @param list<string> $warnings
     * @return list<array{path: string, message: string, severity: 'error'|'warning'}>
     */
    private function normalizeWarnings(array $warnings): array
    {
        return array_map(
            static fn (string $message): array => [
                'path' => '(root)',
                'message' => $message,
                'severity' => 'warning',
            ],
            $warnings,
        );
    }
}
