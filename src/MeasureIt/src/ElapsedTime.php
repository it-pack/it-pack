<?php

declare(strict_types=1);

namespace ItPack\MeasureIt;

/** Exact decimal conversions for the power-of-ten elapsed-time catalog. */
final class ElapsedTime
{
    public const NANOSECOND = 'http://qudt.org/vocab/unit/NanoSEC';
    public const MICROSECOND = 'http://qudt.org/vocab/unit/MicroSEC';
    public const MILLISECOND = 'http://qudt.org/vocab/unit/MilliSEC';
    public const SECOND = 'http://qudt.org/vocab/unit/SEC';

    private const DIMENSION = 'http://qudt.org/schema/qudt/hasDimensionVector';
    private const MULTIPLIER = 'http://qudt.org/schema/qudt/conversionMultiplier';
    private const OFFSET = 'http://qudt.org/schema/qudt/conversionOffset';

    /** @param array<string, mixed>|null $catalog */
    public function __construct(private ?array $catalog = null)
    {
        $this->catalog ??= require __DIR__ . '/../generated/time-catalog.php';
    }

    public function fromNanoseconds(int $nanoseconds, string $toUnit): string
    {
        return $this->convert((string) $nanoseconds, self::NANOSECOND, $toUnit);
    }

    /** Convert an exact decimal string, returning a canonical exact decimal string. */
    public function convert(string $value, string $fromUnit, string $toUnit): string
    {
        $from = $this->definition($fromUnit);
        $to = $this->definition($toUnit);
        if (isset($from[self::OFFSET]) || isset($to[self::OFFSET])) {
            throw new \UnexpectedValueException('Offset conversions are not supported.');
        }
        $fromDimension = $this->singleValue($from, self::DIMENSION, $fromUnit);
        $toDimension = $this->singleValue($to, self::DIMENSION, $toUnit);
        if ($fromDimension !== $toDimension) {
            throw new \DomainException('Incompatible unit dimensions.');
        }

        $shift = $this->powerOfTen($this->singleValue($from, self::MULTIPLIER, $fromUnit))
            - $this->powerOfTen($this->singleValue($to, self::MULTIPLIER, $toUnit));
        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', $value, $parts)) {
            throw new \InvalidArgumentException('Value must be a decimal string.');
        }

        $fraction = $parts[3] ?? '';
        $digits = $parts[2] . $fraction;
        $point = strlen($parts[2]) + $shift;
        if ($point <= 0) {
            $result = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $result = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $result = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        [$integer, $decimal] = array_pad(explode('.', $result, 2), 2, '');
        $integer = ltrim($integer, '0') ?: '0';
        $decimal = rtrim($decimal, '0');
        $result = $integer . ($decimal === '' ? '' : '.' . $decimal);

        return $parts[1] === '-' && $result !== '0' ? '-' . $result : $result;
    }

    /** @return array<string, mixed> */
    private function definition(string $unit): array
    {
        return $this->catalog['units'][$unit] ?? throw new \OutOfBoundsException('Unknown unit: ' . $unit);
    }

    /** @param array<string, mixed> $unit */
    private function singleValue(array $unit, string $predicate, string $iri): string
    {
        $values = $unit[$predicate] ?? [];
        if (count($values) !== 1 || !isset($values[0]['value'])) {
            throw new \UnexpectedValueException('Missing or ambiguous conversion data for ' . $iri . ': ' . $predicate);
        }

        return $values[0]['value'];
    }

    private function powerOfTen(string $literal): int
    {
        if (!preg_match('/^\+?(\d+)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/D', $literal, $parts)) {
            throw new \UnexpectedValueException('Unsupported conversion multiplier: ' . $literal);
        }
        $fraction = $parts[2] ?? '';
        $digits = ltrim($parts[1] . $fraction, '0');
        if (!preg_match('/^10*$/D', $digits)) {
            throw new \UnexpectedValueException('Only power-of-ten multipliers are supported: ' . $literal);
        }
        $exponent = (int) ($parts[3] ?? '0');
        if (abs($exponent) > 1000) {
            throw new \UnexpectedValueException('Conversion exponent is out of range.');
        }

        return strlen($digits) - 1 - strlen($fraction) + $exponent;
    }
}
