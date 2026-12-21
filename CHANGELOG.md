# Changelog

All notable changes to Coalition Google UCP. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). Requirement-level detail, spec
references and open questions are in [docs/ucp-status.md](docs/ucp-status.md).

## [1.2.1] - 2026-12-21

Simpler product eligibility settings. No database change; stored values keep
working.

### Changed

- **Product edit screen:** only the "Exclude from Google UCP checkout"
  checkbox is shown. The per-product "Google ineligible category" list is
  hidden. A product with stored categories stays ineligible in checkout and
  the feed, its screen lists them on one line ("Marked ineligible: ..."), and
  saving the product keeps them.
- **Products & feed tab:** "Ineligible categories (Google)" is hidden. To
  exclude a whole category, use "Excluded categories" (Advanced). Stored rules
  still apply in checkout and the feed, are kept when the tab is saved, and are
  listed on one line ("Google rules active: ...").

## [1.2.0] - 2026-12-21

Staging/production split and a new dashboard layout. No database change;
option names, validation and behavior are unchanged.

### Added

- **Five-tab dashboard:** Overview · Setup · Products & feed · Orders & logs ·
  Tools. Each settings tab shows its core fields; the rest are in a collapsed
  **Advanced** section of the same form, saved with it. Each tab has one save
  handler that saves its option groups separately with their existing rules.
  Old tab links (`&tab=general`, `&tab=payments` and so on) redirect to the
  tab that now holds those settings. Signing key rotation is on the Tools tab,
  with a confirm dialog. In the production build, Order webhooks are locked on
  and shown as status.
- **Preview production view** (staging build): a link above the tabs that
  shows the dashboard as the production build does. View only: it changes no
  setting and not the Environment.
- **Release build script:** `php bin/build-release.php <tag>` builds the
  production ZIP (`wordpress-google-ucp`, without `staging/`) and the staging
  ZIP (`wordpress-google-ucp-main`, with `staging/`) from committed files, and
  verifies both.

### Changed

- **Staging-only code moved to `staging/`:** simulated payments (sandbox mode)
  and the pre-switch wording. The production ZIP leaves the folder out; core
  works the same without it.
- **Debug logging is off by default in production** (on in the staging
  build). Only installs without a stored value are affected. A health check
  Notice shows while it's on in production.

### Fixed

- **Saving settings keeps fields that are not on the form:** only submitted
  fields change. An unticked checkbox still saves as off.

## [1.1.8] - 2026-12-20

Checkout status after a failed /complete. No database change.

### Changed

- **/complete that cannot complete answers `incomplete`:** a missing billing
  address, a declined, fraud-rejected or failed payment, or changed totals
  now return the checkout with `status` `incomplete` (was
  `ready_for_complete`) and the recoverable message first, as in Google's
  native checkout example. The stored session stays ready, so the next
  /complete is accepted without an update; GET shows the stored checkout.

## [1.1.7] - 2026-12-19

Production readiness. No database change.

### Added

- **Production pre-flight** on the Overview tab: the setup to finish before
  choosing Production, each open item with what is wrong, why it matters and
  how to fix it. In Production an item fails when Google checkout breaks and
  is a notice otherwise; in Sandbox every open item is a notice.
  - Environment and Stripe mode, and the Google Pay merchant ID (existing
    checks).
  - `CUCP_ENCRYPTION_KEY` not defined in `wp-config.php`.
  - WP Rocket active without `/.well-known/ucp` and the UCP REST API in its
    "never cache" rules (fail).
  - WP-Cron only (`DISABLE_WP_CRON` not set, or set while scheduled events
    are more than 15 minutes late).
  - Ship-to countries other than the United States only.
  - Plugin folder other than `wordpress-google-ucp`.
- **docs/production-checklist.md:** step-by-step go-live setup (Stripe live
  keys, Google Pay merchant ID, encryption key, WP Rocket rules, server cron,
  Wordfence rules following Google's Network and WAF guide, ship-to
  countries, folder name, environment switch, post-switch checks) and
  rollback.

### Changed

- Tests: the access token lifetime is covered from the Security tab form to
  the token endpoint. Staging's 3600 s after setting 300 was not a plugin
  bug: the value was never stored (a fresh token still says 3600).

## [1.1.6] - 2026-12-19

Native checkout gaps from the audit against Google's UCP checkout guide.
No database change.

### Added

- **Confirmed payment instrument** in completed checkouts (/complete and
  GET): `payment.instruments[]` with the id, handler, type, card brand, last
  4 digits, description, card art and billing address. Never the payment
  token or signals.
