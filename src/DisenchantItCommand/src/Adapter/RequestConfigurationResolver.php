<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use Throwable;

/** Caches one request's configuration, including a failed resolution. */
final class RequestConfigurationResolver implements ConfigurationResolverInterface
{
    private bool $resolved = false;

    /** @var array{values: array<string, mixed>, origins: array<string, string>} */
    private array $configuration;

    private ?Throwable $failure = null;

    public function __construct(private readonly ConfigurationResolverInterface $resolver)
    {
    }

    public function resolve(
        string $directory,
        ?string $file,
        array $environment = [],
        ?array $paths = null,
        ?array $excludes = null,
    ): array {
        if (!$this->resolved) {
            $this->resolved = true;
            try {
                $this->configuration = $this->resolver->resolve($directory, $file, $environment, $paths, $excludes);
            } catch (Throwable $failure) {
                $this->failure = $failure;
            }
        }
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }
        return $this->configuration;
    }
}
