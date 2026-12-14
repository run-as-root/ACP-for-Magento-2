"""Read-only catalog experiment. The caller supplies one store's feed and current search exclusions."""

import json
from decimal import Decimal
from pathlib import Path

FIXTURES = Path(__file__).with_name("fixtures")


def feed(store):
    path = FIXTURES / {"de": "de.jsonl", "ch": "ch.jsonl"}[store]
    return [json.loads(line) for line in path.read_text().splitlines()]


def variants(rows, excluded_skus):
    """Filter before indexing so even exact SKU lookups respect both parent and child opt-outs."""
    index = {}
    for row in rows:
        sku = row["item_id"]
        if (
            row.get("is_eligible_search") is not True
            or sku in excluded_skus
            or row.get("group_id") in excluded_skus
        ):
            continue
        price, currency = row.get("sale_price", row["price"]).split()
        if currency not in ("EUR", "CHF"):
            raise ValueError("Only two-decimal EUR and CHF fixtures are supported")
        attributes = {key: row[key] for key in ("color", "size", "material") if key in row}
        index[sku] = {
            "sku": sku,
            "title": row["title"],
            "attributes": attributes | row.get("variant_dict", {}),
            "price": int(Decimal(price) * 100),
            "currency": currency,
            "availability": row["availability"],
            "url": row["url"],
        }
    return index