- **Google Pay merchant ID check:** the health check fails in Production
  when the merchant ID is empty, and saving settings in Production without
  one shows a warning.
- **`missing_billing_info`:** a /complete without the billing address
  Google Pay is asked for (street, city, postal code, country) gets the
  checkout back with a recoverable message, before any order is created or
  anything is charged. Filter `cucp_required_billing_fields`.
- **`quantity_invalid_limit_exceeded`:** asking for more than can be bought
  (stock left, sold individually) gives a recoverable message on the line's
  quantity, with the maximum. No stock at all stays `out_of_stock`.
- **`continue_url`** on open checkouts (the product page for one item, else
  the shop page) and on unrecoverable error responses. Filter
  `cucp_continue_url`.
- `display_text` on every checkout total (Subtotal, Discount, Shipping,
  Fees, Tax, Total) and a `title` on the privacy and terms links.

### Changed

- **Payment errors at /complete** return the checkout with the message
  first (HTTP 200), not a bare error response. Failures where nothing was
  charged (no gateway, Stripe not reached) are `payment_failed` with
  severity `recoverable` (was `unrecoverable`), and a retry with the same
  Idempotency-Key runs again.
- **Faster /complete:** WooCommerce order emails are queued and sent after
  the answer (filter `cucp_defer_emails`), and the Stripe update that adds
  the order details to the payment runs in the background once the order is
  paid (Action Scheduler hook `cucp_describe_payment`). Shipping details
  still go on the confirm call. Declined attempts no longer get order
  details in Stripe.
- Google Pay `allowed_auth_methods` is `PAN_ONLY` only, as Google's handler
  config lists (filter `cucp_gpay_handler_config` still applies).

## [1.1.5] - 2026-12-19

Google UCP orders are easy to find in Stripe and WooCommerce, and 401
answers say how to authenticate. No database change. (Order attribution was
tested on staging as build 1.1.2; it is released as 1.1.5, after 1.1.4.)

### Added

- **Stripe payment details:** each Google UCP payment shows
  `<store name> - Google UCP order #<order number>` (store name from
  Settings > General) and metadata `order_id`, `order_number`, `site_url`,
  `ucp_session_id`, `customer_name` and `customer_email` (the WooCommerce
  Stripe Gateway's key names where it has them). The shipping name and
  address go on the payment for Stripe Radar. No `receipt_email`, so Stripe
  sends no receipt of its own.
  - The PaymentIntent create is unchanged, so every retry of an attempt still
    sends identical parameters under its idempotency key. The order's details
    are added in a separate update call before the confirm, under a key
    derived from the exact parameters sent. A failed update is logged (order
    and PaymentIntent ids only) and the payment goes on.
  - The confirm's idempotency key now also covers the shipping details.
    Without a shipping address it is the same as in 1.1.1.
- **Orders tagged in WooCommerce:** `created_via` is `google-ucp` (was
  `google_ucp`). WooCommerce Order Attribution is set through WooCommerce's
  own `woocommerce_order_save_attribution_data` action: source type `utm`,
  source "Google UCP", medium `ucp`, so the Orders list's Origin column shows
  "Source: Google UCP". It is saved only while Order Attribution is on, never
  over existing attribution; filter `cucp_order_attribution`.
- An order note `Placed via Google UCP (session <id>)`.
- An "Origin: Google UCP" filter on the Orders list (HPOS and the posts
  table). It also finds orders from before this version.
- **`WWW-Authenticate` on 401 answers** from the UCP API: `Bearer realm="ucp"`,
  with `error="invalid_token"` when the request sent a bearer token that is
  invalid or expired (RFC 6750 section 3). The token endpoint's 401 keeps
  `Basic realm="ucp"`; a header already set is kept.

## [1.1.4] - 2026-12-19

Optional verification of Google's signed requests (RFC 9421 HTTP Message
Signatures). Off by default: nothing changes until a merchant turns it on. No
database change.

### Added

- **Security tab, "Request signature verification":**
  - *Off* (default): signatures are not checked.
  - *Verify when present*: a signed request must verify; an unsigned request
    is still allowed.
  - *Required*: an unsigned request is rejected too.
  - In every mode the API key or OAuth token is still checked first: a request
    must pass both.
