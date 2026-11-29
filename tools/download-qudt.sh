#!/usr/bin/env bash
set -euo pipefail

# Graph list from https://www.qudt.org/catalog/qudt-catalog.html (QUDT 3.5.4).
# Update the release and review the graph list together when refreshing the snapshot.
release=3.5.4
repo_root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
destination="$repo_root/src/MeasureIt/docs/qudt/$release"
graphs=(
    schema/shacl/qudt
    schema/shacl/datatype
    schema/shacl/overlay/qudt
    schema/qudt
    schema/datatype
    vocab/unit
    vocab/quantitykind
    vocab/dimensionvector
    vocab/constant
    vocab/prefix
    vocab/sou
    vocab/soqk
    vocab/datatype
)

mkdir -p -- "$(dirname -- "$destination")"
staging=$(mktemp -d "${destination}.tmp.XXXXXX")
trap 'rm -rf -- "$staging"' EXIT

for graph in "${graphs[@]}"; do
    output="$staging/$graph.ttl"
    mkdir -p -- "$(dirname -- "$output")"
    printf 'Downloading %s\n' "$graph"
    content_type=$(curl --fail --silent --show-error --location --retry 2 \
        --header 'Accept: text/turtle' --output "$output" --write-out '%{content_type}' \
        "https://qudt.org/$release/$graph")
    if [[ ${content_type%%;*} != text/turtle || ! -s "$output" ]]; then
        printf 'Expected nonempty Turtle for %s, got %s\n' "$graph" "$content_type" >&2
        exit 1
    fi
done

for graph in "${graphs[@]}"; do
    output="$destination/$graph.ttl"
    mkdir -p -- "$(dirname -- "$output")"
    mv -f -- "$staging/$graph.ttl" "$output"
done

printf 'Downloaded %d QUDT graphs to %s\n' "${#graphs[@]}" "$destination"
