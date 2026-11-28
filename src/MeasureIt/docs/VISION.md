# MeasureIt vision

MeasureIt is a standalone PHP SDK for identifying, representing, comparing, and converting measured quantities. Its first consumer is RunIt, starting with elapsed time for SRE and observability.

## Domain boundary

| Concept | Example | Owner |
| --- | --- | --- |
| Quantity kind | Time | MeasureIt |
| Quantity dimension | Time to the first power | MeasureIt |
| Unit | Nanosecond, millisecond, second | MeasureIt |
| Business or reporting dimension | Service, region, country, business unit | SeeIt |
| Indicator | Fraction of eligible requests completed within 250 ms | SeeIt |

A duration carries a unit and can carry an explicit quantity kind. SeeIt defines the eligible population, reporting dimensions, windows, and indicators. RunIt's artifact kind describes the role of a measurement in an execution.

[Wikidata's quantity dimension (Q19110)](https://www.wikidata.org/wiki/Q19110) is a general reference for the metrology sense. [QUDT](https://www.qudt.org/catalog/qudt-catalog.html) supplies the measurement vocabulary. W3C [RDF Data Cube](https://www.w3.org/TR/vocab-data-cube/) supplies `qb:DimensionProperty` as a reference for SeeIt's reporting dimensions. At the boundary, a published observation can carry a QUDT unit IRI via `sdmx-attribute:unitMeasure`. MeasureIt can normalize latency to seconds, and SeeIt can publish it alongside service and region.

## Catalog and behavior

The long-term catalog covers the published QUDT release, including units, quantity kinds, dimension vectors, datatypes, relationships, and conversion metadata. Retain the source graphs for statements that have yet to get typed PHP access. Use source IRIs as identities and PHP names and symbols for convenience. Explicit providers can contribute custom catalogs.

Start with multiplicative elapsed-time conversion. Information units can then exercise decimal and binary prefixes, and temperature can exercise offset semantics. Later, one litre of heating oil can exercise the boundary between a unit conversion and a domain calculation with a sourced factor.
