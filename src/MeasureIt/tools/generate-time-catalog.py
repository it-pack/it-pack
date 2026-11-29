#!/usr/bin/env python3
"""Generate the elapsed-time catalog from the checked-in QUDT graphs.

Requires rdflib==7.6.0. Run from any directory; pass --check to verify the
checked-in output without changing it.
"""

import argparse
import hashlib
from pathlib import Path
import sys

import rdflib
from rdflib import Graph, Literal, URIRef
from rdflib.namespace import RDF, XSD
from rdflib.plugins.parsers import notation3


ROOT = Path(__file__).resolve().parent.parent
OUTPUT = ROOT / "generated/time-catalog.php"
UNIT_BASE = "http://qudt.org/vocab/unit/"
UNIT_NAMES = ("NanoSEC", "MicroSEC", "MilliSEC", "SEC")
SYMBOL = URIRef("http://qudt.org/schema/qudt/symbol")
SECTIONS = {
    "units": ("unit", [UNIT_BASE + name for name in sorted(UNIT_NAMES)]),
    "quantityKinds": ("quantitykind", ["http://qudt.org/vocab/quantitykind/Time"]),
    "dimensionVectors": ("dimensionvector", ["http://qudt.org/vocab/dimensionvector/A0E0L0I0M0H0T1D0"]),
}


def php(value, indent=0):
    """Render only the catalog's supported scalar and collection types."""
    if value is None:
        return "null"
    if isinstance(value, str):
        return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"
    if isinstance(value, (dict, list)):
        if not value:
            return "[]"
        pad = " " * (indent + 4)
        items = value.items() if isinstance(value, dict) else enumerate(value)
        lines = []
        for key, item in items:
            prefix = php(key) + " => " if isinstance(value, dict) else ""
            lines.append(pad + prefix + php(item, indent + 4) + ",")
        return "[\n" + "\n".join(lines) + "\n" + " " * indent + "]"
    raise TypeError(f"Unsupported catalog value: {type(value)}")


def generate():
    # The Turtle parser converts bare numbers to Python numbers even when
    # normalization is disabled. Intercept their tokens before that conversion.
    rdflib.NORMALIZE_LITERALS = False
    original_node_or_literal = notation3.SinkParser.nodeOrLiteral

    def lexical_node_or_literal(self, argstr, i, res):
        start = self.skipSpace(argstr, i)
        if start >= 0 and argstr[start] in notation3.numberCharsPlus:
            for pattern, datatype in ((notation3.exponent_syntax, XSD.double),
                                      (notation3.decimal_syntax, XSD.decimal),
                                      (notation3.integer_syntax, XSD.integer)):
                match = pattern.match(argstr, start)
                if match:
                    res.append(self._store.newLiteral(match.group(), datatype, None))
                    return match.end()
        return original_node_or_literal(self, argstr, i, res)

    notation3.SinkParser.nodeOrLiteral = lexical_node_or_literal
    try:
        graphs = {
            name: Graph().parse(ROOT / f"docs/qudt/3.5.4/vocab/{name}.ttl", format="turtle")
            for name, _ in SECTIONS.values()
        }
    finally:
        notation3.SinkParser.nodeOrLiteral = original_node_or_literal
    ontology = URIRef("http://www.w3.org/2002/07/owl#Ontology")
    version_iri = URIRef("http://www.w3.org/2002/07/owl#versionIRI")
    graph_metadata = {}
    for name, graph in graphs.items():
        graph_iri = f"http://qudt.org/3.5.4/vocab/{name}"
        if not any((subject, version_iri, URIRef(graph_iri)) in graph
                   for subject in graph.subjects(RDF.type, ontology)):
            raise ValueError(f"Unexpected QUDT {name} graph version")
        source = Path(f"docs/qudt/3.5.4/vocab/{name}.ttl")
        graph_metadata[graph_iri] = {"path": source.as_posix(),
                                     "sha256": hashlib.sha256((ROOT / source).read_bytes()).hexdigest()}

    sections = {}
    symbols = {}
    for section, (name, iris) in SECTIONS.items():
        graph = graphs[name]
        graph_iri = f"http://qudt.org/3.5.4/vocab/{name}"
        records = {}
        for iri in sorted(iris):
            statements = list(graph.predicate_objects(URIRef(iri)))
            if not statements:
                raise ValueError(f"Definition not found: {iri}")
            properties = {}
            for predicate, obj in statements:
                if isinstance(obj, URIRef):
                    item = {"type": "iri", "value": str(obj), "datatype": None,
                            "language": None, "graph": graph_iri}
                elif isinstance(obj, Literal):
                    item = {"type": "literal", "value": str(obj),
                            "datatype": str(obj.datatype) if obj.datatype else None,
                            "language": obj.language, "graph": graph_iri}
                else:
                    raise ValueError(f"Unsupported RDF object for {iri}: {obj!r}")
                properties.setdefault(str(predicate), []).append(item)
                if section == "units" and predicate == SYMBOL and isinstance(obj, Literal):
                    symbols.setdefault(str(obj), set()).add(iri)
            records[iri] = {
                predicate: sorted(values, key=lambda item: (
                    item["type"], item["value"], item["datatype"] or "",
                    item["language"] or "", item["graph"]))
                for predicate, values in sorted(properties.items())
            }
        sections[section] = records

    catalog = {
        "version": "3.5.4",
        "graphs": dict(sorted(graph_metadata.items())),
        **sections,
        "symbols": {symbol: sorted(iris) for symbol, iris in sorted(symbols.items())},
    }
    return "<?php\n\n// Generated by tools/generate-time-catalog.py; do not edit.\nreturn " + php(catalog) + ";\n"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true", help="fail if the generated catalog is stale")
    args = parser.parse_args()
    content = generate().encode("utf-8")
    if args.check:
        if not OUTPUT.is_file() or OUTPUT.read_bytes() != content:
            print(f"Catalog is missing or stale: {OUTPUT}", file=sys.stderr)
            return 1
    else:
        OUTPUT.parent.mkdir(parents=True, exist_ok=True)
        OUTPUT.write_bytes(content)
    return 0


if __name__ == "__main__":
    sys.exit(main())
