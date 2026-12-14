# Product discovery beyond the OpenAI feed

Checked 14 December 2026 against ACP for Magento 0.4.0, Google Shopping Feed 1.8.1
and the linked provider documentation.
The experiments here run locally with synthetic products. They register no Magento routes,
change no ACP responses and make no agent, order, payment or catalog submission requests.

| Merchant goal | Recommended next step |
|---|---|
| Give a specific assistant access to a store view | Pilot the [read-only MCP service](#read-only-mcp-catalog) separately from checkout. |
| Reach Google Search, Gemini or Microsoft Copilot | [Use the existing Google Shopping XML and Google Import](ucp.md) where eligible. Defer native checkout until a provider approves a merchant. |
| Supply products to Perplexity | [Request the ingestion contract](perplexity.md) before building an exporter. |

## Read-only MCP catalog

[Issue #8](https://github.com/run-as-root/ACP-for-Magento-2/issues/8) asks for a blue helmet
in M under €80. The [test client](test_catalog.py) initializes a stateless Streamable HTTP server,
lists exactly two tools and calls both. The HTTP transport runs in memory. All feed rows have
checkout disabled.

- `search_products` applies title, color, size, currency, availability and an exclusive price ceiling
  **to the same variant**. It returns five results by default, at most ten. Prices use integer minor units.
- `get_variant` reads one SKU from the same filtered index. An excluded or unknown SKU returns
  the same empty result. A visible sold-out SKU retains its stock status for lookup.
- Only `CITY-M` matches. Its sale price is €74, down from €84. `TRAIL-S` costs €69 and
  `TRAIL-M` costs €89. Combining the cheapest sibling's price with the other sibling's size
  would give a false match. The [Swiss store](fixtures/ch.jsonl) prices `CITY-M` at CHF 79.

### Production boundary

Use a separate, default-off catalog route with a dedicated bearer key per store view.
Resolve the view from Magento routing and bind the key to it. Never take a store ID, feed path
or checkout credential from tool arguments. Keep the checkout [tool registry](../../etc/mcp/tools.json)
and dispatcher out of this service. The test rejects all five checkout calls, disabled access,
missing and incorrect keys, and cross-store lookups.

Build the index from the view's [feed generator](../../Model/Feed/ProductFeedGenerator.php).
Reuse site visibility, status, category restrictions, search opt-outs, product limits and
[variant pricing and URLs](../../Model/Feed/RowBuilder.php). **Check child exclusions at indexing time.**
The current generator checks the listing before expanding a configurable product. The resulting
row always reports search eligibility, so the file alone cannot prove that the child opted in.
The experiment supplies current excluded SKUs separately and tests both parent and child exclusions.
A deployed service would need to invalidate that view's index on opt-out, handle stale prices and
stock, and bound query cost. The six-hour file schedule alone is too slow for immediate removals.

[UCP search](https://ucp.dev/specification/shopping/catalog/search/) supports text, category and
price filters, currency context and cursor pagination. Color and size can be merchant filters.
[UCP lookup](https://ucp.dev/specification/shopping/catalog/lookup/) supports batch IDs and product
detail. Those capabilities have their own MCP bindings and require UCP discovery and negotiation.
Start with the two small tools for connected clients. Reuse the same filtered variant index if
a partner later requires UCP, with SKU as variant ID and parent SKU as product ID.

### Connecting a client

The prototype has no public URL. After deploying a separate service, give the client its
HTTPS URL and a catalog-only key. For [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp),
use **Customize → Connectors → Add custom connector**, select **API key** and send as
`Authorization: Bearer`. Enter just the key. An authorized workspace administrator adds the
connector first on managed plans. Connect and verify that the two catalog tools are the only
ones listed. Never point a catalog client at `/acp/mcp`, which has checkout privileges.

Claude's cloud must reach the server on HTTPS port 443. Clients requiring OAuth need additional
authentication support. A connection is private to the user or workspace and provides no
public search listing. The tests use the Python MCP SDK, with no live Claude connection.

## Reproduce the checks

From the repository root with Python 3.11+ and [uv](https://docs.astral.sh/uv/), run

```sh
uv run --script dev/discovery/test_catalog.py
python3 dev/discovery/test_mapping.py
```

For optional offline schema validation, point the following command at the
[UCP v2026-04-08 schemas](https://github.com/Universal-Commerce-Protocol/ucp/tree/v2026-04-08/source/schemas)
from a local copy of that release.

```sh
uv run --script dev/discovery/validate_ucp.py /path/to/ucp/source/schemas
```

The [fixtures](fixtures/) use Magento product and quote doubles. The JSONL rows went through
`RowBuilder` and `JsonLines`. The XML went through the Google Shopping module's
[ArrayToXmlConverter](https://github.com/run-as-root/Magento-2-Google-Shopping-Feed/blob/dc34f7c341db4909723229e3cba48a5f5b8ff4e2/src/Converter/ArrayToXmlConverter.php)
with synthetic child rows. The quote excerpts use `LineItems`, `Totals` and `Fulfillment::selected`
with fixture shipping rates. No storefront, merchant account or PSP integration is exercised.