- **How a signature is verified** (https://ucp.dev/2026-04-08/specification/signatures/,
  https://developers.google.com/merchant/ucp/guides/overview/authentication):
  - the signing keys come from the platform profile named in the `UCP-Agent`
    header, fetched only from the trusted hosts (the same allowlist and fetch
    as version negotiation; HTTPS, no redirects, private addresses refused);
  - every key in the profile's `signing_keys[]` is trusted (current, older and
    new keys during rotation), not only the newest;
  - the profile is cached for its `Cache-Control` max-age (at least 60 s, at
    most 24 hours);
  - an unknown key id or a failed check re-fetches a cached profile once (at
    most once every 30 s per profile) before the request is rejected;
  - ES256 (`ecdsa-p256-sha256`, raw r||s); `Content-Digest` (sha-256, RFC 9530)
    must match the body of a request that has one;
  - the signature must cover `@method`, `@authority`, `@path`, `@query` when
    there is a query string, `content-digest` and `content-type` when there is
    a body, and `idempotency-key`, `ucp-agent` and `signature-agent` when those
    headers are sent.
- **UCP errors:** `401 signature_missing`, `401 signature_invalid`,
  `401 key_not_found`, `400 digest_mismatch`, `400 algorithm_unsupported`;
  profile errors as for version negotiation (`400 invalid_profile_url`,
  `424 profile_unreachable`).
- **Overview health check** "Request signature verification": the mode and the
  last result (verified with key id and host, unsigned, or rejected with the
  error code), plus the last rejection after a success. Rejections are also
  logged (code, key id, host; no request data).

### Changed

- The platform profile cache now keeps the profile's signing keys as well as
  its version. Profiles cached by an older version are fetched again once.

### Tests

- `tests/phpunit/test-signature-verification.php`: the RFC 9421 Appendix B
  test vectors (B.2.4 ES256 signature, B.2.6 and B.2.5 signature bases built
  from the test request, B.2.3 `@query`), the RFC 9530 Content-Digest example,
  RFC 8941 parsing, and end-to-end requests signed with a generated P-256 key
  in all three modes (rotation, re-fetch, digest, coverage, algorithms, API key
  still required, health check).

## [1.1.1] - 2026-12-19

Works on stores with any other plugins. On a staging store, every checkout
create crashed (HTTP 500) because PixelYourSite calls
`WC()->session->save_data()` from a cart hook while the plugin calculates a
checkout. No database change.

### Fixed

- **In-memory session:** it now has WooCommerce's whole session API (it is a
  `WC_Session_Handler`). Every method works in memory: nothing is written to
  the sessions table and no cookie is set. A method it doesn't have is a
  logged no-op instead of a fatal error.
- **Errors from other plugins** during UCP requests no longer give HTTP 500:
  - create, update, get, cancel and get-order answer `503 service_unavailable`,
    and a retry runs again (not stored under the Idempotency-Key);
  - `/complete` reconciles the payment with Stripe at once and answers HTTP
    200: the completed checkout if it was paid; `payment_failed`
    (recoverable) if nothing was charged; `complete_in_progress` if Stripe
    can't tell yet (the 5-minute job finishes it). Never a second charge;
  - the 5-minute job logs the error and goes on with the other sessions;
  - a paid order whose `woocommerce_payment_complete` was interrupted by
    another plugin still sends `order_created` to Google (once).
- **Cart calculation** no longer sets cart cookies, saves a cart to a session
  or rewrites a logged-in user's persistent cart while other plugins' cart
  hooks run.

### Added

- Overview health check **Errors from other plugins**: errors during UCP
  requests in the last 7 days, by plugin or theme, with the file and line.
  Errors are also logged with their source (WooCommerce > Status > Logs).

### Verification

- PHPUnit: full suite passing, including `test-memory-session.php` (every
  public `WC_Session_Handler` method called; no cookie, no sessions-table
  query) and `test-third-party-compat.php` (checkout with tracking, caching
  and checkout plugin hooks; a throwing plugin before and after the charge,
  and in the 5-minute job). PHPStan: no errors. PHPCS: 0 errors.

## [1.1.0] - 2026-12-18

