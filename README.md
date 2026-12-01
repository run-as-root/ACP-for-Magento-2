# Agentic Commerce Protocol for Magento 2

Makes a Magento 2 / Mage-OS catalog available to ChatGPT through the
[Agentic Commerce Protocol](https://developers.openai.com/commerce/) (ACP).

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Tests](https://github.com/run-as-root/ACP-for-Magento-2/actions/workflows/tests.yml/badge.svg)](https://github.com/run-as-root/ACP-for-Magento-2/actions/workflows/tests.yml)

## Status

| Part | State |
|---|---|
| **Product feed** | Follows the current [OpenAI product feed spec](https://developers.openai.com/commerce/specs/file-upload/products). Verified on Mage-OS 4 (Magento 2.4.9 code base); compiles on Magento Open Source 2.4.7 to 2.4.9. |
| **Checkout API** | Experimental. It was written against an early draft of the protocol and does not match the current [Agentic Checkout spec](https://github.com/agentic-commerce-protocol/agentic-commerce-protocol). Do not use it in production. |

The module has not been run against a live OpenAI merchant integration.

## Requirements

- Magento Open Source 2.4.7+ or Mage-OS
- PHP 8.1+

## Installation

```bash
composer require run-as-root/module-agentic-commerce-protocol
bin/magento module:enable RunAsRoot_AgenticCommerceProtocol
bin/magento setup:upgrade
```

## Product feed

The feed is [JSON Lines](https://jsonlines.org/): one JSON object per line, one line per purchasable item.

```json
{"item_id":"MUG-350","title":"Blue ceramic mug, 350 mL","description":"Holds 350 mL.","url":"https://example.com/blue-mug.html","brand":"Northline","seller_name":"Northline Home","image_url":"https://example.com/media/catalog/product/m/u/mug.jpg","availability":"in_stock","price":"18.00 EUR","target_countries":["DE","AT"],"store_country":"DE","sale_price":"14.50 EUR","product_category":"Kitchen > Mugs","seller_url":"https://example.com/","is_eligible_search":true,"is_eligible_checkout":false}
```

What ends up in it:

- **Simple, virtual, downloadable and bundle products** get one row each.
- **Configurable products** get one row per enabled variant. The rows share a `group_id` (the SKU of the
  configurable product) and carry the selected options in `variant_dict`.
- **Grouped products** are not exported; their simple products are, when they are visible on their own.
- `item_id` is the SKU.
- `price` is the regular price and `sale_price` the final price when it is lower, both as shown in the store.
- Out-of-stock products are exported with `availability: out_of_stock`.
- Values that are unknown are left out. The feed spec rejects placeholders.

Products the feed would reject are skipped and counted by reason: no image, no price, no title. So are products
with **Enable Agentic Search** switched off.

### Configuration

**Stores > Configuration > Agentic Commerce Protocol > Product Feed Settings**, per store view:

| Setting | Purpose | Default |
|---|---|---|
| Enable Product Feed | Turns the feed on for the store view | No |
| Include Categories | Limit the feed to these categories | all |
| Maximum Products | Catalog products to export; every variant is a row of its own | 1000 |
| Seller Name | `seller_name`, required on every row | store name |
| Store Country / Target Countries | `store_country`, `target_countries` | store country |
| Brand Attribute / Default Brand | `brand`, required on every row | `manufacturer` / seller name |
| GTIN Attribute / MPN Attribute | `gtin` (validated, invalid values are left out), `mpn` | `gtin` / `mpn` |
| Include Review Data | `review_count`, `star_rating` | Yes |
| Accepts Returns, Return Deadline, Return Policy URL | `accepts_returns`, `return_deadline_in_days`, `return_policy` | not specified |
| Privacy Policy URL, Terms of Service URL | `seller_privacy_policy`, `seller_tos` | empty |

`is_eligible_checkout` is only `true` when the module is enabled, both policy URLs are set, the product is
salable and **Enable Agentic Checkout** is on for the product.

Each product has two switches in the **Agentic Commerce** section of the product form: **Enable Agentic Search**
and **Enable Agentic Checkout**.

### Getting the feed

```bash
# Writes var/acp/feed-<store code>.jsonl
bin/magento acp:feed:generate
bin/magento acp:feed:generate --store=german --output=feed-de.jsonl
```

- A cron job regenerates the file every six hours for every store view that has the feed enabled.
- `GET /acp/feed` returns the feed of the current store view. The response is cached for an hour in the
  **ACP Product Feed** cache type.

## Checkout API (experimental)

`POST /rest/V1/acp/checkout_sessions` and the related endpoints exist, protected by a bearer API key and
optional HMAC request signatures. They predate the current spec (request and response shapes, payment handlers,
`fulfillment_details`) and are not functional against it. Leave **Enable Module** off unless you are working
on that part.

## Development

```bash
composer config repositories.mage-os composer https://repo.mage-os.org/
composer install
vendor/bin/phpunit -c Test/Unit/phpunit.xml.dist
```

Inside a Magento installation, run the tests with Magento's own configuration:

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/run-as-root/module-agentic-commerce-protocol/Test/Unit
```

## Contributing

Issues and pull requests are welcome. Please add tests for new behaviour.

## License

MIT, see [LICENSE](LICENSE).
