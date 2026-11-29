# Initial design

## PHP and QUDT generation

Start with one Composer package with a hand-written SDK, generated catalog data, and maintainer build tooling. The SDK should load its bundled catalog in plain PHP.

1. Pin a [QUDT release](https://www.qudt.org/catalog/qudt-catalog.html) and record input graph IRIs and hashes. Start with a checked-in elapsed-time fixture with source provenance.
2. Preserve term IRIs, graph provenance, relationships, and the RDF lexical forms and datatypes of coefficients.
3. Generate deterministic PHP records and indexes. Sort keys and emitted relations. Look up definitions by IRI and surface ambiguity in symbol lookup.
4. Use immutable definitions and IRI-backed IDs. Generate constants for autocomplete and reserve enums for closed SDK concepts. Model QUDT datatype definitions independently of their optional PHP codecs.

Evaluate [API Platform Schema Generator](https://github.com/api-platform/schema-generator) as build tooling for a small datatype scaffolding spike, including custom attributes for RDF metadata. Use a QUDT-aware projection for vocabulary instances and relation indexes. Accept custom catalog providers explicitly. If downstream apps need automatic registration, evaluate a build-time manifest inspired by [Tempest discovery](https://tempestphp.com/3.x/essentials/discovery) or leveraging Tempest discovery via an respective adapter.

## Elapsed-time proof of concept

Generate nanoseconds, microseconds, milliseconds, and seconds from the pinned QUDT data. Take integer elapsed nanoseconds from a monotonic clock, retain decimal coefficients as strings, and use exact arithmetic for supported conversions. The arithmetic implementation remains open. Reject incompatible units, missing conversion data, and unsupported modes explicitly. Quantity dimension is one compatibility check. Quantity-kind semantics can add further constraints.

For existing [RunIt artifacts](https://github.com/it-pack/run-it/blob/main/src/Domain/Measurement/Measurement.php), use a downstream adapter to map published duration labels to QUDT IRIs. Existing float payloads carry their original precision. Test the integer clock path separately and preserve RunIt's serialized payload during the proof of concept.

## GitHub Actions acceptance criteria

- Regenerate the time catalog from the pinned fixture and fail on a generated diff.
- Verify the exact round trip from `250_000_000 ns` through `250 ms` and `0.25 s` back to the original value.
- Verify that an existing RunIt duration artifact with the `milliseconds` label resolves correctly and retains its serialized payload.
- Verify explicit failures for incompatible units and missing conversion data.

Then exercise the SeeIt handoff with a latency indicator over mixed-unit observations, including an observation exactly at the inclusive `250 ms` threshold.
