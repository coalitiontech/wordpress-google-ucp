# Changelog

All notable changes to Coalition Google UCP. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). Requirement-level detail, spec
references and open questions are in [docs/ucp-status.md](docs/ucp-status.md).

## [1.1.0] - 2026-12-18

Google UCP MVP: native checkout for Google AI Mode and Gemini, built against
UCP `2026-04-08` and Google's Merchant UCP guides
(https://developers.google.com/merchant/ucp). Scope is Google only: catalog,
cart, identity linking, loyalty, MCP and A2A are not offered.

### Upgrade notes

- **Requirements:** WooCommerce 11.0 or later (was 9.0), because the
  WooCommerce Stripe Gateway used for Google Pay requires 11.x. PHP 8.2 and
  WordPress 6.5 minimums are unchanged.
- **Database:** schema 1.1.0 adds the table `wp_cucp_idempotency`. It is created
  automatically on the first request after updating (no manual step).
- **Settings:** the single legacy option is split into one option per settings
  tab on first load; existing values are kept.
- **Authentication:** UCP requests now need the `X-API-Key` header. Generate the
  key on the Security tab or define `CUCP_API_KEY` in wp-config.php.
- **Payments:** the mock-payment path is gone. Payments are charged through the
  WooCommerce Stripe Gateway (Google Pay). Simulated payments exist only in
  sandbox mode, which is blocked in Production.
- **Breaking for custom code:** `PaymentAdapterInterface` has a new
  `is_available()` method; `price_changed` is replaced by Google's
  `totals_changed`.

### Added

- **Discovery:** the `/.well-known/ucp` business profile for UCP 2026-04-08,
  with an ES256 signing key (JWK). Capabilities are self-describing (`version`,
  `spec`, `schema`). The profile cache time is a setting.
- **Checkout:** create, get, update, complete and cancel sessions. Payloads
  follow UCP 2026-04-08: `item.id`, amounts in minor units, `totals[]`,
  statuses and `messages[]` with Google's error codes (`item_unavailable`,
  `out_of_stock`, `item_ineligible`, `missing_buyer_info`,
  `missing_fulfillment_info`, `address_undeliverable`, `payment_declined`,
  `rejected_for_fraud`, `payment_failed`, `payment_ineligible`,
  `totals_changed`).
- **Pricing:** prices, tax, shipping and coupons come from WooCommerce's own
  engines and are recalculated on every request; promo codes use WooCommerce
  coupons.
- **Payments:** Google Pay through the WooCommerce Stripe Gateway
  (PaymentIntents, handler id `gpay`). A Stripe Search check before every
  charge prevents a session from being charged twice. Refunds work from the
  Stripe plugin.
- **Order webhooks:** order created, shipped, delivered, canceled, refund,
  return and dispute events go to Google. They are signed per RFC 9421 with
  Content-Digest (RFC 9530) and sent through Action Scheduler with retries and
  a frozen body. Optional events can be switched off one by one.
- **Orders:** `GET /ucp/v1/orders/{id}` returns the UCP order entity. The order
  permalink is the guest-accessible order-received page.
- **Idempotency:** `Idempotency-Key` on POST/PUT. A repeat with the same body
  replays the stored response; a different body gets `409
  idempotency_conflict`. Keys are kept 48 hours (filter
  `cucp_idempotency_retention_hours`, minimum 24); stored responses are
  encrypted.
- **Version negotiation:** the `UCP-Agent` platform profile is fetched over
  HTTPS without redirects and cached. Unsupported versions return `422
  version_unsupported`; related errors are `424 profile_unreachable`, `400
  invalid_profile_url` and `422 profile_malformed`. Setting "Platform version
  check": when the header is sent (default), required, or off.
- **Products:** one Google item-id format shared by checkout and the feed
  (`{id}`, `{sku}`, `{parent_id}`, `{parent_sku}`, any prefix, or a custom meta
  key). Variations are sold as their own items.
- **Eligibility:** exclusion by product type, category or single product.
  Google's ineligible kinds (used, refurbished, final sale, pre-order,
  age-restricted, personalized, freight, services, rentals, virtual items,
  subscriptions, installments, bundled services, gifting, in-store activation,
  software dependency, prohibited) can be set per product, per category or per
  product tag. Ineligible products get `item_ineligible` and are marked
  ineligible in the feed.
- **Merchant Center supplementary feed** (TSV or XML), built in batches by
  Action Scheduler and served at a secret, rotatable URL:
  - Every row carries the full `native_commerce` group (`checkout_eligibility`
    and `cart_eligibility`), because Google replaces the group on each upload.
  - Variations add `variant_option`, `item_group_id` and `item_group_title`.
  - `price`, `sale_price` and `availability` are optional.
- **Settings:** an admin page on the WordPress Settings API with tabs
  Overview, General, Capabilities, Products & eligibility, Checkout, Payments,
  Security, Webhooks, Merchant Center feed, Logs & debugging and Tools.
  - Capabilities: fulfillment, discount and order webhooks can each be
    switched on or off.
  - Checkout: allowed ship-to countries.
  - Overview: health checks, and a Merchant Center checklist (return policy,
    customer support, account standing, user roles, supplementary feed, UCP
    Program Addendum).
  - Tools: release a stuck `/complete` session.
- **Privacy:**
  - Logs and stored webhook payloads mask personal data (names, emails, phones,
    addresses, tokens).
  - Pending webhook payloads are encrypted (AES-256-GCM).
  - A retention setting (default 30 days) runs a daily cleanup of webhook
    logs, expired sessions and idempotency keys.
  - `uninstall.php` removes the plugin's tables, options, scheduled jobs and
    feed files. Define `CUCP_KEEP_DATA_ON_UNINSTALL` to keep them.

### Changed

- `/complete` claims the session atomically, so a session can never be charged
  twice. A stale lock is recovered after a timeout you can set.
- Every bad line item is reported in one response as `messages[]` with paths,
  instead of failing on the first one.
- Webhook and lock timestamps are in UTC. `Webhook-Timestamp` uses RFC 3339
  (Google's format).

### Fixed

- A fatal error with percent coupons (B20).
- Unknown or sold-out items now return UCP error messages (B19, B12).
- A fatal error at shutdown from WooCommerce's cart session hooks after a
  checkout recalculation (found by the conformance suite).
- `esc_url_raw` stripped the `{partner_id}` placeholder from the webhook URL.

### Removed

- The mock-payment fallback. Cart and identity-linking capabilities were
  removed from the profile (out of scope for Google UCP checkout).

### Verification

- PHPUnit: 156 tests, 1,031 assertions (real WordPress and WooCommerce,
  database `ucp_test`). PHPStan: no new findings. PHPCS: 0 errors.
- Stripe test mode, on demand (`composer test:stripe-live`): 9 of 9 pass on
  WooCommerce 11.4.1 with Stripe Gateway 11.3.0.
- UCP conformance suite on localhost: 131 tests, 11 failures, 0 errors.
  - 9 are order-webhook tests that need a public HTTPS staging site and
    Google's sandbox.
  - 2 use raw card numbers or a mock payment handler; the plugin refuses
    those on purpose.
- ucp-schema 2.2.0: profile, checkout (create, update, read, complete, cancel),
  order and error responses are all valid.

## [1.0.0]

- First version (pre-release).
