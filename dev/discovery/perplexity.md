# Perplexity product discovery

[Issue #10](https://github.com/run-as-root/ACP-for-Magento-2/issues/10) · Checked 14 December 2026

**Defer the adapter.** Neither OpenAI JSONL nor Google Shopping XML has a confirmed direct
import path in the public Perplexity material below. There is no verified refresh interval
or published eligibility rule for a Magento merchant selling to Germany, Austria or Switzerland.

## Merchant onboarding

The [merchant program announcement](https://www.perplexity.ai/de/hub/blog/shop-like-a-pro)
links to a [merchant interest form](https://perplexity.typeform.com/to/oIcfT8U3).
It collects the shop URL, contact details and retail category for follow-up. It provides
no upload instructions. The announcement describes US discovery through integrations
including Shopify for stores shipping to the US. It doesn't establish general Magento or
DE, AT or CH eligibility. The [US Instant Buy page](https://www.perplexity.ai/help-center/en/articles/10352906-what-is-instant-buy)
covers a different feature. The [merchants URL](https://www.perplexity.ai/merchants)
currently redirects to Perplexity Computer for ecommerce.

Before sending any products, ask the program for supported merchant and destination countries,
languages and currencies, direct or partner onboarding, an accepted sample and schema,
delivery method and authentication, refresh deadlines, deletion rules and validation feedback.
No form or catalog was submitted.

## Comparing the existing exports

The [sample check](test_mapping.py) pairs four German offers by SKU in the [OpenAI JSONL](fixtures/de.jsonl)
and [Google RSS XML](fixtures/google-de.xml). This verifies what Magento can provide. Only the
receiving platform can confirm acceptance.

| Data | JSONL | Google XML in child mode | Sample finding |
|---|---|---|---|
| Identity | `item_id`, `group_id` | `g:id`, `g:item_group_id` | Two TRAIL variants and two CITY variants retain their own SKUs. |
| Options | `variant_dict` | `g:color`, `g:size` | Blue S and M remain distinct. |
| Price and currency | `price`, `sale_price` | `g:price`, `g:sale_price` | CITY-M is 84.00 EUR regular and 74.00 EUR on sale. |
| Stock | `availability` | `g:availability` | CITY-L stays out of stock even at the sale price. |
| Destination | `url` | `g:link` | Both TRAIL variants share the parent URL. Confirm whether links must preselect a variant. |

[ACP cron](../../etc/crontab.xml) refreshes files every six hours and the feed endpoint caches for an hour.
[Google XML defaults](https://github.com/run-as-root/Magento-2-Google-Shopping-Feed/blob/dc34f7c341db4909723229e3cba48a5f5b8ff4e2/src/etc/config.xml)
schedule regeneration every two hours. Both schedules describe the exporters.

If a partner confirms Google XML, try child mode first. If it requires a distinct format,
map only the contracted fields from eligible store rows, starting with the fields above,
title, description, image, brand and assigned identifiers. Verify the partner's sample,
CHF alongside EUR, sale expiry, stock changes, removed SKUs, opt-outs and variant links
before adding a delivery job.