Google UCP MVP: native checkout for Google AI Mode and Gemini, built against
UCP `2026-04-08` and Google's Merchant UCP guides
(https://developers.google.com/merchant/ucp). Scope is Google only: catalog,
cart, identity linking, loyalty, MCP and A2A are not offered.

### Upgrade notes

- **Requirements:** WooCommerce 11.0 or later (was 9.0), because the
  WooCommerce Stripe Gateway used for Google Pay requires 11.x. PHP 8.2 and
  WordPress 6.5 minimums are unchanged.
- **Database:** schema 1.1.5, applied automatically on the first request after
  updating (no manual step): the table `wp_cucp_idempotency`; delivery state
  columns on `wp_cucp_webhook_logs` (existing rows are classified, and events
  still being retried are kept and re-queued); encrypted session payloads with
  an email hash column (existing rows are encrypted in batches of up to 1,000
  per run, continued by the 5-minute background job); and a `version` column
  on `wp_cucp_sessions`; the table `wp_cucp_oauth_tokens` (OAuth access
  tokens, stored as hashes); and a `payment_intents` column on
  `wp_cucp_sessions` (the Stripe PaymentIntent id of every payment attempt).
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
- **Authentication:** UCP requests now need the `X-API-Key` header or an OAuth
  2.0 access token (`Authorization: Bearer`). Generate the key on the Security
  tab or define `CUCP_API_KEY` in wp-config.php. **`CUCP_API_KEY` must be at
  least 32 characters**; a shorter constant is refused (requests get 401) and
  flagged on the Security tab and in the health checks. The OAuth client is
  created on the Security tab, or defined with `CUCP_OAUTH_CLIENT_ID` and
  `CUCP_OAUTH_CLIENT_SECRET` (at least 32 characters). On Apache, check that
  the `Authorization` header reaches PHP (some hosts strip it).
- **Tax-inclusive stores** (WooCommerce prices entered with tax): checkout
  sessions and order webhooks follow Google's tax-inclusive rules. The
  subtotal includes tax ("Subtotal (including taxes)"), the fulfillment line
  is labelled "Shipping", and there is no separate tax line. Line prices and
  shipping options include tax too.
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
- **OAuth 2.0 client credentials** (Google's recommended authentication):
  token endpoint `POST /wp-json/ucp/v1/oauth/token` (RFC 6749 section 4.4,
  client credentials in the Basic header or the body, form or JSON). Access
  tokens are random, stored only as hashes, and expire after "Access token
  lifetime (seconds)" on the Security tab (default 3600, 300 to 86400).
  Rotating or removing the client revokes every token. `X-API-Key` keeps
  working.
- **Tracking:** the tracking URL comes from the WooCommerce Shipment Tracking
  plugin's formatted provider link when it is installed, then from the new
  setting "Tracking URL per carrier" on the Webhooks tab (`carrier |
  https://...{tracking_number}`; UPS, USPS, FedEx and DHL by default). The
  Overview tab warns about orders marked shipped without a tracking number or
  URL (Google requires both), and the order action "Google UCP: send
  'shipped' again with tracking" resends the shipment.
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
- Third review round fixes:
  - **Stripe PaymentIntents are created first, then confirmed.** The
    PaymentIntent is created unconfirmed with the attempt's idempotency key,
    its id is saved on the order, the claim is re-checked, and only then is it
    confirmed. A lost response is reconciled by fetching that id; an
    unconfirmed PaymentIntent is cancelled before anything is decided "not
    paid". Stripe Search and List are only used for orders created before this
    change. Each lookup is capped at 20 seconds in total (filter
    `cucp_stripe_lookup_seconds`, 5 to 60) and is an unknown outcome when the
    time runs out.
  - **The claim is checked right before the confirm call**, after the
    PaymentIntent is created; if it was lost, nothing is confirmed and the
    response asks the platform to try again.
  - **Charges after a release.** A charge that lands on a cancelled order is
    recorded in the plugin's own meta (`_cucp_stripe_intent`,
    `_cucp_charged_after_release`), never in the Stripe plugin's
    `_stripe_intent_id`, so the Stripe plugin's auto-refund of cancelled
    orders cannot refund it before it is linked. The Overview tab lists these
    orders until the charge is linked to the paid order or the alert is
    dismissed (order action "Google UCP: payment after release handled").
  - **Linking checks the charge.** An earlier PaymentIntent is linked only if
    its latest charge succeeded, is not refunded (fully or partly) and is not
    disputed; otherwise the outcome is unknown and nothing is charged again.
  - **Order totals add up.** Order webhooks add one `fee` line per WooCommerce
    fee, so subtotal, discount, fulfillment, fees and tax add up to the total.
  - Custom payment adapters: reconciliation reports "paid" only when the
    `cucp_reconcile_charge_result` filter returns the charge (success and
    transaction id); otherwise the outcome stays unknown.
  - Session order lookups are no longer capped at a fixed number of orders.
  - A "try again" response is not stored under its `Idempotency-Key`, so the
    platform's retry with the same key runs.
- Fourth review round fixes:
  - **A refused confirm is decided by the PaymentIntent's live status.** A
    repeated create returns Stripe's saved original response, not the
    PaymentIntent's current state. When Stripe refuses a confirm (any error
    but a card error), the PaymentIntent is fetched by id: one that already
    succeeded is linked, never read as "nothing charged".
  - **Refunds.** A fully refunded payment counts as no payment and no longer
    blocks the checkout. A partly refunded or disputed one waits for the
    merchant: the Tools tab lists the session ("Waiting for you"), the
    5-minute job stops checking it, and "Payment handled in Stripe, release"
    frees it once the merchant has settled it in Stripe.
  - **Checkout totals in tax-inclusive stores** follow Google's rule (see
    the upgrade notes), with the same numbers as the order webhooks.
  - **The PaymentIntent id is read back** from the database before the
    confirm call; if it did not stick, nothing is confirmed.
  - **Resending tracking** updates the shipped event that had none, instead
    of adding a second shipped event.
  - **Deleted or trashed orders.** Every payment attempt's PaymentIntent id is
    also recorded on the session (schema 1.1.5) before the confirm call.
    Recovery and every new attempt check those ids with Stripe even when the
    order is gone, so "not paid" is never decided for a recorded
    PaymentIntent without fetching it, and a payment is never charged again.
  - **A paid checkout whose order is gone** (review round 5). Recovery
    creates the order from the session, links the payment to it and sends
    the order-created webhook, without waiting for the buyer. If the
    session no longer matches what was paid, the session stays locked
    (no cancel, no expiry, kept by retention) and the Overview tab shows
    "A buyer was charged and has no order" until the merchant settles it in
    Stripe.
  - **Payments that don't match the checkout** (another amount, a failed
    charge status, or a PaymentIntent of another checkout on the order)
    wait for the merchant like partly refunded and disputed ones: the Tools
    tab shows the reason and "Payment handled in Stripe, release" frees
    the session. Before, they kept the session locked for good.
  - **A forced release while the confirm is running** no longer adds a
    "refund it in Stripe" note to an order that recovery already marked
    paid with the same PaymentIntent.
