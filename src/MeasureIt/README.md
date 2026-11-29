# MeasureIt

MeasureIt is a standalone PHP SDK in development for working with quantities, units, dimensions, datatypes, and conversions from [QUDT](https://www.qudt.org/catalog/qudt-catalog.html).

The first proof of concept uses RunIt elapsed durations to verify exact conversions between nanoseconds, microseconds, milliseconds, and seconds. MeasureIt handles the meaning and conversion of measured quantities. SeeIt builds on them to define indicators and work with business and reporting dimensions.

- [Vision](docs/VISION.md)
- [Initial design](docs/DESIGN.md)

## Elapsed-time spike

The standalone PHP API requires `src/ElapsedTime.php` and returns exact decimal
strings. Clock readings enter as integer nanoseconds; `convert()` accepts decimal
strings and unit IRIs. Only multiplicative powers of ten are supported. Unknown
units, incompatible dimensions, missing or ambiguous metadata, offsets, and other
multipliers fail explicitly. This is not a general QUDT conversion engine.

```php
require 'src/ElapsedTime.php';

use ItPack\MeasureIt\ElapsedTime;

$time = new ElapsedTime();
$milliseconds = $time->fromNanoseconds(250_000_000, ElapsedTime::MILLISECOND); // '250'
$seconds = $time->convert($milliseconds, ElapsedTime::MILLISECOND, ElapsedTime::SECOND); // '0.25'
```

The RunIt adapter accepts a normalized duration artifact and returns its original
payload unchanged alongside the resolved unit IRI. Its floating-point value is
not made exact retroactively. Its integration test uses the sibling RunIt source;
the adapter itself has no RunIt runtime dependency.

From this directory, with PHP 8.5 and Python 3 available:

```sh
python3 -m pip install 'rdflib==7.6.0'
python3 tools/generate-time-catalog.py
python3 tools/generate-time-catalog.py --check
php tests/run.php
```

RDFLib is a generation-only dependency. The checked-in QUDT graphs, not a
network service, are the generation input. The generator records source graph
IRIs and hashes. RDFLib's numeric parsing can alter lexical spelling even with
normalization disabled, so numeric tokens require special care during generation.
The generator intercepts the pinned RDFLib Turtle parser's numeric tokens before
conversion; this private-parser hook is a spike tradeoff and must be revalidated
when upgrading RDFLib.

The four units share QUDT's Time dimension vector, but have different additional
quantity-kind links. Their decimal multipliers are `0.000000001`, `0.000001`,
`0.001`, and `1.0`; the corresponding scientific literals are `xsd:double`,
not `xsd:decimal`. None of the four unit definitions states an offset. This
spike checks dimensions, not the full semantics of quantity kinds.
