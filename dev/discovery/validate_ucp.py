# /// script
# requires-python = ">=3.11"
# dependencies = ["jsonschema==4.26.0"]
# ///
"""Validate the projected responses against a local UCP v2026-04-08 source/schemas tree."""

import argparse
import json
from pathlib import Path

from jsonschema import Draft202012Validator
from referencing import Registry
from test_mapping import QUOTES, checkout


def validate(schemas):
    documents = [json.loads(path.read_text()) for path in schemas.rglob("*.json")]
    registry = Registry().with_contents((doc["$id"], doc) for doc in documents if "$id" in doc)

    def check(name, value):
        schema = json.loads((schemas / "shopping" / f"{name}.json").read_text())
        Draft202012Validator(
            schema, registry=registry, format_checker=Draft202012Validator.FORMAT_CHECKER
        ).validate(value)

    for store in ("de", "ch"):
        result = checkout(store, QUOTES[store])
        check("checkout", result)
        check("types/fulfillment", result["fulfillment"])
    error = checkout("de", {"currency": "eur", "line_items": [QUOTES["unavailable"]]})
    check("types/error_response", error)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("schemas", type=Path)
    validate(parser.parse_args().schemas)
    print("Both checkouts, fulfillment details and the out-of-stock response passed schema validation.")
