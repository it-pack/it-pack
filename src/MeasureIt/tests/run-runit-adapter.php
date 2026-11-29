<?php

declare(strict_types=1);

use ItPack\MeasureIt\Adapter\RunIt\SerializedMeasurementAdapter;
use ItPack\RunIt\Domain\Execution\ExecutionId;
use ItPack\RunIt\Domain\Measurement\Measurement;
use ItPack\RunIt\Domain\Measurement\MeasurementName;
use ItPack\RunIt\Domain\Shared\Instant;

require_once __DIR__ . '/../src/Adapter/RunIt/SerializedMeasurementAdapter.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'ItPack\\RunIt\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../RunIt/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$measurement = Measurement::duration(
    MeasurementName::fromString('latency'),
    ExecutionId::fromString('exec-1'),
    0.12345678901234566,
    instant: Instant::of(1000),
);
$payload = $measurement->normalize();
$serialized = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
$adapter = new SerializedMeasurementAdapter();
$result = $adapter->adapt($payload);
if ($result['unitIri'] !== 'http://qudt.org/vocab/unit/MilliSEC'
    || $result['payload'] !== $payload
    || $result['payload']['value'] !== $measurement->value()
    || json_encode($result['payload'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) !== $serialized) {
    throw new RuntimeException('RunIt duration payload or unit was not preserved.');
}

foreach ([
    ['kind' => 'duration', 'unit' => 'seconds', 'value' => 1.0],
    ['kind' => 'gauge', 'unit' => 'milliseconds', 'value' => 1.0],
    ['kind' => 'duration', 'unit' => 'milliseconds', 'value' => '1'],
    ['kind' => 'duration', 'unit' => 'milliseconds', 'value' => INF],
] as $invalid) {
    try {
        $adapter->adapt($invalid);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Invalid RunIt payload was accepted.');
}

fwrite(STDOUT, "RunIt adapter tests passed.\n");
