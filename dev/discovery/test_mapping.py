"""Offline UCP checkout projection and Google Shopping / OpenAI feed comparison for synthetic products."""

import json
import unittest
from xml.etree import ElementTree

from catalog import FIXTURES, feed, variants

VERSION = "2026-04-08"
QUOTES = json.loads((FIXTURES / "quotes.json").read_text())


def ucp_totals(rows):
    # ACP has both a pre-discount base and a discounted subtotal. UCP adds all non-total entries.
    totals = []
    for row in rows:
        kind, amount = row["type"], row["amount"]
        if kind == "subtotal":
            continue
        if kind == "items_base_amount":
            kind = "subtotal"
        if kind in {"discount", "items_discount"}:
            if not amount:
                continue
            amount = -amount
        totals.append({"type": kind, "amount": amount})
    return totals


def checkout(store, quote):
    """Project a new single-shipment quote before payment. No provider, session or payment calls."""
    index = variants(feed(store), set())
    currency = quote["currency"].upper()
    lines = []
    for line in quote["line_items"]:
        item = line["item"]
        variant = index[item["id"]]
        if variant["currency"] != currency:
            raise ValueError("Quote currency differs from the store view")
        if line.get("availability_status") == "out_of_stock" or variant["availability"] != "in_stock":
            return {
                "ucp": {"version": VERSION, "status": "error"},
                "messages": [
                    {
                        "type": "error",
                        "code": "out_of_stock",
                        "severity": "unrecoverable",
                        "content": f"{item['id']} is unavailable.",
                    }
                ],
            }
        lines.append(
            {
                "id": line["id"],
                "item": {"id": item["id"], "title": item["name"], "price": item["unit_amount"]},
                "quantity": line["quantity"],
                "totals": ucp_totals(line["totals"]),
            }
        )

    (selection,) = quote["selected_fulfillment_options"]
    line_ids = [line["id"] for line in lines if line["item"]["id"] in selection["item_ids"]]
    group = {
        "id": "delivery",
        "line_item_ids": line_ids,
        "selected_option_id": selection["option_id"],
        "options": [
            {key: option[key] for key in ("id", "title", "totals")} for option in quote["fulfillment_options"]
        ],
    }
    method = {"id": "ship", "type": "shipping", "line_item_ids": line_ids, "groups": [group]}
    return {
        "ucp": {
            "version": VERSION,
            "status": "success",
            "payment_handlers": {},
            "capabilities": {
                "dev.ucp.shopping.checkout": [{"version": VERSION}],
                "dev.ucp.shopping.fulfillment": [{"version": VERSION}],
            },
        },
        "id": quote["id"],
        "status": "incomplete",
        "currency": currency,
        "line_items": lines,
        "totals": ucp_totals(quote["totals"]),
        "fulfillment": {"methods": [method]},
        "links": [{"type": "privacy_policy", "url": f"https://{store}.example.test/privacy"}],
    }


class MappingTest(unittest.TestCase):
    def test_store_quotes(self):
        for store, currency, unit_price, total in [("de", "EUR", 6218, 7756), ("ch", "CHF", 7308, 7900)]:
            with self.subTest(store=store):
                result = checkout(store, QUOTES[store])
                (line,) = result["line_items"]
                self.assertEqual(currency, result["currency"])
                self.assertEqual("CITY-M", line["item"]["id"])
                self.assertEqual(unit_price, line["item"]["price"])
                self.assertEqual("incomplete", result["status"])
                self.assertEqual({"type": "total", "amount": total}, result["totals"][-1])
                for totals in (line["totals"], result["totals"]):
                    self.assertEqual(1, sum(row["type"] == "subtotal" for row in totals))
                    self.assertEqual(totals[-1]["amount"], sum(row["amount"] for row in totals[:-1]))
                (group,) = result["fulfillment"]["methods"][0]["groups"]
                self.assertEqual([line["id"]], group["line_item_ids"])
                self.assertEqual(group["options"][0]["id"], group["selected_option_id"])
        self.assertIn({"type": "items_discount", "amount": -200}, checkout("de", QUOTES["de"])["totals"])
        with self.assertRaises(ValueError):
            checkout("ch", QUOTES["de"])

    def test_unavailable_variant_prevents_creation(self):
        result = checkout("de", {"currency": "eur", "line_items": [QUOTES["unavailable"]]})
        self.assertEqual("error", result["ucp"]["status"])
        self.assertEqual("out_of_stock", result["messages"][0]["code"])
        self.assertNotIn("id", result)

    def test_discovery_feeds(self):
        xml = ElementTree.parse(FIXTURES / "google-de.xml")
        offers = [
            {field.tag.removeprefix("{http://base.google.com/ns/1.0}"): field.text for field in item}
            for item in xml.findall("./channel/item")
        ]
        rows = feed("de")
        self.assertCountEqual([row["item_id"] for row in rows], [offer["id"] for offer in offers])
        by_sku = {row["item_id"]: row for row in rows}
        for offer in offers:
            row = by_sku[offer["id"]]
            self.assertEqual(row["group_id"], offer["item_group_id"])
            self.assertEqual(row["variant_dict"], {name: offer[name] for name in ("color", "size")})
            self.assertEqual(row["price"], offer["price"])
            self.assertEqual(row.get("sale_price"), offer.get("sale_price"))
            self.assertEqual(row["availability"], offer["availability"])
            self.assertEqual(row["url"], offer["link"])
        self.assertEqual(by_sku["TRAIL-S"]["url"], by_sku["TRAIL-M"]["url"])
        self.assertEqual("out_of_stock", by_sku["CITY-L"]["availability"])


if __name__ == "__main__":
    unittest.main()
