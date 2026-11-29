<?php

declare(strict_types=1);

use ItPack\MeasureIt\ElapsedTime;

require __DIR__ . '/../src/ElapsedTime.php';

function same(string $expected, string $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("Expected {$expected}, got {$actual}");
    }
}

function fails(string $exception, callable $operation): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $exception) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Expected ' . $exception);
}

$time = new ElapsedTime();
$ms = $time->fromNanoseconds(250_000_000, ElapsedTime::MILLISECOND);
$seconds = $time->convert($ms, ElapsedTime::MILLISECOND, ElapsedTime::SECOND);
same('250', $ms);
same('0.25', $seconds);
same('250000000', $time->convert($seconds, ElapsedTime::SECOND, ElapsedTime::NANOSECOND));
same('0.001', $time->fromNanoseconds(1, ElapsedTime::MICROSECOND));
same('-1.5', $time->convert('-1500', ElapsedTime::MILLISECOND, ElapsedTime::SECOND));
same('9223372036854775807000000000', $time->convert('9223372036854775807', ElapsedTime::SECOND, ElapsedTime::NANOSECOND));

$catalog = require __DIR__ . '/../generated/time-catalog.php';
$dimension = 'http://qudt.org/schema/qudt/hasDimensionVector';
$multiplier = 'http://qudt.org/schema/qudt/conversionMultiplier';
$scientific = 'http://qudt.org/schema/qudt/conversionMultiplierSN';
$timeKind = 'http://qudt.org/vocab/quantitykind/Time';
$timeDimension = 'http://qudt.org/vocab/dimensionvector/A0E0L0I0M0H0T1D0';
same($timeDimension, $catalog['quantityKinds'][$timeKind][$dimension][0]['value']);
if (!isset($catalog['dimensionVectors'][$timeDimension], $catalog['graphs']['http://qudt.org/3.5.4/vocab/dimensionvector'])) {
    throw new RuntimeException('Missing linked time dimension or graph provenance.');
}
same('0.000000001', $catalog['units'][ElapsedTime::NANOSECOND][$multiplier][0]['value']);
same('http://www.w3.org/2001/XMLSchema#decimal', $catalog['units'][ElapsedTime::NANOSECOND][$multiplier][0]['datatype']);
same('1.0E-9', $catalog['units'][ElapsedTime::NANOSECOND][$scientific][0]['value']);
same('http://www.w3.org/2001/XMLSchema#double', $catalog['units'][ElapsedTime::NANOSECOND][$scientific][0]['datatype']);
same('0.000001', $catalog['units'][ElapsedTime::MICROSECOND][$multiplier][0]['value']);
same('0.001', $catalog['units'][ElapsedTime::MILLISECOND][$multiplier][0]['value']);
same('1.0', $catalog['units'][ElapsedTime::SECOND][$multiplier][0]['value']);
$incompatible = $catalog;
$incompatible['units'][ElapsedTime::SECOND][$dimension][0]['value'] = 'urn:dimension:length';
fails(DomainException::class, static fn () => (new ElapsedTime($incompatible))->fromNanoseconds(1, ElapsedTime::SECOND));
$missing = $catalog;
unset($missing['units'][ElapsedTime::SECOND][$multiplier]);
fails(UnexpectedValueException::class, static fn () => (new ElapsedTime($missing))->fromNanoseconds(1, ElapsedTime::SECOND));
$offset = $catalog;
$offset['units'][ElapsedTime::SECOND]['http://qudt.org/schema/qudt/conversionOffset'] = [['value' => '0']];
fails(UnexpectedValueException::class, static fn () => (new ElapsedTime($offset))->fromNanoseconds(1, ElapsedTime::SECOND));
$unsupported = $catalog;
$unsupported['units'][ElapsedTime::SECOND][$multiplier][0]['value'] = '1.5';
fails(UnexpectedValueException::class, static fn () => (new ElapsedTime($unsupported))->fromNanoseconds(1, ElapsedTime::SECOND));
fails(OutOfBoundsException::class, static fn () => $time->fromNanoseconds(1, 'urn:unknown'));
fails(InvalidArgumentException::class, static fn () => $time->convert('1e3', ElapsedTime::SECOND, ElapsedTime::MILLISECOND));

require __DIR__ . '/run-runit-adapter.php';
fwrite(STDOUT, "Elapsed-time tests passed.\n");
