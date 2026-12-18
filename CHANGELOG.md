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
- **Database:** schema 1.1.3, applied automatically on the first request after
  updating (no manual step): the table `wp_cucp_idempotency`; delivery state
  columns on `wp_cucp_webhook_logs` (existing rows are classified, and events
  still being retried are kept and re-queued); encrypted session payloads with
  an email hash column (existing rows are encrypted in batches of up to 1,000
  per run, continued by the 5-minute background job); and a `version` column
  on `wp_cucp_sessions`.
- **Environment:** there is no default any more. New installs must choose
  Sandbox or Production on the General tab; until then the UCP endpoints answer
  503. The choice must match the WooCommerce Stripe Gateway mode (Sandbox =
  test, Production = live). Existing installs keep their stored value, but a
  mismatch now answers 503 instead of a warning.
- **HTTPS** is required in every environment, except on localhost.
- **Webhooks:** the "Delivery attempts" setting (`webhook_max_attempts`) is
  replaced by "Retry for (hours)" (`webhook_retry_hours`, default 24).
- **Platform profiles** are only fetched from the "Trusted platform hosts"
  (default `ucp.goog`, `google.com`, `googleapis.com` and their subdomains).
- **Settings:** the single legacy option is split into one option per settings
  tab on first load; existing values are kept.
- **Authentication:** UCP requests now need the `X-API-Key` header. Generate the
  key on the Security tab or define `CUCP_API_KEY` in wp-config.php.
- **Payments:** the mock-payment path is gone. Payments are charged through the
  WooCommerce Stripe Gateway (Google Pay). Simulated payments exist only in
  sandbox mode, and only with the Sandbox environment and Stripe in test mode.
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
  - Checkout session payloads (buyer name, email, phone, addresses) are
    encrypted at rest.
  - WordPress personal data exporter and eraser for checkout sessions and
    stored webhook payloads, and suggested privacy policy text.

### Changed

- `/complete` claims the session atomically, so a session can never be charged
  twice. A stale lock is recovered after a timeout you can set (minimum and
  default 180 s, above Stripe's 70 s request timeout).
- Review fixes (independent review of this branch):
  - **Unknown payment outcomes.** A Stripe timeout, network error, `api_error`
    or a `processing` PaymentIntent is treated as unknown, not failed. The
    order stays pending, the session stays `complete_in_progress`, and the
    payment is reconciled through Stripe (PaymentIntent search by session
    metadata, and "nothing charged" confirmed with Stripe's strongly
    consistent List API) before any retry. The Stripe idempotency key depends on the
    session and the payment attempt (it advances only after Stripe confirmed
    nothing was charged), not on the token.
  - **Status guards.** Update, cancel, completion and revalidation write with
    `WHERE status IN (...)`, so a request that loses a race to `/complete` gets
    409 and changes nothing.
  - **The order is the approved checkout.** The order is built from the same
    calculation as the session (fees included, the chosen shipping rate, the
    approved address for tax), and the order total is charged. Any difference
    from the approved total, or a coupon that no longer applies: nothing is
    charged and the response is `totals_changed`.
  - **Stuck sessions recover by themselves.** A job every 5 minutes reconciles
    sessions left in `complete_in_progress` with Stripe. Idempotency keys whose
    request never finished expire after the lock timeout.
  - **Idempotency storage failures** answer 503 and the request does not run;
    409, 429 and 5xx responses are not stored. New setting "Require
    Idempotency-Key" (default off); a missing key is logged.
  - **Order webhooks are not lost.** Undelivered events are kept and retried
    with backoff (30 s doubling, at most 1 h) for 24 hours, also while the
    partner ID or API key is missing. Events of one order are sent in order,
    and an older snapshot is never sent after a newer one. The Overview tab
    alerts when events fail.
  - **Platform profile fetches** are HTTPS only, from trusted hosts only, with
    `wp_safe_remote_get`, in every environment (SSRF).
- Second review round fixes:
  - **Webhooks by row.** Order webhooks are dispatched by their log row, and
    every queued event gets its own event id, so a reused id (for example a
    repeated refund id) can no longer block or replace another event. An event
    waiting behind an older one of the same order still gives up when its
    24-hour retry window ends.
  - **`/complete` claims the version it read.** Sessions have a row version;
    the claim fails if the session changed after it was read (for example a
    PUT in between). Nothing is charged and the current checkout is returned
    with a `checkout_changed` warning.
  - **The claim is re-checked** right before the charge (with at least 90 s
    left on the lock) and before the order is marked paid. A request whose
    claim was taken over charges nothing, and a cancelled order is never
    marked paid: a charge that lands anyway is recorded on the order and
    linked by the next attempt instead of charging again.
  - **Stripe `idempotency_error`** is an unknown outcome (reconciled with
    Stripe), not "nothing charged".
  - **Linking an earlier payment is confirmed.** A succeeded PaymentIntent
    found by Stripe Search is re-fetched by id and linked only if it is still
    succeeded with the session's metadata, and any PaymentIntent is linked
    only if its amount and currency match the order. Otherwise the outcome is
    unknown: nothing is linked and nothing is charged again. An earlier order
    without a creation date is also an unknown outcome, so Search alone never
    decides "not paid".
  - **Upgrades** keep webhook events that were still retrying, and the session
    encryption migration runs in batches and never writes an empty payload.
  - **`cucp_session_cancelled`** fires only after the cancel is stored.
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
- A shipping option other than the first was ignored when totals were
  calculated (found by the new order-totals tests).

### Removed

- The mock-payment fallback. Cart and identity-linking capabilities were
  removed from the profile (out of scope for Google UCP checkout).

### Not included yet

- Inbound RFC 9421 request signature verification, OAuth 2.0 bearer tokens and
  failed-auth rate limiting: deferred post-launch (Google lists request signing
  as optional; launch authentication is the `X-API-Key` header).

### Verification

- PHPUnit: 224 tests, 1,482 assertions (real WordPress and WooCommerce,
  database `ucp_test`), including a simulated Stripe timeout, the
  update/cancel races, a PUT between the read and the claim, and a claim
  lost before or during the charge. PHPStan: no new findings. PHPCS: 0 errors.
- Stripe test mode, on demand (`composer test:stripe-live`): 9 of 9 pass on
  WooCommerce 11.4.1 with Stripe Gateway 11.3.0 (re-run twice after the review fixes).
  After the second review round, the suite's own checks use Stripe's List API
  (by session metadata, like the plugin) instead of Search, which is
  eventually consistent and had made one test flaky; the crash-recovery test
  no longer waits for Search indexing, so the plugin must find the earlier
  PaymentIntent through the List API. 3 runs in a row: 9 of 9 each.
- UCP conformance suite on localhost: 131 tests, 11 failures, 0 errors. After
  the review fixes: 12 failures, 0 errors. The extra one is version negotiation,
  which can't pass with "Platform version check" off; it is off on the local
  site because the suite's platform profile is on http://localhost.
  - 9 are order-webhook tests that need a public HTTPS staging site and
    Google's sandbox.
  - 2 use raw card numbers or a mock payment handler; the plugin refuses
    those on purpose.
- ucp-schema 2.2.0: profile, checkout (create, update, read, complete, cancel),
  order and error responses are all valid.

## [1.0.0]

- First version (pre-release).
