<?php

declare(strict_types=1);

namespace ItPack\MeasureIt\Adapter\RunIt;

use InvalidArgumentException;

/** Resolves a RunIt normalized duration without rewriting its payload or numeric value. */
final class SerializedMeasurementAdapter
{
    /**
     * @param array<string, mixed> $payload RunIt Measurement::normalize() output
     * @return array{payload: array<string, mixed>, unitIri: string}
     */
    public function adapt(array $payload): array
    {
        $value = $payload['value'] ?? null;
        if (($payload['kind'] ?? null) !== 'duration'
            || ($payload['unit'] ?? null) !== 'milliseconds'
            || (!is_int($value) && !is_float($value))
            || (is_float($value) && !is_finite($value))) {
            throw new InvalidArgumentException('Expected a finite RunIt duration in milliseconds.');
        }

        return [
            'payload' => $payload,
            'unitIri' => 'http://qudt.org/vocab/unit/MilliSEC',
        ];
    }
}
