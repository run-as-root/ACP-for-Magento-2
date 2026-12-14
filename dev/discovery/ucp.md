# UCP for Google Search, Gemini and Microsoft Copilot

[Issue #9](https://github.com/run-as-root/ACP-for-Magento-2/issues/9) · Checked 14 December 2026

**Use feed setup guidance today.** For shops targeting DE, AT and CH, both providers have
existing catalog routes. Neither provider lists these markets for native checkout.
After a merchant gets approval, build a separate optional UCP module with a provider-specific
payment handler. Leave the existing ACP profile, checkout endpoints and five MCP tools intact.

## Discovery

1. Enable the [Google Shopping module](https://github.com/run-as-root/Magento-2-Google-Shopping-Feed)
   per store view. Choose **Child Products (Variants)** so the offer ID is the purchasable SKU
   and the group ID is the parent SKU. Run `bin/magento run_as_root:product-feed:execute`.
   Inspect the XML in `pub/media/run_as_root/feed/`.
2. Verify the store website in Merchant Center. [Schedule the XML URL](https://support.google.com/merchants/answer/14991445?hl=en)
   and configure language, target countries, shipping and returns. Check the EUR offers for DE and
   AT against their actual landing prices and delivery terms, and the CHF offers for CH separately.
   Confirm that all identifiers, tax-inclusive display prices, stock and images match each storefront.
   The exporter uses catalog prices without tax adjustments and populates MPN from SKU.
   Check the manufacturer's actual MPN before publishing.
3. Check [variant URLs](https://support.google.com/merchants/answer/6324507?hl=en).
   The [current link provider](https://github.com/run-as-root/Magento-2-Google-Shopping-Feed/blob/dc34f7c341db4909723229e3cba48a5f5b8ff4e2/src/DataProvider/AttributeHandlers/ProductUrlProvider.php)
   sends siblings to the same parent. Supply a distinct landing URL that selects each variant
   before relying on differently priced siblings. Recheck disapprovals after every import.

| Surface | Merchant route and limits |
|---|---|
| Google Search | [Free listings](https://support.google.com/merchants/answer/13889434?hl=en) can appear in Search. [DE, AT and CH qualify](https://support.google.com/merchants/answer/13692890) and require shipping data. Approval does not guarantee placement. |
| Gemini | Eligible offers use the same Shopping Graph. The [Gemini shopping country list](https://support.google.com/gemini/answer/16730149?hl=en) currently omits DE, AT and CH. |
| Microsoft Copilot | Claim the domain, create a Microsoft Merchant Center store and use [Google Import](https://about.ads.microsoft.com/en/solutions/ad-products-formats/retail/shopping-campaigns) to import the Merchant Center feed. Review offer approval, feed labels, currencies and URLs. [Microsoft Shopping](https://learn.microsoft.com/en-us/advertising/guides/product-ads) supports DE, AT and CH. [Copilot](https://about.ads.microsoft.com/en/solutions/technology/agentic-commerce) uses web and feed data. Shopping campaign availability alone gives no country-specific guarantee of organic Copilot placement. |

## Native checkout

**Google AI Mode in Search and Gemini.** [Current participation](https://support.google.com/merchants/answer/16837055)
covers selected merchants with eligible offers in the US, Canada or Australia. Follow the
[Merchant Center integration hub or waitlist](https://developers.google.com/merchant/ucp/guides/overview)
and obtain approval. Google also offers a cart transfer path that hands checkout back to the store.

The [Google onboarding fields](https://developers.google.com/merchant/ucp/guides/overview/merchant-center)
go beyond the XML. Set return policies and support contacts, check restricted products, add
`g:checkout_eligibility` inside `g:native_commerce` and any required `consumer_notice` values. Include
`variant_option` and `item_group_title` alongside `item_group_id`. Supply `merchant_item_id`
if the feed ID differs from the SKU. Cart transfer has a separate eligibility switch.
Keep checkout off until a [Google Pay handler](https://developers.google.com/pay/api/universal-commerce-protocol/google-pay-payment-handler)
and [order webhook](https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle)
are ready. Production requires Google Pay approval, PSP support and Google-issued partner
credentials for order updates.

**Microsoft Copilot.** [Copilot Checkout](https://about.ads.microsoft.com/en/solutions/technology/agentic-commerce)
currently requires an English-language merchant selling in USD to US buyers. Configure
Microsoft Merchant Center returns, support and checkout. Confirm native eligibility,
warnings and Merchant Item ID after import. These dedicated attributes are absent from our XML.
The merchant remains responsible for the sale. Confirm the approved onboarding path, single
PSP, feed field names, profile version, credential format and event contract with Microsoft.
Stripe's Agentic Commerce Suite is one partner path. Having an ACP Stripe handler alone
doesn't enroll a store.

## Mapping to Magento

The [local projection](test_mapping.py) targets Google's documented
[2026-04-08 REST binding](https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api).
Confirm the version separately for every provider.

| UCP responsibility | Reuse and required changes |
|---|---|
| [Profile](https://developers.google.com/merchant/ucp/guides/overview/ucp-profile) | Publish public `/.well-known/ucp` per origin. Declare version, shopping REST endpoint, supported capabilities, payment handlers and verification keys. Use distinct origins for the two views or define unambiguous routing. Keep `/.well-known/acp.json` unchanged. |
| [Negotiation](https://ucp.dev/2026-04-08/specification/overview/) | Authenticate the caller and bind it to the `UCP-Agent` profile. Resolve trusted profiles, select the highest common version per capability and drop extensions without a negotiated parent. Persist the agreement and store with the session. Reuse the [catalog index](README.md#production-boundary) for optional search and lookup. |
| [Session lifecycle](https://ucp.dev/2026-04-08/specification/checkout-rest/) | Under `/checkout-sessions`, POST creates, GET reads, PUT replaces and POST to `/{id}/complete` or `/{id}/cancel` finishes. Reuse the quote operations behind `SessionService` and `QuoteUpdater`. Clear omitted fields on PUT. ACP updates are partial. Scope idempotency and session ownership by protocol, caller and view. |
| [Readiness and totals](https://ucp.dev/2026-04-08/specification/checkout/) | Translate `Readiness` errors into UCP messages. Keep a draft incomplete until the negotiated payment and address requirements pass. Then allow `ready_for_complete`. Preserve in-progress, completed and canceled transitions. Handle expiry as an unavailable session. Use `MinorUnits` and `Totals`. Use the base as subtotal, drop ACP's intermediate subtotal, negate discounts, omit zero discounts and retain tax, shipping, fees and grand total. |
| [Shipping](https://ucp.dev/2026-04-08/specification/fulfillment/) | Map `AddressMapper` and `Fulfillment` to one destination, shipping method and group. Map selected SKUs to line IDs and the rate code to `selected_option_id`. Recalculate after a destination or rate change. Leave pickup and split shipments out. |
| Payment | Keep `OrderPlacer` and the payment context behind a handler for the negotiated instrument. Google Pay gateway tokens and ACP Shared Payment Tokens require different handling. Reject an unsupported instrument before placement. |
| [Order events](https://ucp.dev/2026-04-08/specification/order/) | Reuse order observers and the queue's retry pattern. Record the protocol and recipient per event. Map `OrderRenderer` quantities, shipments, tracking and refunds to UCP order snapshots and events. Use provider authentication and signing instead of forwarding ACP payloads. |

The two synthetic checkouts and fulfillment objects pass the pinned schemas. The DE quote
reconciles to 7,756 cents (6,218 − 200 + 500 + 1,238). The CH quote for the same SKU totals
7,900 centimes. The sold-out variant alone produces an `out_of_stock` error with no session.
The [checks](README.md#reproduce-the-checks) cover data mapping. Provider negotiation,
credentials, live shipping, payment and event delivery still need partner testing.
