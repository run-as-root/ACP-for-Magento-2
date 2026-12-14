# /// script
# requires-python = ">=3.11"
# dependencies = ["mcp==1.30.0"]
# ///
"""Exercise a separate MCP server with the Python SDK over in-process HTTP. No listener or Magento credentials."""

import secrets
import unittest
from contextlib import asynccontextmanager
from typing import Annotated, Any

import httpx
from catalog import feed, variants
from mcp import ClientSession
from mcp.client.streamable_http import streamable_http_client
from mcp.server.fastmcp import FastMCP
from mcp.server.transport_security import TransportSecuritySettings
from mcp.types import ToolAnnotations
from pydantic import Field
from starlette.requests import Request
from starlette.responses import Response

URL = "https://catalog.example.test/mcp"
READ_ONLY = ToolAnnotations(readOnlyHint=True, destructiveHint=False, openWorldHint=False)


def catalog_app(index, key, *, enabled=False):
    server = FastMCP(
        "Fixture catalog",
        stateless_http=True,
        json_response=True,
        log_level="ERROR",
        transport_security=TransportSecuritySettings(allowed_hosts=["catalog.example.test"]),
    )

    @server.tool(annotations=READ_ONLY)
    def search_products(
        query: str,
        currency: str,
        color: str | None = None,
        size: str | None = None,
        price_below: Annotated[int, Field(gt=0)] | None = None,
        limit: Annotated[int, Field(ge=1, le=10)] = 5,
    ) -> dict[str, Any]:
        """Find available variants by title and exact options. Prices and exclusive ceiling are in minor units."""
        matches = []
        for item in index.values():
            if item["currency"] != currency or item["availability"] != "in_stock":
                continue
            if query.casefold() not in item["title"].casefold():
                continue
            if price_below is not None and item["price"] >= price_below:
                continue
            if any(
                value is not None and item["attributes"].get(name, "").casefold() != value.casefold()
                for name, value in (("color", color), ("size", size))
            ):
                continue
            matches.append(item)
            if len(matches) == limit:
                break
        return {"variants": matches}

    @server.tool(annotations=READ_ONLY)
    def get_variant(sku: str) -> dict[str, Any]:
        """Look up one variant including availability. Prices are in minor units."""
        return {"variant": index.get(sku)}

    app = server.streamable_http_app()

    async def authenticated(scope, receive, send):
        if not enabled:
            return await Response(status_code=404)(scope, receive, send)
        header = Request(scope).headers.get("authorization", "")
        if not key or not secrets.compare_digest(header.encode(), f"Bearer {key}".encode()):
            return await Response(status_code=401)(scope, receive, send)
        await app(scope, receive, send)

    return authenticated, server.session_manager


@asynccontextmanager
async def connect(index):
    key = secrets.token_urlsafe()
    app, manager = catalog_app(index, key, enabled=True)
    async with (
        manager.run(),
        httpx.AsyncClient(
            transport=httpx.ASGITransport(app=app), headers={"Authorization": f"Bearer {key}"}
        ) as http,
        streamable_http_client(URL, http_client=http) as (read, write, _),
        ClientSession(read, write) as client,
    ):
        await client.initialize()
        yield client


class CatalogTest(unittest.IsolatedAsyncioTestCase):
    async def test_access(self):
        key = secrets.token_urlsafe()
        for enabled, token, expected in [
            (False, key, 404),
            (True, "", 401),
            (True, secrets.token_urlsafe(), 401),
        ]:
            app, _ = catalog_app({}, key, enabled=enabled)
            async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app)) as client:
                headers = {"Authorization": f"Bearer {token}"} if token else {}
                self.assertEqual(expected, (await client.post(URL, headers=headers)).status_code)

    async def test_catalog_only(self):
        rows = feed("de")
        self.assertTrue(all(row["is_eligible_checkout"] is False for row in rows))
        async with connect(variants(rows, set())) as client:
            tools = (await client.list_tools()).tools
            self.assertEqual({"search_products", "get_variant"}, {tool.name for tool in tools})
            self.assertTrue(all(tool.annotations.readOnlyHint for tool in tools))
            for operation in ("create", "get", "update", "complete", "cancel"):
                tool = f"{operation}_checkout_session"
                self.assertTrue((await client.call_tool(tool, {})).isError)

            filters = {
                "query": "helmet",
                "currency": "EUR",
                "color": "blue",
                "size": "M",
                "price_below": 8000,
            }
            result = await client.call_tool("search_products", filters)
            expected = {
                "sku": "CITY-M",
                "title": "City helmet",
                "attributes": {"color": "Blue", "size": "M"},
                "price": 7400,
                "currency": "EUR",
                "availability": "in_stock",
                "url": "https://de.example.test/city-helmet.html",
            }
            self.assertEqual({"variants": [expected]}, result.structuredContent)
            lookup = await client.call_tool("get_variant", {"sku": "CITY-M"})
            self.assertEqual({"variant": expected}, lookup.structuredContent)
            for change in ({"price_below": 7400}, {"color": "Red"}):
                result = await client.call_tool("search_products", filters | change)
                self.assertEqual([], result.structuredContent["variants"])
            broad = {"query": "helmet", "currency": "EUR", "limit": 1}
            self.assertEqual(
                1, len((await client.call_tool("search_products", broad)).structuredContent["variants"])
            )
            self.assertTrue((await client.call_tool("search_products", dict(broad, limit=11))).isError)

    async def test_visibility(self):
        rows = feed("de")
        rows.append(dict(rows[0], group_id="HIDDEN", item_id="PRIVATE", is_eligible_search=False))
        async with connect(variants(rows, {"TRAIL", "CITY-M"})) as client:
            for sku in ("PRIVATE", "TRAIL-S", "CITY-M", "ALP-M"):
                result = await client.call_tool("get_variant", {"sku": sku, "store": "ch"})
                self.assertEqual({"variant": None}, result.structuredContent)
            for currency in ("EUR", "CHF"):
                result = await client.call_tool("search_products", {"query": "helmet", "currency": currency})
                self.assertEqual([], result.structuredContent["variants"])
            result = await client.call_tool("get_variant", {"sku": "CITY-L"})
            self.assertEqual("out_of_stock", result.structuredContent["variant"]["availability"])
        async with connect(variants(feed("ch"), set())) as client:
            result = await client.call_tool("get_variant", {"sku": "CITY-M"})
            self.assertEqual("CHF", result.structuredContent["variant"]["currency"])


if __name__ == "__main__":
    unittest.main()
