<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

final class ConfigurationOutput implements ConfigurationOutputInterface
{
    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $resolved
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, string}
     */
    public function apply(array $resolved, ?string $override): array
    {
        $output = $resolved['values']['output'] ?? null;
        if (!is_array($output)) {
            throw new InvalidArgumentException('Invalid output configuration.');
        }
        $format = $this->format($output, $override);
        if ($override !== null) {
            $output['format'] = $format;
            $resolved['values']['output'] = $output;
            $resolved['origins']['output.format'] = 'cli';
        }
        return [$resolved, $format];
    }

    /** @param array<mixed> $output */
    private function format(array $output, ?string $override): string
    {
        $format = $override ?? ($output['format'] ?? null);
        if (!OutputFormat::isValid($format)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        return $format;
    }
}
