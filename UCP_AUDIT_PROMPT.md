# UCP Plugin Audit & Completion Prompt

Use this prompt with an AI coding agent running in the plugin's repository.
Read `AGENTS.md` first. It holds the standing rules and the development flow.

---

```
Act as a senior WordPress/WooCommerce plugin architect and security reviewer
with deep knowledge of Google's Universal Commerce Protocol (UCP).

Context: This repo is my in-development custom WooCommerce plugin that
implements UCP so AI agents (Google AI Mode, Gemini, other UCP platforms)
can discover products and complete purchases on my store.
Plugin: wordpress-google-ucp/ (main file coalition-google-ucp.php),
prefix cucp (tables wp_cucp_*, namespace Coalition\GoogleUCP, code in includes/ and admin/),
text domain coalition-google-ucp.
Scope: Google UCP only (Gemini / Google AI Mode via Merchant Center). Follow
ucp.dev only where Google's docs require it. Out of scope: catalog, AP2, MCP, A2A,
identity linking, loyalty, cart (mark "Out of scope", don't audit or build) unless
Google's docs say one is required for checkout.
Minimums: PHP 8.2, WordPress 6.5, WooCommerce 11.0.
Target UCP spec version: 2026-04-08 (flag differences vs 2026-08-25 / latest)

Before you start: read AGENTS.md and follow its rules and development flow.

TASK
Audit the plugin against the official UCP spec and Google's Merchant Center
UCP requirements. Tell me what is done, what is partly done or wrong, and
what is still missing for a complete, secure, production-ready integration.
Most behaviour must be configurable from the plugin dashboard, with settings
grouped into clear sections.

RULES
- Read the code first. Never assume a feature exists; cite file:line.
- Check every requirement against the reference URLs listed under its
  section. Open the reference before judging or implementing that section.
- Use the spec pages for the target version. Also check the latest version
  and flag any differences (e.g. 2026-04-08 vs 2026-08-25).
- If a reference URL has moved or returns 404, find the current page from
  the index pages in "Core references" and note the new URL.
- Do not change code during the audit.

CORE REFERENCES (index pages)
- UCP site & spec index: https://ucp.dev
- Full spec for LLMs:  https://ucp.dev/llms-full.txt
- Spec by version:     https://ucp.dev/{version}/specification/overview/
                       (versions: 2026-04-08, latest, draft)
- Google UCP guide:    https://developers.google.com/merchant/ucp
- Google latest updates: https://developers.google.com/merchant/ucp/latest-updates
- Google FAQ:          https://developers.google.com/merchant/ucp/faq
- GitHub org:          https://github.com/Universal-Commerce-Protocol
  (repos: ucp, samples, conformance, ucp-schema, python-sdk, js-sdk)

AUDIT AREAS
Mark each item Done / Partial / Missing / Wrong.

1. Discovery & versioning
   - /.well-known/ucp served over HTTPS, public, valid JSON
   - ucp.version, services, transports, endpoints, capabilities, extensions
   - payment_handlers and signing_keys (JWK) published
   - supported_versions map and server-selects version negotiation
   - Profile validates with ucp-schema
   References:
   - https://ucp.dev/2026-04-08/specification/overview/
   - https://developers.google.com/merchant/ucp/guides/overview/ucp-profile
   - https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile
   - https://github.com/Universal-Commerce-Protocol/ucp-schema

2. Checkout (dev.ucp.shopping.checkout)
   - POST /checkout-sessions, GET/PUT /checkout-sessions/{id},
     POST .../complete, POST .../cancel
   - Correct status lifecycle for the target version
   - Amounts in minor units, RFC 3339 dates, totals recalculated server-side
   - Business errors: HTTP 200 + messages[] using Google's error codes;
     4xx/5xx only for protocol errors (auth, malformed, idempotency conflict)
   References:
   - https://ucp.dev/2026-04-08/specification/checkout-rest/
   - https://developers.google.com/merchant/ucp/guides/overview/native-checkout
   - https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api
   - https://developers.google.com/merchant/ucp/guides/overview/error-codes

3. Extensions & other capabilities
   (Only fulfillment, discount and order webhooks are in scope. The rest are listed
   for reference and are marked "Out of scope".)
   - Fulfillment (shipping options, zip-only estimates)
     https://ucp.dev/2026-04-08/specification/fulfillment/
   - Discount / promo codes
     https://ucp.dev/2026-04-08/specification/discount/
     https://developers.google.com/merchant/ucp/guides/overview/promo-codes
   - Cart (dev.ucp.shopping.cart) and cart transfer
     https://developers.google.com/merchant/ucp/guides/overview/cart-overview
     https://developers.google.com/merchant/ucp/implementation/2026-04-08/cart-api
   - Catalog search/lookup (if declared): see the catalog pages in the spec index
   - Order capability + signed order webhooks (status, shipment, refunds/returns)
     https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle
   - Identity linking (OAuth 2.0) and loyalty, if declared
     https://developers.google.com/merchant/ucp/guides/overview/identity-linking
     https://developers.google.com/merchant/ucp/guides/overview/loyalty
   - AP2 mandate (dev.ucp.shopping.ap2_mandate, singular): JCS (RFC 8785),
     detached JWS. See the AP2 pages in the spec index.
     https://www.rfc-editor.org/rfc/rfc8785
   - MCP transport (Beta, optional, after REST is complete)
     https://developers.google.com/merchant/ucp/guides/overview/mcp-transport

4. WooCommerce mapping
   - Simple vs variable products; agents get concrete variation IDs
   - Checkout sessions in a custom table, not WC cookie sessions
   - Tax, shipping, coupons calculated with WooCommerce's own engines
   - Stock validation on create/update/complete
   - Orders via wc_create_order(); UCP session ID stored in order meta
   - HPOS compatibility declared and tested
   - Payment charging through the gateway API (Google Pay / Stripe tokens)
   References:
   - https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/
   - https://developer.woocommerce.com/docs/
   - https://actionscheduler.org/
   - https://github.com/Universal-Commerce-Protocol/samples (reference server)

5. Security & compliance
   - RFC 9421 HTTP Message Signatures: verify inbound (ES256 required),
     Content-Digest (RFC 9530), sign outbound responses and webhooks
   - UCP-Agent header parsing, platform profile fetch, key caching/rotation
   - idempotency-key / request-id storage and replay protection
   - Auth options Google requires (API key, OAuth bearer, mTLS)
   - Never trust agent-supplied prices, totals or stock
   - Input validation, output escaping, nonces/capability checks on admin,
     secrets not stored in plain text, no PII in logs
   - Rate limiting; WAF allow-listing for Google UCP traffic
   - PCI scope: no raw card data touches the server
   References:
   - https://ucp.dev/2026-04-08/specification/signatures/
   - https://ucp.dev/latest/specification/signatures/
   - https://developers.google.com/merchant/ucp/guides/overview/authentication
   - https://developers.google.com/merchant/ucp/guides/overview/network-and-waf
   - https://www.rfc-editor.org/rfc/rfc9421
   - https://www.rfc-editor.org/rfc/rfc9530
   - https://www.rfc-editor.org/rfc/rfc7517 (JWK) and https://www.rfc-editor.org/rfc/rfc8037 (Ed25519 JWK)
   - https://developer.wordpress.org/apis/security/

6. Google Merchant Center readiness
   Supplementary feed (Google recommends this instead of editing the primary feed):
   - Plugin generates a supplementary data source (scheduled-fetch XML/CSV
     URL, or Merchant API productInputs with customAttributes); report which
   - Linked to the primary feed; every row keyed by the exact product ID the
     primary feed uses (check the ID format the existing Google feed plugin
     emits, including variation IDs)
   - Contains only UCP attributes: native_commerce(checkout_eligibility),
     native_commerce(cart_eligibility), merchant_item_id (when feed ID ≠
     checkout API ID), variant_option, consumer_notice (notice_type +
     notice_message, e.g. prop_65)
   - Correct escaping (CSV commas/quotes, XML entities)
   - Ineligible products (subscriptions, installments, personalized items,
     etc.) set to FALSE or left out
   - Regenerates automatically when products, stock or eligibility change
     (cron / Action Scheduler)
   - Feed URL protected or obscured if it isn't meant to be public
   - Every feed ID resolves to a valid item in POST /checkout-sessions
   Other readiness:
   - SLOs: ≥95% availability; Create p95 ≤4s, Update p95 ≤5s, Complete p95 ≤10s
   - Merchant Center UCP integration hub steps, analytics and API health
   References:
   - https://developers.google.com/merchant/ucp/guides/overview/merchant-center
   - https://support.google.com/merchants/answer/17251586 (native_commerce)
   - https://support.google.com/merchants/answer/14990942 (data sources, supplemental)
   - https://support.google.com/merchants/answer/14989391 (advanced data source management add-on)
   - https://developers.google.com/merchant/api/samples/create-file-supplemental-product-data-source
   - https://developers.google.com/merchant/ucp/guides/merchant-center/overview
   - https://developers.google.com/merchant/ucp/guides/merchant-center/integration
   - https://developers.google.com/merchant/ucp/guides/merchant-center/api-health

7. Testing & quality
   - ucp-schema validation in CI
   - Official conformance suite run against staging (report pass/fail count)
   - PHPUnit / WP_UnitTestCase coverage: checkout, tax, shipping, signatures,
     idempotency, webhooks, feed, settings
   - Logging, error monitoring
   References:
   - https://github.com/Universal-Commerce-Protocol/conformance
   - https://github.com/Universal-Commerce-Protocol/ucp-schema
   - https://developers.google.com/merchant/ucp/guides/tools/code-samples
   - https://make.wordpress.org/cli/handbook/misc/plugin-unit-tests/

8. Admin dashboard & settings
   Almost everything must be configurable from the dashboard, grouped into
   sections (tabs). Find hardcoded values that should be settings and check
   the structure below (suggest a better grouping if there is one).
   - Overview: UCP status, declared version, endpoint health, last
     conformance/schema result, setup checklist, recent errors
   - General: enable/disable UCP, spec version(s), supported_versions,
     business info for the profile, cache TTLs
   - Capabilities: toggle checkout, fulfillment, discount, order (REST transport only)
   - Products & eligibility: per-product/category/type checkout and cart
     eligibility, exclusions, variation handling, consumer notices,
     merchant_item_id mapping
   - Checkout: session expiry, stock rules, allowed countries/currencies,
     shipping methods exposed, coupon rules, order status on completion
   - Payments: payment handlers, gateway mapping, test/live mode, credentials
   - Security: signing key generation/rotation (show public JWK only),
     signature enforcement level, allowed platform profiles, API keys/OAuth/
     mTLS, rate limits, IP allow-list, idempotency retention
   - Webhooks: event subscriptions, retry policy, delivery log, manual resend
   - Merchant Center feed: feed URL, format, schedule, manual regenerate,
     preview/validation
   - Logs & debugging: log level, request/response viewer with PII masking,
     retention, export
   - Tools: test /.well-known/ucp, sandbox test checkout, schema validation,
     clear caches, reset settings
   Quality checks:
   - WordPress Settings API (or one consistent framework), under the
     WooCommerce menu, one option group per section
   - Every field: sanitize callback, validation with clear errors, sensible
     defaults, help text linking to the relevant reference URL
   - manage_woocommerce capability checks, nonces, escaped output
   - Secrets encrypted at rest or kept in wp-config constants, masked in UI
   - Settings changes invalidate the right caches (profile, keys, feed)
   - Settings export/import; optional cleanup on uninstall
   - Multisite and i18n ready
   References:
   - https://developer.wordpress.org/plugins/settings/settings-api/
   - https://developer.wordpress.org/plugins/settings/options-api/
   - https://developer.wordpress.org/apis/security/
   - https://developer.wordpress.org/plugins/internationalization/

OUTPUT
1. One-paragraph summary: how close the plugin is to full UCP + Google readiness.
2. Status table: area | requirement | status | evidence (file:line) | reference URL | notes.
3. Bugs and spec violations, most severe first.
4. Security findings, ranked by severity.
5. Remaining work as a phased plan with rough effort estimates
   (must-have for Google launch vs nice-to-have).
6. Open questions, and spec areas that are unclear or still changing.
7. Five sample supplementary feed rows (simple, variable, ineligible product)
   checked against Google's attribute specs.
8. Settings map: every hardcoded value that should be configurable, its
   target section, and the proposed final settings structure.
9. Write the status table to docs/ucp-status.md (create or update it).

Plain language first, technical detail after. After the audit, act as my
technical lead and follow the development flow in AGENTS.md: implement one
item at a time, only when I ask.
```