- Every bad line item is reported in one response as `messages[]` with paths,
  instead of failing on the first one.
- Webhook and lock timestamps are in UTC. `Webhook-Timestamp` uses RFC 3339
  (Google's format).

### Fixed

- A fatal error with percent coupons (B20).
- Unknown or sold-out items now return UCP error messages (B19, B12).
- A fatal error at shutdown from WooCommerce's cart session hooks after a
  checkout recalculation (found by the conformance suite).
- Shipped events had no tracking URL unless one was stored in the plugin's
  own order meta.
- `esc_url_raw` stripped the `{partner_id}` placeholder from the webhook URL.
- A shipping option other than the first was ignored when totals were
  calculated (found by the new order-totals tests).

### Removed

- The mock-payment fallback. Cart and identity-linking capabilities were
  removed from the profile (out of scope for Google UCP checkout).

### Not included yet

- Inbound RFC 9421 request signature verification and failed-auth rate
  limiting: deferred post-launch (Google lists request signing
  as optional; launch authentication is the `X-API-Key` header).

### Verification

- PHPUnit: 290 tests, 1,904 assertions after the fifth review round
  (real WordPress and WooCommerce, database `ucp_test`), including a simulated Stripe timeout, the
  update/cancel races, a PUT between the read and the claim, and a claim
  lost before or during the charge. PHPStan: no new findings. PHPCS: 0 errors.
- Stripe test mode, on demand (`composer test:stripe-live`): 9 of 9 pass on
  WooCommerce 11.4.1 with Stripe Gateway 11.3.0 (re-run twice after the review fixes).
  After the second review round, the suite's own checks use Stripe's List API
  (by session metadata, like the plugin) instead of Search, which is
  eventually consistent and had made one test flaky; the crash-recovery test
  no longer waits for Search indexing, so the plugin must find the earlier
  PaymentIntent through the List API. 3 runs in a row: 9 of 9 each.
  After the third and fourth review rounds: 11 of 11 on 3 runs in a row (two new
  tests: a lost confirm response is reconciled by id, and an unconfirmed
  PaymentIntent is cancelled before a new attempt). After the deleted-order
  fix and after the fifth review round: 11 of 11.
- The offline Stripe stub now replays saved responses per idempotency key
  like Stripe (the original response, errors included) and refuses to
  confirm a succeeded, cancelled or processing PaymentIntent.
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
