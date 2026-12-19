# UCP Status Tracker: Coalition Google UCP

Audit date: 2026-12-18 · Plugin v1.0.0 (commit `2a6f52c`) · Target UCP `2026-04-08`
Audit only. No code was changed by the audit. Line numbers refer to the files as audited.

**Scope (updated 2026-12-18):** Google UCP only (Gemini / AI Mode via Merchant Center). Catalog, AP2, MCP, A2A, identity linking, loyalty and cart are **Out of scope**: remove them from the profile and settings, do not build. The existing `cucp` prefix and `includes/` layout are kept; AGENTS.md and UCP_AUDIT_PROMPT.md were updated to match. Google's profile and checkout guides list identity linking as an optional extension and cart as a separate capability; neither is required for checkout.

Status values: Done · Partial · Missing · Wrong · Blocked · Out of scope

Spec pages actually opened for this audit (fetched 2026-12-18):
ucp.dev/llms-full.txt, ucp.dev/2026-04-08/specification/{overview,checkout-rest,signatures},
developers.google.com/merchant/ucp/{latest-updates, guides/overview/error-codes,
guides/overview/authentication, guides/overview/order-lifecycle,
implementation/2026-04-08/native-checkout-api}, support.google.com/merchants/answer/17251586.
NOT verified: `ucp.dev/latest/...` returned an empty page (moved or unavailable), so the
2026-04-08 vs 2026-08-25 diff is not checked. Fulfillment, discount, cart, catalog, identity
linking, AP2, MCP and the Merchant Center feed/SLO pages were not opened; rows that depend
on them say "not verified".

## 1. Summary (plain language)

*Written at the start of the audit (2026-12-18). For the current state see the status table, section 9 and the change log (section 10).*

The plugin is a working prototype, not yet a UCP-compliant integration. It has the right
building blocks: a custom session table, a discovery URL, a checkout flow, order creation
through WooCommerce, order webhooks through Action Scheduler, and a basic admin page. But the
data it sends and receives does not follow the 2026-04-08 spec. The discovery profile has the
wrong shape, money is sent as decimals instead of whole minor units, errors use the wrong
format, and statuses do not match. The security layer Google requires (RFC 9421 signatures,
ES256 keys, idempotency) is missing, and the order webhook goes to the wrong URL with a
non-standard signature. Several items would let an agent change prices or reuse a session
unsafely. There is no Merchant Center feed, no rate limiting, no CI, and no PHPUnit suite.
A rough estimate is 35–45% of a Google-ready build. Most of what exists needs rework, not
just additions.

## 2. Status table

| Area | Requirement | Status | Evidence (file:line) | Reference URL | Notes |
|------|-------------|--------|----------------------|---------------|-------|
| 1 Discovery | `/.well-known/ucp` served, public, JSON | Partial | includes/class-discovery.php:39,58-68,142-156 | https://ucp.dev/2026-04-08/specification/overview/ | Rewrite + URI fallback work. HTTPS not enforced here (only for REST, auth.php:28). README claims `/ucp/v1/discovery` REST route; it is not registered. |
| 1 Discovery | Profile body shape (`ucp.version`, `services`, `capabilities` map, `payment_handlers` map, `signing_keys[]`) | Done | includes/class-discovery.php (get_profile_data) | https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile | Fixed 2026-12-18, branch `feat/google-mvp`: `ucp{version, services, capabilities, payment_handlers}` + top-level `signing_keys`. Not yet validated with ucp-schema. |
| 1 Discovery | Capability names (`dev.ucp.shopping.checkout`, `.fulfillment`, `.discount`) | Done | class-discovery.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: checkout, fulfillment + discount (`extends` checkout), order. Cart and identity linking removed. Always on (toggles come with the admin restructure). |
| 1 Discovery | `payment_handlers` | Partial | class-discovery.php (get_payment_handlers) | https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile | 2026-12-18, branch `feat/google-mvp`: `com.google.pay` map entry (id `gpay`, version 2026-01-23, config with merchant_info, CARD, networks, auth methods). **Tokenization `gateway`/`gatewayMerchantId` is empty until the payments step (rank 10).** Networks and auth methods are filterable, not yet settings. |
| 1 Discovery | `signing_keys` JWK published | Done | class-auth.php (generate_and_save_keypair, get_public_jwks) | https://ucp.dev/2026-04-08/specification/signatures/ | Fixed 2026-12-18, branch `feat/google-mvp`: EC P-256 / ES256, kid = RFC 7638 thumbprint, private key encrypted (autoload off), raw r‖s signatures, rotation keeps the old key 7 days. RSA removed. |
| 1 Discovery | `supported_versions` map + server-selects negotiation | Done | includes/class-agent-profile.php (validate, supported_versions) | https://ucp.dev/2026-04-08/specification/overview/ | 2026-12-18: the `UCP-Agent` profile's `ucp.version` must be in `cucp_supported_versions` (default: ours), else `422 version_unsupported`. See the change log "version negotiation". |
| 1 Discovery | Validates with ucp-schema | Missing | none | https://github.com/Universal-Commerce-Protocol/ucp-schema | Never run. It would fail today. |
| 2 Checkout | Create / get / update / complete / cancel routes | Done | class-rest-api.php:54-106 | https://ucp.dev/2026-04-08/specification/checkout-rest/ | Paths and verbs match. Update accepts POST/PUT/PATCH (broader than spec PUT). |
| 2 Checkout | Request shape `line_items[].item.id` | Done | class-session-manager.php (resolve_line_items, parse_mutable_fields) | https://ucp.dev/2026-04-08/specification/checkout/ | Fixed 2026-12-18, branch `feat/google-mvp`: `item.id`, `buyer`, `fulfillment.methods[0]` destinations/groups, `discounts.codes`, `context`. PUT is a full replacement; line item ids are kept. |
| 2 Checkout | Status lifecycle | Done | class-session-manager.php (recalculate_session) | same | Fixed 2026-12-18, branch `feat/google-mvp`: incomplete, ready_for_complete, complete_in_progress, completed, canceled (expired reads as canceled). `requires_escalation` not used yet. No messages yet explain *why* a checkout is incomplete (missing email/address); add when Google's expected codes are known. |
| 2 Checkout | Amounts in minor units, totals as typed array (tax-inclusive stores: subtotal with tax, labelled subtotal and fulfillment, no tax line; review round 4) | Done | includes/class-money.php, class-cart-calculator.php, class-checkout.php (totals) | same | Fixed 2026-12-18, branch `feat/google-mvp`: ISO 4217 exponent (not the store's display decimals); `totals[]` subtotal, discount (negative), fulfillment, fee, tax, total. Tax-exclusive line prices; tax-inclusive stores show net prices plus a tax line. |
| 2 Checkout | RFC 3339 dates | Done | class-session-manager.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: stored in UTC, `expires_at` RFC 3339 in responses (B11). Default TTL 6 h (UCP default). |
| 2 Checkout | Business errors: HTTP 200 + `messages[]` with Google codes | Partial | includes/class-ucp-messages.php; class-cart-calculator.php; class-checkout.php | https://developers.google.com/merchant/ucp/guides/overview/error-codes | Items (`item_unavailable`, `out_of_stock` incl. quantity above stock), payments, `address_undeliverable`, discount warnings: done. Closed/expired/in-progress sessions and a missing payment instrument are still protocol 4xx (`{code, content}`). No messages yet for why a checkout is `incomplete`. |
| 2 Checkout | Payment decline / failure response | Done | class-payment-handler.php (build_payment_error_payload, decline branch) | https://developers.google.com/merchant/ucp/guides/overview/error-codes | Fixed 2026-12-18: HTTP 200 + `ucp.status=error` + `messages[]`; `payment_declined` (recoverable) for declines, `payment_failed` (unrecoverable) for technical failures / no gateway. Path `$.payment.instruments[0]`. Rest of the checkout payload still to be rewritten (rank 8). |
| 2 Checkout | Idempotency on POST/PUT | Done | class-rest-api.php (complete_session), class-session-manager.php (claim_for_completion) | https://ucp.dev/2026-04-08/specification/checkout-rest/ | 2026-12-18, branch `feat/google-mvp`: `/complete` is protected by an atomic claim (one charge per session; a repeat returns the completed checkout). The `Idempotency-Key` header and table were then built before launch (change log "Idempotency-Key", schema 1.1.0) and hardened in review finding 6: replay of stored results, `409 idempotency_conflict` on a reused key with a different body, 503 when storage fails, 409/429/5xx not stored, optional "Require Idempotency-Key" setting. |
| 2 Checkout | Update with bad line items | Done | class-session-manager.php (update_session) | same | Fixed 2026-12-18 (B12/B19): the whole update is rejected with UCP messages and the stored session is left unchanged (other fields in the same request are not applied either). |
| 2 Checkout | Buyer / `ucp` envelope / links in responses | Done | includes/class-checkout.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: `ucp{version, status, capabilities, payment_handlers}`, `buyer`, `links[]` privacy_policy + terms_of_service, `order{id, label, permalink_url}`. Protocol errors use `{code, content}`. |
| 3 Fulfillment | Shipping options | Done | includes/class-cart-calculator.php | https://ucp.dev/2026-04-08/specification/fulfillment/ | Fixed 2026-12-18, branch `feat/google-mvp`: WooCommerce shipping engine (zones, formulas, classes, free-shipping minimums); one method, one group; option ids are WC rate ids. No free fallback (B9): `address_undeliverable`. Pickup not offered. |
| 3 Discount | Promo codes | Done | class-cart-calculator.php | https://ucp.dev/2026-04-08/specification/discount/ | Fixed 2026-12-18, branch `feat/google-mvp`: WooCommerce coupon validation and math (all restrictions); `discounts.applied[]`; rejected codes as warnings (`discount_code_invalid/_expired/_already_applied/_combination_disallowed`). B20 fixed. Automatic discounts not listed separately. |
| 3 Cart | Cart capability + transfer | Out of scope | settings.php:67 only a toggle | https://developers.google.com/merchant/ucp/guides/overview/cart-overview | Remove the `enable_cart` toggle and the `cart` entry from the profile (discovery.php:93-95, settings.php:67,248, activator.php:108). Currently advertises a capability that is not implemented. |
| 3 Catalog | Search/lookup | Out of scope | none | https://ucp.dev | Not declared; keep it out. |
| 3 Order | Signed order webhooks | Done | class-order-webhooks.php; class-message-signer.php | https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle ; https://ucp.dev/specification/signatures/ | Step 7: POST to `shoppingdataintegration.googleapis.com/v1/webhooks/partners/{partner_id}/events/order` (URL setting), API key in `X-Goog-Api-Key` (stored encrypted), RFC 9421 `sig1` with the ES256 key (raw r‖s, `created`, keyid = profile kid) covering `@method @authority @path content-digest content-type ucp-agent idempotency-key webhook-id webhook-timestamp`; `Content-Digest` sha-256; `UCP-Agent: profile="…/.well-known/ucp"`. Signature verified against the published JWK in a smoke test. |
| 3 Order | Webhook event/payload shapes | Done | class-order-entity.php | https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle | Full order entity on every event (ucp, id, label, checkout_id, permalink_url, currency, line_items with quantity original/total/fulfilled + status, fulfillment expectations/events, adjustments, totals in minor units). Totals: one `fee` line per WooCommerce fee, so the parts add up to the total; tax-inclusive stores send a subtotal that includes tax ("Subtotal (including taxes)") and no tax line, per Google's order-lifecycle guide (review round 3). Line/item ids match the checkout. Events: created (payment complete), shipped (WooCommerce completed; tracking number from Shipment Tracking, tracking URL from its formatted provider link, else the "Tracking URL per carrier" template, filter `cucp_order_tracking`; shipped orders without tracking are flagged on Overview, 2026-12-18 review round 3), delivered (order action or `cucp_order_delivered`), canceled + cancellation adjustment, refund adjustment per refund, `cucp_order_returned` / `cucp_order_disputed`. |
| 3 Order | Webhook retries | Done | class-order-webhooks.php (execute_webhook_dispatch) | https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle | Body frozen at queue time; same Idempotency-Key on every retry. Timeout 10 s; timeouts/408/429/5xx and missing config retried with backoff (30 s doubling, max 1 h) for `webhook_retry_hours` (default 24); other 4xx not retried. Sent in order per order; stale snapshots dropped; failures alerted on Overview. B16 fixed. |
| 3 Order | Order created event | Done | class-order-webhooks.php (on_payment_complete) | https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle | Sent once on `woocommerce_payment_complete` (also for digital orders; whether digital orders skip "shipped" is open question 12). |
| 3 Identity | OAuth 2.0 identity linking | Out of scope | class-discovery.php:96 (toggle only) | https://developers.google.com/merchant/ucp/guides/overview/identity-linking | Remove the `enable_identity` toggle and profile entry (discovery.php:96-98, settings.php:68,252). Note: Google lists OAuth 2.0 as its *recommended API auth method* (Authentication guide); that is request auth (Security row), separate from the identity-linking capability. |
| 3 Loyalty | Loyalty | Out of scope | none | https://developers.google.com/merchant/ucp/guides/overview/loyalty | Optional. |
| 3 AP2 | AP2 mandate | Out of scope | none | https://www.rfc-editor.org/rfc/rfc8785 | Optional; not declared. |
| 3 MCP | MCP / A2A transport | Out of scope | none | https://developers.google.com/merchant/ucp/guides/overview/mcp-transport | REST only. |
| 4 WC mapping | Simple vs variable; concrete variation IDs | Done | class-product-ids.php; class-eligibility.php; class-session-manager.php (resolve_line_items) | https://developers.google.com/merchant/ucp/guides/overview/error-codes | Step 8: variation ids are sold as their own items (title with attributes, variation price, parent image fallback, order line keeps the variation). Variable parents and "any attribute" variations return `item_ineligible`. |
| 4 WC mapping | Sessions in custom table | Done | class-activator.php:42-57; session-manager.php:89-101 | same | Good. |
| 4 WC mapping | Tax from WC engine | Done | class-cart-calculator.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: WooCommerce cart tax (classes, compound, shipping tax). Cache leak removed (B8). |
| 4 WC mapping | Shipping from WC engine | Done | class-cart-calculator.php | same | See Fulfillment row. |
| 4 WC mapping | Stock validation on create/update/complete | Done | class-cart-calculator.php; class-session-manager.php (revalidate_for_completion) | same | Fixed 2026-12-18, branch `feat/google-mvp`: WooCommerce add_to_cart stock/quantity rules on create and update, re-checked at `/complete`. No stock reservation before payment. |
| 4 WC mapping | **Price recalculated from WC, never from agent** | Done | class-session-manager.php (revalidate_for_completion) | same | Fixed 2026-12-18, branch `feat/google-mvp` (B7): re-priced at `/complete`; if the total changed, nothing is charged and the updated checkout is returned with a `totals_changed` warning (`path` `$.totals`; Google code, was our own `price_changed`). The order is still built with `wc_create_order()` + `calculate_totals()`; the charged amount is the cart total (to review in the payments step). |
| 4 WC mapping | Orders via `wc_create_order()`, session ID in meta | Done | class-payment-handler.php:288,262-263,363 | same | HPOS-safe CRUD. Created *before* payment, left as `failed` on decline (clutter). Session ID saved with `_cucp_` meta. |
| 4 WC mapping | HPOS declared and tested | Partial | coalition-google-ucp.php:33-38 | same | Declared. Not tested. Diagnostics (diagnostics.php:227) uses `get_edit_post_link` for order links, wrong under HPOS. |
| 4 WC mapping | Charge via gateway API | Done | class-payment-handler.php (StripePaymentAdapter) | https://developers.google.com/merchant/ucp/guides/overview/native-checkout ; https://docs.stripe.com/google-pay | Step 6, reworked in review round 3: the PaymentIntent is created unconfirmed through the WooCommerce Stripe Gateway plugin with the attempt's idempotency key (session + attempt + amount and currency, not the token), its id is saved on the order (`_cucp_stripe_intent`), the `/complete` claim is re-checked (at least 90 s left on the lock), and only then is it confirmed (card token from the Google Pay token, `error_on_requires_action`). Before a new attempt, earlier orders of the session are reconciled by fetching their saved PaymentIntent id: succeeded is linked only if the metadata, amount and currency match and the latest charge succeeded, is not refunded and not disputed; an unconfirmed PaymentIntent is cancelled before "not paid" is decided; anything else is an unknown outcome (nothing linked, nothing charged). Stripe Search and List remain only for orders created before this change. Lookups are capped at 20 s in total (`cucp_stripe_lookup_seconds`). A charge that lands on a cancelled order is kept in the plugin's own meta (never `_stripe_intent_id`, so the Stripe plugin's auto-refund of cancelled orders does not touch it) and listed on Overview until linked or dismissed. Unknown outcomes (timeout, `api_error`, `idempotency_key_in_use`, `idempotency_error`, `processing`) keep the order and the claim until reconciled. Profile tokenization: `gateway: stripe`, `stripe:version 2018-10-31`, publishable key of the active Stripe mode. Verified in Stripe test mode 2026-12-18 (WooCommerce 11.4.1, Stripe Gateway 11.3.0). |
| 4 WC mapping | Coupon / email / guest defaults | Done | class-payment-handler.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: no `guest@ucp.google.com` fallback; a checkout is only ready with a buyer email. |
| 5 Security | RFC 9421 verify inbound (ES256), Content-Digest | Done | includes/class-signature-verifier.php; class-auth.php (validate_rest_request) | https://ucp.dev/2026-04-08/specification/signatures/ ; https://developers.google.com/merchant/ucp/guides/overview/authentication | 2026-12-19 (version 1.1.4): optional, Security tab "Request signature verification" (off by default, verify when present, required), on top of the API key / OAuth check. See the change log "request signature verification". |
| 5 Security | Sign outbound responses/webhooks | Partial (webhooks done) | class-auth.php (sign_raw); class-message-signer.php; class-order-webhooks.php | same | Order webhooks are RFC 9421 signed with ES256 since step 7. REST responses are not signed (optional in Google's docs). |
| 5 Security | `UCP-Agent` parsing, platform profile fetch, key cache/rotation | Done | includes/class-agent-profile.php | same | Done 2026-12-18: `UCP-Agent` parsing, profile fetch (HTTPS only, trusted-host allowlist, `wp_safe_remote_get`, no redirects, 64 KB cap; review finding 11) and cache for its `max-age`. 2026-12-19 (1.1.4): the same cached fetch keeps every key in `signing_keys[]` (rotation), cached per `Cache-Control` (max 24 h), re-fetched once on an unknown kid or failed check. |
| 5 Security | Idempotency/replay protection | Partial | includes/class-idempotency.php; see Checkout idempotency row | https://ucp.dev/2026-04-08/specification/checkout-rest/ | `/complete` double charge fixed (S3). `Idempotency-Key` table done 2026-12-18. Inbound RFC 9421 verification exists since 1.1.4 (optional); a freshness window for `created`/`expires` and nonces is not checked yet. |
| 5 Security | Auth: API key (`X-API-Key`), OAuth bearer, mTLS | Done | class-auth.php (validate_rest_request), class-secrets.php | https://developers.google.com/merchant/ucp/guides/overview/authentication | 2026-12-18, branch `feat/google-mvp`: `X-API-Key` checked in constant time against an HMAC hash (or `CUCP_API_KEY`); fails closed with no key; old static Bearer removed; `CUCP_API_KEY` must be at least 32 characters (shorter fails closed). OAuth 2.0 client credentials added in review round 3 (class-oauth.php): token endpoint `/wp-json/ucp/v1/oauth/token` (Basic or body credentials, form or JSON, RFC 6749 section 4.4), hashed access tokens with expiry, `Authorization: Bearer` accepted next to `X-API-Key`. Which header Google sends is open question 11 (launch blocker). mTLS is web-server config (to document). |
| 5 Security | Never trust agent prices/totals/stock | Partial | see Woo mapping | n/a | Agent never supplies prices; see WC rows. |
| 5 Security | Admin hardening (caps, nonces, sanitize, escape) | Partial | settings.php:44-50,92 | https://developer.wordpress.org/apis/security/ | Caps + nonces present. Several gaps: see Security findings S5-S9. |
| 5 Security | Secrets at rest | Done | includes/class-secrets.php; admin/class-settings.php (Security tab) | same | Fixed 2026-12-18, branch `feat/google-mvp`: API key stored as a hash only (shown once); private signing key AES-256-GCM encrypted; key from `CUCP_ENCRYPTION_KEY` or `wp_salt()`; options not autoloaded; changed key detected. |
| 5 Security | No PII in logs | Done | class-pii-masker.php; class-logger.php:52-71; class-order-webhooks.php (payload_body, payload_for_display); class-retention.php | same | Every log entry masked (keys + free-text emails, phones, Luhn card numbers, Stripe keys, order keys). Webhook payloads encrypted at rest until delivered, then replaced by a masked copy; responses masked. Daily retention (default 30 days). Step 12. |
| 5 Security | Rate limiting; WAF notes | Partial | docs/production-checklist.md (step 8); admin/class-preflight.php | https://developers.google.com/merchant/ucp/guides/overview/network-and-waf | 1.1.7: WAF, rate-limit, geo-blocking and cache rules for Wordfence, WP Rocket and other firewalls in the production checklist (no IP or User-Agent allowlists, as Google says). Failed-auth rate limit **deferred post-launch**. |
| 5 Security | PCI scope | Partial | class-payment-handler.php | same | Raw card not handled (token only). Tokens are not logged. Good. Sandbox mock accepts anything. |
| 6 Merchant Center | Supplementary feed (generator, URL, schedule) | Done | class-supplementary-feed.php; settings.php (Products & feed tab) | https://developers.google.com/merchant/ucp/guides/overview/merchant-center ; https://support.google.com/merchants/answer/17251586 | Step 9: TSV or XML, one row per simple product/variation (variable parents and unpublished items skipped), built in batches of 200 through Action Scheduler every N hours (default 24) into a protected uploads folder, served at a secret-token URL (`/?cucp_feed=…`, rotatable). Diagnostics shows the last build. |
| 6 Merchant Center | `native_commerce(checkout_eligibility)`, `merchant_item_id`, `consumer_notice`, `variant_option` | Partial | class-supplementary-feed.php | https://developers.google.com/merchant/ucp/guides/overview/merchant-center | `native_commerce(checkout_eligibility:cart_eligibility)` on every row, both flags always (Google overwrites the whole group per upload; `cart_eligibility` setting: true (default) / same as checkout / false); `variant_option`, `item_group_id` and `item_group_title` for variations (none of the option names for "any" variations); optional `price`/`sale_price`/`availability`. Not sent: `merchant_item_id` (checkout and feed ids are the same by design), `consumer_notice` (Google's two pages disagree on the XML element names). |
| 6 Merchant Center | ID mapping (feed ID to checkout ID) | Done | class-product-ids.php; settings.php (Products & feed tab) | https://developers.google.com/merchant/ucp/guides/overview/merchant-center | Step 8: one id template for checkout and feed (`{id}`, `{parent_id}`, `{sku}`, `{parent_sku}` with any prefix/suffix, e.g. `woocommerce_gpf_{id}`, `gla_{id}`), or a custom meta key. Reverse lookup is confirmed by rebuilding the id. Old `id`/`sku` settings map to `{id}`/`{sku}`. Preview table of latest products. Feed plugin still unknown: set the template to match it. |
| 6 Merchant Center | Per-product / category eligibility | Done | class-eligibility.php; admin/class-product-fields.php | https://developers.google.com/merchant/ucp/guides/overview/error-codes | Step 8: excluded product types (default grouped, external, subscriptions, bookings), excluded categories, per-product checkbox (applies to variations), unpurchasable products; filter `cucp_product_ineligible_reason`. Checkout returns `item_ineligible`; drafts/private look like `item_unavailable`. |
| 6 Merchant Center | Account prerequisites: return policy, customer support, good standing, user roles, supplementary feed, Program Addendum | Done (manual) | admin/class-merchant-center-checklist.php; admin/class-diagnostics.php | https://developers.google.com/merchant/ucp/guides/overview/merchant-center ("Merchant Center settings"); https://developers.google.com/merchant/ucp/guides/merchant-center/integration | Configured in Merchant Center, which the plugin cannot read: Overview tab checklist, ticked by the merchant (who and when are stored); health check warns while any item is open. |
| 6 Merchant Center | Google's ineligible product categories (used, refurbished, final sale, pre-order, age-restricted, personalized, freight, services, rentals, virtual items, and the rest of Google's list) | Done | class-eligibility.php (exclusion_reasons, restricted_reason); admin/class-settings.php (exclusion_rules); admin/class-product-fields.php | https://developers.google.com/merchant/ucp/guides/overview/merchant-center ("Product restrictions") | Per product (checkboxes, variations inherit the parent), per category and per product tag (Products tab). Reason `restricted:<key>` → `item_ineligible` and `checkout_eligibility` false. |
| 6 Merchant Center | SLOs (p95 create ≤4 s, update ≤5 s, complete ≤10 s) | Not measured | none | same | No timing, no metrics. Tax/shipping cached 10 min via transient. |
| 7 Testing | PHPUnit / WP_UnitTestCase | Done | tests/phpunit/ (209 tests + on-demand Stripe test-mode tests) | https://make.wordpress.org/cli/handbook/misc/plugin-unit-tests/ | Done 2026-12-18 (branch chore/test-tooling): real WordPress 7.2 + WooCommerce 10.8 + plugin, test DB `ucp_test`. Step 10 (2026-12-18) covers steps 1–9: lock and recovery, secrets/API key/signing keys, checkout shape, tax/shipping/coupons/stock/re-price, Stripe payments (offline stubs), webhooks incl. RFC 9421 verification against the published JWK, item ids/eligibility, feed. Real Stripe test mode on demand (`composer test:stripe-live`). Later work added tests for idempotency, version negotiation, settings, environment, payment outcomes, webhooks delivery and privacy; see the change log for the current count. Still missing: inbound RFC 9421 (deferred post-launch). |
| 7 Testing | ucp-schema in CI; conformance suite | Missing | none | https://github.com/Universal-Commerce-Protocol/conformance | Not run. Result: 0 of N (cannot pass until profile shape is fixed). |
| 7 Testing | Logging and monitoring | Partial | class-logger.php | n/a | WC logger only; no viewer for it, no alerting. |
| 8 Admin | Menu under WooCommerce, caps | Done | settings.php:31-38 | https://developer.wordpress.org/plugins/settings/settings-api/ | |
| 8 Admin | Settings API / one option group per tab | Done | admin/class-settings.php (`register_settings`, `fields`, `sanitize`); includes/class-options.php | same | Step 11: the 11 AGENTS.md tabs; one option per settings tab (`cucp_general`, `cucp_products`, `cucp_checkout`, `cucp_payments`, `cucp_webhooks`, `cucp_feed`, `cucp_logs`), saved through options.php with a per-field sanitize callback, a default and help text with its reference URL. Capabilities and Security are read-only/action tabs. Tests: tests/phpunit/test-settings.php. |
| 8 Admin | Sanitize / validate / help text with reference links | Done | admin/class-settings.php (fields, sanitize) | same | Step 11: every field has a type, sanitize rule, default, help text and reference link; selects are whitelisted. The environment must be chosen and match the Stripe mode (review finding 8). |
| 8 Admin | Feed tab re-posts secrets as hidden fields | Done | admin/class-settings.php | same | Fixed 2026-12-18, branch `feat/google-mvp`: the API key is no longer in any form; it lives on the Security tab (own option). Other settings are still re-posted (see the save-handler row). |
| 8 Admin | Cache invalidation on save | Missing | settings.php:87 | same | Rate/tax transients (`cucp_rate_*`) never cleared on settings or WC changes. |
| 8 Admin | Export/import, uninstall cleanup, multisite | Partial | uninstall.php | same | Uninstall cleanup done (step 12, multisite-aware; order meta kept; `CUCP_KEEP_DATA_ON_UNINSTALL` opt-out). No import/export. |
| 8 Admin | i18n | Partial | all | https://developer.wordpress.org/plugins/internationalization/ | Text domain used; `Domain Path: /languages` declared, folder absent; a few inline JS strings are not translated (settings.php:216-218). `load_plugin_textdomain` never called. |
| 8 Admin | Dashboard tabs per AGENTS.md | Partial | settings.php:135-145 | AGENTS.md | Present: General, Feed (mapping only), Diagnostics. Missing: Overview, Capabilities (checkout/fulfillment/discount/order only), Products, Checkout, Payments, Security, Webhooks, MC feed, Tools. |
| 4 WC mapping | Unknown `handler_id` falls back to Stripe | Done | class-payment-handler.php (resolve_adapter) | https://developers.google.com/merchant/ucp/guides/overview/native-checkout | Step 6: only `gpay` (mapped to Stripe, filter `cucp_payment_handler_map`) is accepted; anything else gets `payment_ineligible` (recoverable, as Google's error-codes page describes it). |
| 8 Admin | Settings save handler resets keys missing from POST | Done (step 11) | admin/class-settings.php (handle_form_actions) | https://developer.wordpress.org/plugins/settings/settings-api/ | Fragile. The handler rebuilds *every* key from `$_POST`, so any form that omits a field silently resets it to its default (checkboxes become `no`). The Feed tab works around it with hidden inputs, and `sandbox_mode` had to be added there too. Fix in the settings rework (rank 14): per-tab option groups via the Settings API. |
| 7 Testing | Old baseline: 3 of 5 tests failed | Done | tests/bootstrap.php, includes/class-auth.php | n/a | Cause was the environment (Windows CLI PHP cannot find `openssl.cnf`), not the plugin. Fixed 2026-12-18 through config: `Auth::openssl_options()` adds `config` when the `CUCP_OPENSSL_CONFIG` constant is defined; the test bootstrap finds `openssl.cnf` automatically. (A runtime `putenv('OPENSSL_CONF')` does not work: OpenSSL reads it at PHP start.) The old standalone script is deleted; all its tests were ported. |
| 3 Order | Webhooks for simulated orders | Done | class-order-webhooks.php (is_ucp_order) | https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle | Step 7: orders with `_cucp_simulated_payment` are never queued. |
| Hygiene | Naming and layout vs AGENTS.md | Done | all | AGENTS.md | `cucp` prefix and `includes/` + `admin/` layout kept; AGENTS.md now matches. Minimums 2026-12-18: PHP 8.2, WP 6.5, WooCommerce 11.0 (raised from 9.0 because the WooCommerce Stripe Gateway needs 11.x); header (`Requires Plugins: woocommerce`, `WC requires at least: 11.0`) and runtime check enforce them. Remaining: `languages/` folder absent. |

## 3. Bugs and spec violations (most severe first)

1. **B1. Discovery profile is not UCP** (class-discovery.php:122-136). No platform can parse the profile, so nothing else will be called. FIXED 2026-12-18 (step 3).
2. **B2. Mock payment always succeeds: FIXED 2026-12-18.** The mock is removed from the Stripe adapter. With no gateway, `/complete` returns HTTP 200 + `payment_failed`, and no order is created. A simulated adapter runs only when the `sandbox_mode` setting is on, the environment is not Production, and no real gateway is available (see section 10).
3. **B3. Money is floats in major units** (session-manager.php:366-482, payment-handler.php:226). Spec requires integer minor units. Rounding errors plus wrong totals on the wire. FIXED 2026-12-18 (step 4).
4. **B4. Line-item request shape** (session-manager.php:319). `item.id` is never read, so real agent calls return "Product not found" (400). FIXED 2026-12-18 (step 4).
5. **B5. Business errors return HTTP 4xx and no `messages[]`** (rest-api, session-manager). Violates Google's error-code guide and risks marking the endpoint unhealthy.
6. **B6. Order webhook endpoint and signature are wrong: FIXED (step 7).** Google endpoint, `X-Goog-Api-Key`, RFC 9421 signature, `Webhook-Id`/`Webhook-Timestamp`, full order entity.
7. **B7. Stale or mixed prices.** Prices captured at session create (price-to-display, tax-mode-dependent) are charged at complete with no re-check (session-manager.php:366, payment-handler.php:226,299). A price/stock change between create and complete is ignored. FIXED 2026-12-18 (step 5: re-priced at `/complete`).
8. **B8. Tax and shipping calculation**: summed rates, no tax classes, cache key rounds subtotal and ignores items (session-manager.php:500). Wrong amounts and cross-cart leakage. FIXED 2026-12-18 (step 5).
9. **B9. Free fallback shipping** when no zone matches (session-manager.php:564-572). Ships anywhere for free, including countries the store does not serve. FIXED 2026-12-18 (step 5).
10. **B10. Cart / identity linking advertised but not implemented** (discovery.php:93-98). Resolution: remove (out of scope). FIXED 2026-12-18 (step 3).
11. **B11. Session expiry mixes timezones** (session-manager.php:67,70,132): `current_time('mysql')` is local, `expires_at` is UTC and compared with `strtotime()` + `time()`. Early or late expiry on non-UTC sites. FIXED 2026-12-18 (step 4).
12. **B12. Update silently ignores invalid line items** (session-manager.php:189-194): FIXED 2026-12-18 with B19.
13. **B13. Declined payment leaves orphan `failed` orders: FIXED (step 6).** The failed attempt is logged (session id, error code, amount, currency) and the unpaid order is deleted. Unpaid orders left by an interrupted attempt are cancelled when a later attempt succeeds.
14. **B14. `cancel_session` cannot find an order** to cancel: `order_id` is only added after completion and completed sessions are rejected (session-manager.php:266-280), so the stock-release code is dead. OBSOLETE 2026-12-18: cancel no longer touches orders (orders exist only after completion).
15. **B15. HPOS order links in admin** use `get_edit_post_link` (diagnostics.php:227).
16. **B16. Webhook attempts mismatch / retry button restarts at 1: FIXED (step 7).** Rows start at 0 attempts; manual resend continues the count.
17. **B17. `PUT` and `POST` share the update route**; README documents PATCH, code accepts all three. FIXED 2026-12-18 (step 4: PUT only).
19. **B19. Unknown or out-of-stock item was a fatal error: FIXED 2026-12-18** (branch `fix/b19-unknown-item`). `resolve_line_items()` now returns `array|\WP_Error` and reports **every** bad item at once as a UCP business error: HTTP 200 + `ucp.status=error` + `messages[]`, with no session created or changed.
    - Codes, from Google's error-codes page (checked 2026-12-18): `item_unavailable` ("Item couldn't be found") and `out_of_stock`.
    - Severity follows Google's `out_of_stock` examples. A single-item checkout is `unrecoverable` with no `path`. A multi-item checkout is `recoverable` with `path: $.checkout.line_items[i]` ("Remove it from your cart to continue"). If no valid item would remain, the multi-item errors are `unrecoverable` (our rule).
    - **Inferred:** Google gives no severity example for `item_unavailable`; the same rule is applied.
    - **Inconsistency to watch:** Google's item paths start with `$.checkout.` but its payment paths don't (`$.payment.instruments[0]`). We follow each example literally.
    - The agent-supplied ID is never echoed back. Out-of-stock messages name the product.
    - Tests: `tests/phpunit/test-rest-line-items.php` (8 REST-level tests); the formerly skipped session-manager test is enabled.
18. **B18. Test script header and usage path** point to `coalition-google-ucp/` and Homebrew PHP: FIXED 2026-12-18 (script replaced by the PHPUnit suite).
20. **B20. Percent coupon with an empty or non-numeric amount is a fatal error** (session-manager.php:463-464, PHPStan `binaryOp.invalid`). `$coupon->get_amount()` is a string; `'' / 100` or `'abc' / 100` throws `TypeError: Unsupported operand types: string / int` on PHP 8 (verified on 8.4; `'10'` works). An agent triggers it by sending the code of an existing percent coupon whose amount is blank, giving HTTP 500. Unlikely but possible. Not fixed yet; fix with the discount rework (use WooCommerce's own discount calculation, not hand-rolled math; see the Discount row). FIXED 2026-12-18 (step 5: WooCommerce coupon math).

## 4. Security findings (ranked)

| # | Severity | Finding | Evidence |
|---|----------|---------|----------|
| S1 | Critical | **No request signature verification.** Authentication is one static shared token; nobody checks RFC 9421 signatures, Content-Digest or `UCP-Agent`. No replay protection. **Partly fixed 2026-12-18:** `X-API-Key` with hashed key. **2026-12-19 (1.1.4):** optional RFC 9421 verification (Security tab). | class-auth.php:41-85 |
| S2 | Critical | **Mock charge path marked orders paid: FIXED 2026-12-18.** See section 10. | class-payment-handler.php |
| S3 | High | **No idempotency or locking on `/complete`.** Concurrent or repeated calls each create an order and charge; the "already completed" check is a read-then-write race. **FIXED 2026-12-18** (atomic claim). | class-rest-api.php:181-205 |
| S4 | High | **Private signing key stored plain in `wp_options` with autoload on.** Loaded into memory on every request and included in DB dumps/backups; also exposed via any option-read bug. **FIXED 2026-12-18** (encrypted, autoload off). | class-auth.php:134 |
| S5 | High | **API key rendered in page HTML** (password input `value=`, plus hidden inputs on the Feed tab), so it ends up in browser autofill and can be copied by anything with DOM access. Stored plain. No rotation record. **FIXED 2026-12-18** (hash only, shown once). | settings.php:215,318 |
| S6 | High | **API key issued at activation and compared as the only secret; no rate limit** on failed attempts. Brute force is only bounded by network. **Partly fixed 2026-12-18:** no key at activation; rate limit deferred. | class-auth.php:72; class-activator.php:104 |
| S7 | Medium | **Static CSRF-like exposure in retry link**: `check_admin_referer( 'cucp_retry_' . $_GET[..] )` uses unsanitized input in the nonce action (diagnostics.php:44). Low impact, but it should be sanitized first. | class-diagnostics.php:44 |
| S8 | Medium · fixed in step 11 (Settings API, `manage_woocommerce` per group, `environment` whitelisted, secrets never re-posted) | **Settings page saves on any `admin_init` request carrying the POST field** and re-posts secrets as hidden inputs; no whitelist validation of `environment` (any string) which also decides whether HTTPS is enforced. | settings.php:50-71 |
| S9 | Medium · fixed (review finding 8: HTTPS in every environment except localhost; no default environment) | **HTTPS is enforced only when `environment` = production, and only for REST.** Discovery and sandbox accept HTTP; default environment is sandbox (activator:101), so a fresh install accepts HTTP bearer tokens. | class-auth.php:24-33 |
| S10 | Fixed (step 12; payload encrypted and privacy exporter/eraser in review finding 10) | **Session IDs/PII.** Full payload (addresses, email) stored in `payload` with 24 h TTL; no purge cron for expired sessions; webhook logs hold full payloads and responses forever. | class-activator.php:42; webhooks.php:276 |
| S11 | Medium | **Webhook target host is filterable** (`cucp_order_webhook_url`) while the request carries a signed body; acceptable if filtered by trusted code, but there is no allow-list. | class-order-webhooks.php:328 |
| S12 | Low | **`Access-Control-Allow-Origin: *` and public cache on discovery** is fine for a public profile, but the profile also exposes `partner_id` and the Google Pay merchant ID. | class-discovery.php:89,149 |
| S13 | Fixed (step 12) | **No uninstall cleanup of keys/tables/options.** | none |
| S14 | Low | **Error messages leak internals** (`$e->getMessage()` returned to the caller). **FIXED 2026-12-18.** | class-payment-handler.php:369 |

SQL: all queries use `$wpdb->prepare()` or `$wpdb->insert/update`; no `eval`. Positive findings.

## 5. Remaining work: re-ranked for Google launch (Google UCP only)

Order is by launch risk: money safety first, then what Google needs to call you at all, then completeness. One item at a time, only when asked.

**Phase 1: Google MVP (branch `feat/google-mvp`, order agreed 2026-12-18).** Remaining effort for one developer: about 6–7 weeks (sum of the estimates below; the earlier "4–6 weeks" heading did not match its own rows).

| Step | Item | Status / effort |
|------|------|-----------------|
| – | ~~Remove the mock-payment path~~ (S2/B2) | Done |
| – | ~~Test tooling~~ (section 11) | Done |
| 1 | ~~`/complete` atomic lock~~ (S3) | Done |
| 2 | ~~Secrets helper + `X-API-Key` (hashed, old Bearer removed) + basic Security tab~~ (S4, S5) | Done |
| 3 | ~~ES256 signing key + profile in the 2026-04-08 shape; cart/identity removed~~ (B1, B10) | Done |
| 4 | ~~Checkout payload: `item.id`, minor units, `totals[]`, statuses, envelope, links~~ (B3, B4, B11, B17) | Done |
| 5 | ~~Prices, tax, shipping, coupons via WooCommerce; stock; re-price at complete~~ (B7, B8, B9, B20) | Done |
| 6 | ~~Google Pay charge via the WooCommerce Stripe Gateway; tokenization config; `payment_ineligible`; B13; lock timeout + admin release~~ | Done |
| 7 | ~~Order webhooks: Google endpoint, RFC 9421 signing, `Webhook-Id`/`Webhook-Timestamp`, full order entity, retries as settings (B6, B16)~~ | Done |
| 8 | ~~Variations + product eligibility (type/category/product); shared item-id format~~ | Done |
| 9 | ~~Merchant Center supplementary feed (`native_commerce`, scheduled, protected URL); configurable item-id format~~ | Done |
| 10 | ~~Tests for steps 1–9~~ | Done |
| 11 | ~~Admin restructure to the AGENTS.md tabs on the Settings API (fixes the save handler)~~ | Done |
| 12 | ~~Log PII masking, retention cron, uninstall cleanup~~ | Done |
| 13 | Conformance + SLO run on staging, ucp-schema validation, fixes | Partial: local conformance run done (see change log); staging run, SLO, ucp-schema pending |

**Post-launch (deferred 2026-12-18 by decision):**
- ~~OAuth 2.0 bearer tokens (client credentials)~~ Done 2026-12-18 (review round 3, schema 1.1.4).
- Failed-auth rate limiting (429 + `Retry-After`).
- ~~Inbound RFC 9421 signature verification (Content-Digest, trusted-host allowlist, signing-key fetch from the platform profile, ES256 verify)~~ Done 2026-12-19 (version 1.1.4, optional). `UCP-Agent` parsing, profile fetch/cache and version negotiation were done 2026-12-18.
- ~~`Idempotency-Key` table for POST/PUT~~ Done 2026-12-18 (moved before launch: the conformance suite tests it).

**Post-merge follow-ups (review round 5, Low findings and nits, logged 2026-12-19):**
- ~~Transient failures (`intent_lookup_failed`, `intent_create_failed`, `intent_not_saved`, `gateway_unavailable`) answer `payment_failed` + `unrecoverable`.~~ Done in 1.1.6: `recoverable`, and not replayed for the same Idempotency-Key.
- `recover_stuck_session()` ignores the return value of `advance_payment_attempt()`. If it returns 0 the session is released on the old attempt and the next /complete gets one needless unrecoverable failure (no money risk).
- `cucp_needs_merchant` entries are cleared only in `recover_stuck_session`; entries for sessions that retention deletes stay. Clear them in retention.
- `charged_after_release_orders()` limit of 200 counts orders already linked; on a long-running store older open alerts can drop out of the list.
- Offer Tools-tab Release only for sessions older than the lock timeout (optional; finding 3 removed the wrong note).
- Lookup budget: `cucp_stripe_lookup_seconds` (up to 60 s) plus the 70 s confirm can exceed the 90 s charge budget. Cap the fetch after a refused confirm by the time left.

**Follow-ups from the native-checkout audit (logged 2026-12-19, not in 1.1.6 or 1.1.7):**
- `context.address_country` (audit item 12): Google's platform can send the buyer's country in the checkout `context` before an address exists. Use it for the first price and tax estimate (and eligibility) when no shipping address is known yet. Google's order of precedence (native checkout guide, 2026-04-08): the fulfillment destination's `address_country` first; then `context.address_country` "to determine initial offer pricing and checkout currency"; then the store's own country, "instead of throwing an error". Update requests don't carry it: read the country from `fulfillment.methods[].destinations[].address_country`. Today the plugin ignores `context` and uses WooCommerce's base country until an address arrives.
- `context.language` (logged 2026-12-19): Google sends a language tag in `context` (example `"en-US"`, on create and update) and says to use it "to localize product titles, shipping labels, and messages returned in the checkout response". Today the plugin ignores it: answers use the site language. To do: switch locale for the request (`switch_to_locale()` when the language is installed; WPML/Polylang product titles where present), fall back to the site language otherwise.
- Minor: 401 answers for signature errors (`SignatureVerifier`, when "Required" or a bad signature) should carry a `WWW-Authenticate` header too, like the credential 401s since 1.1.5 (RFC 9110 section 11.6.1). Which scheme fits a signature failure (`Bearer` with `error="invalid_request"`, or a `Signature` challenge) is to be decided.

**Phase 2: nice to have:** settings export/import, multisite, health/analytics dashboard, tax-inclusive edge cases.

Dropped from the earlier plan (out of scope): cart, identity linking, loyalty, catalog, MCP/A2A, AP2, plugin restructure/rename.

## 6. Open questions

1. Which existing Google feed plugin is on the store? Still unknown. Step 8/9 made the item-id format configurable (template or meta key, with a preview), so only the setting has to be matched once the plugin is known.
2. ~~Which Google auth method?~~ Decided 2026-12-18: `X-API-Key` for launch, OAuth 2.0 post-launch. (It decided the auth step.) Superseded by review round 3: both are built; see question 11.
3. ~~Which PSP?~~ Decided 2026-12-18: WooCommerce Stripe Gateway. The dev site was updated to WooCommerce 11.4.1 + Stripe Gateway 11.3.0 (Stripe 11.x refuses to start on WooCommerce < 11.1). Production needs the same.
4. Are subscription, bookable or personalised products sold? Subscriptions, bookings, grouped and external products are excluded by default (step 8); personalised products need the per-product exclude checkbox or a category exclusion.
5. 2026-04-08 vs 2026-08-25: not compared (latest page unavailable at audit time). Google's updates page mentions a grocery guide for 2026-08-25 and mandatory `Webhook-Id`/`Webhook-Timestamp` headers on the order webhook since June 2026. Re-check the schema diff before coding.
6. Spec still moving: Google's updates page shows changes in each month of 2026 (promo codes, risk signals, loyalty, webhook ack/retry rules). Pin the version and re-audit before launch.
7. **Confirm with Google: Google Pay handler id.** We keep `gpay` (decision 2026-12-18). Google's example profile uses a business-chosen id (a UUID) under `com.google.pay` and echoes it as `handler_id` in `/complete`; the conformance suite's `platforms/google.yaml` expects `google_pay`. Ask Google which value its platform expects before go-live; changing it is one constant (`Discovery::GPAY_HANDLER_ID`) plus `cucp_payment_handler_map`.
8. **Confirm with Google: UCP-Agent.** Google's docs do not say which `UCP-Agent` profile URL Google sends (its profiles are listed at https://ucp.goog/.well-known/ucp.json). Version negotiation runs when the header is sent; keep "Platform version check" on the default until this is confirmed.
9. **Confirm with Google: ucp.goog trusted host.** Platform profiles are only fetched from "Trusted platform hosts" (review finding 11). The default trusts `ucp.goog` and `*.ucp.goog` because Google lists its profiles at https://ucp.goog/.well-known/ucp.json, plus `google.com`, `googleapis.com` and their subdomains. Confirm with Google which host its `UCP-Agent` profile URL uses, and trim the default to it.
10. ~~Judgment calls from the review fixes~~ Accepted 2026-12-18: the payment attempt also advances after Stripe-confirmed no-charge errors and reconciliation "not paid"; existing installs keep their stored environment; the trusted-host default above; the Overview alert counts webhook failures from the last 7 days; the privacy eraser keeps sessions being completed and webhook events not yet delivered.
11. **Confirm with Google (launch blocker): which auth header Google sends.** Google's authentication guide allows an API key in `X-API-Key` or OAuth 2.0 (recommended) sent as `Authorization: Bearer <access token>`. Both are accepted now (review round 3). Confirm with Google which one its platform will use for this merchant and, for OAuth, the token URL and client credentials to register. If it is Bearer, check that the host passes the `Authorization` header through to PHP.
12. **Confirm with Google: do digital orders skip "shipped"?** Google's order-lifecycle guide requires shipped (with tracking number and URL) before delivered and says nothing about digital orders. Today a digital order (no shipping address or shipping line) gets "created", then "delivered" without "shipped" when it is marked completed (class-order-webhooks.php, on_order_completed). Ask whether Google accepts that, or expects something else.
13. **Confirm with Google: shipping line type, `fulfillment` or `fee`?** The native-checkout-api page (2026-04-08) shows shipping as `{"type": "fulfillment", "display_text": "Shipping"}`, but the order-lifecycle examples show it as `{"type": "fee", "display_text": "Shipping"}`. Checkout and order webhooks both send `fulfillment` today (labelled "Shipping" in tax-inclusive stores). Ask which type Google expects on the order entity.
14. **Confirm with Google: `ready_for_payment` and `error` statuses.** Google's checkout overview lists the statuses `ready_for_payment` and `error`, which ucp.dev 2026-04-08 does not have (incomplete, requires_escalation, ready_for_complete, complete_in_progress, completed, canceled). Decision 2026-12-19: keep the ucp.dev statuses (a checkout that can be paid is `ready_for_complete`; errors with no checkout use `ucp.status: error`). Ask Google whether its platform expects either value.
15. **Confirm with Google: status after a failed payment at /complete.** Google's native checkout guide says a /complete that lacks information answers `incomplete` with recoverable messages; for `payment_declined`, `rejected_for_fraud` and `payment_failed` neither that page nor the error-codes page names a status. Since the unreleased fix after 1.1.7 the plugin answers `incomplete` for all of them while the stored session stays `ready_for_complete` (a GET right after says `ready_for_complete`). Ask Google whether that is what its platform expects, or whether GET should say `incomplete` too until the next /complete.

## 7. Sample supplementary feed rows

The plugin has no feed yet. These are *proposed* rows for the supplementary data source. Product IDs are placeholders: they must equal the IDs in the primary feed (open question 1). Only `native_commerce` was confirmed against Google's help page; `merchant_item_id`, `variant_option`, `consumer_notice` and the exact column names were **not** verified and must be checked against the attribute spec before use.

| id | native_commerce[checkout_eligibility] | merchant_item_id | variant_option | consumer_notice | Product | Check |
|----|----|----|----|----|----|----|
| 101 | TRUE | | | | Simple product, in stock | OK once `id` matches primary feed. |
| 202-red-M | TRUE | 202-red-M | color:Red; size:M | | Variation of a variable product | Needs the variation ID (not parent 202) in `id`; only needed `merchant_item_id` if the checkout ID differs from the feed ID. |
| 202 | FALSE | | | | Variable parent | Parent is not buyable; set FALSE or omit (plugin currently accepts it, B-row "Simple vs variable"). |
| 303 | FALSE | | | | Subscription product | Ineligible; omit or FALSE. |
| 404 | TRUE | | | notice_type=prop_65; notice_message=... | Product requiring a California Prop 65 notice | Message escaped for CSV/XML. |

## 8. Settings map: hardcoded values that should be settings

| Hardcoded value | Where | Target tab | Suggested setting |
|---|---|---|---|
| Capabilities always on: checkout/fulfillment/order | Done: `cap_fulfillment`, `cap_discount`, `cap_order` (`cucp_capabilities`) | Capabilities | Checkout is always on. Off removes the capability from the profile and the checkout envelope; fulfillment off makes products that need shipping ineligible; discount off ignores codes; order off stops all webhooks (Google requires them: warning on save, health check fails in Production). |
| Payment handler (Stripe, networks, auth methods, `google_pay`) | discovery.php:101-110 | Payments | Handler list, gateway mapping, networks |
| Stripe as default adapter and fallback | payment-handler.php:156,216 | Payments | Selected gateway; no silent fallback |
| Mock/sandbox payment mode | payment-handler.php:109 | Payments / Tools | "Test mode only" switch, off in production |
| Session TTL default 24 (limit 1–72) | session-manager.php:27; settings.php:64 | Checkout | TTL minutes |
| Shipping fallback "Standard Shipping", 0.00, "3-5 business days" | Removed in step 5 | – | No fallback: rates come only from WooCommerce shipping zones; no rate = `address_undeliverable`. Nothing to configure. |
| Rate cache 600 s | Removed in step 5 | – | Rates are computed by WooCommerce on every request (no plugin cache). |
| Discovery cache `max-age=3600` | Done: `profile_cache_seconds` (General, 60–86400, default 3600) | General | |
| Webhook hosts / path | webhooks.php:327-331 | Webhooks | Endpoint URL, API key |
| Webhook timeout 10 s, max attempts 5, backoff 30 s | webhooks.php:15,345,386 | Webhooks | Timeout, retries, base delay |
| Event subscriptions (all events always on) | Done: `webhook_events` (Webhooks) | Webhooks | Created, shipped, delivered are required by Google and always on; cancellation, refund, return, dispute have switches. |
| Allowed countries/currencies | Countries done: `allowed_countries` (Checkout; empty = WooCommerce ship-to countries). Currency = the WooCommerce store currency. | Checkout | |
| Order status on completion (WC default) | payment-handler.php:260 | Checkout | Status mapping |
| Guest email `guest@ucp.google.com` | payment-handler.php:329 | Checkout | Require real email |
| `unit_price` rounding to 2 dp | session-manager.php:374 | derived | Use currency decimals |
| Rate limits, idempotency retention, IP allow-list | none | Security | New settings |
| Signature enforcement level, allowed platform profiles | none | Security | New settings |
| Log level / retention / PII masking | `debug_logging`, `log_retention_days` in `cucp_logs` (Logs & debugging tab, step 11); masking always on | Logs | Done |
| Feed URL/format/schedule | none | Merchant Center feed | New settings |
| Statement descriptor `substr(blogname,0,22)` | payment-handler.php:60 | Payments | Descriptor |

Proposed final structure (option names keep the `cucp_` prefix): the AGENTS.md tabs (Overview · General · Capabilities · Products & eligibility · Checkout · Payments · Security · Webhooks · Merchant Center feed · Logs & debugging · Tools). One option group per tab (`cucp_general`, `cucp_checkout`, ...) registered through the Settings API, each field with `sanitize_callback`, a default, and help text linking to its reference.

## 9. Next step

Google MVP steps 1–12 and the local part of step 13 are done on `feat/google-mvp` (conformance: 11 failures left, all needing staging or refused by design; ucp-schema: all responses valid). Next, needs a public HTTPS staging site and Google access: order-webhook conformance tests against Google's sandbox, SLO/latency run, Merchant Center UCP integration hub validation. Before launch: set the item-id format (and item_group_id) to match the store's Merchant Center feed plugin, tick the Overview checklist, and confirm the open questions in section 6.

**Plugin folder name (decided 2026-12-19).** Production installs use the folder `wordpress-google-ucp` (release ZIPs are built with it). Staging was installed from a GitHub download as `wordpress-google-ucp-main`, so its release ZIPs use that folder until it is migrated: a ZIP whose folder doesn't match installs a second copy instead of replacing the plugin. To migrate staging later:
1. Deactivate the plugin.
2. Rename the folder to `wordpress-google-ucp` with the file manager (or SFTP).
3. Activate it again (WordPress drops it from the active plugins when its folder changes).

Settings, keys, tables and sessions are kept: deactivation only flushes the rewrite rules. **Never delete the plugin to do this**: deleting runs `uninstall.php`, which removes every plugin option, the signing keys and the plugin's tables.

## 10. Change log

### 2026-12-19: /complete answers `incomplete` when it cannot complete (branch `fix/complete-incomplete-status`, unreleased)

Reference: https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api (Complete checkout session: "set `status` to `incomplete` and include one or more messages in the `messages` array with `severity` set to `recoverable`"; its example answers /complete with `"status": "incomplete"`), https://developers.google.com/merchant/ucp/guides/overview/error-codes (HTTP 200 for payment errors; `payment_declined` / `rejected_for_fraud` recoverable on `$.payment.instruments[0]`). No database change.

- Before: a /complete that could not complete returned the checkout with the messages first but `status` `ready_for_complete`. That matched Google's examples for HTTP 200, `ucp.status` success, codes, severities and paths, but not the status.
- Now: the answer's `status` is `incomplete` when one of the /complete messages is an error: `missing_billing_info`, `payment_declined`, `rejected_for_fraud`, `payment_failed`, `totals_changed` (`RestApi::checkout_with_messages`). Warnings (`checkout_changed`) keep `ready_for_complete`.
- Only the answer changes: the stored session stays `ready_for_complete`, so the next /complete with another payment method or the billing address is accepted without an update first; GET shows the stored checkout. Google's page states `incomplete` for missing information; for declines and failures it gives no status, and the same rule is applied (a /complete that did not complete). Confirm with Google (section 6, question 15).
- Logged: `context.language` next to `context.address_country` (section 5 follow-ups).
- Tests: test-native-checkout.php and test-rest-complete.php updated (answer `incomplete`, stored session and GET `ready_for_complete`, retry completes).

### 2026-12-19: production readiness (branch `chore/production-readiness`, version 1.1.7)

Reference: https://developers.google.com/merchant/ucp/guides/overview/network-and-waf, https://developers.google.com/merchant/ucp/guides/overview/authentication. No database change.

- Token lifetime (staging reported `expires_in` 3600 after setting 300): not a bug. The Security tab form posts `cucp_auth[oauth_token_lifetime]` to options.php, `Settings::sanitize` clamps it to 300..86400 and `OAuth::lifetime()` reads the same key; a fresh staging token still returned 3600, so the value was never stored. New test `test_token_lifetime_saved_from_the_security_tab_form_reaches_the_token_endpoint` covers the whole path.
- Production pre-flight table on the Overview tab (`Admin\Preflight`): environment and Stripe mode, Google Pay merchant ID, `CUCP_ENCRYPTION_KEY`, WP Rocket "never cache" rules (`get_rocket_cache_reject_uri()` or the saved `cache_reject_uri`), server cron (`DISABLE_WP_CRON` and events over 15 minutes late), ship-to countries (US only), plugin folder `wordpress-google-ucp`. Fail in Production when checkout breaks (environment, merchant ID, WP Rocket), notice otherwise; notice in Sandbox.
- docs/production-checklist.md: go-live steps and rollback.
- Tests: test-preflight.php; test-oauth.php.

### 2026-12-19: native checkout gaps from the audit (branch `feat/native-checkout-v116`, version 1.1.6)

Reference: https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api, https://developers.google.com/merchant/ucp/guides/overview/error-codes, https://ucp.dev/2026-04-08/specification/checkout/. No database change (new values live in the encrypted session payload).

- Completed checkouts echo the confirmed instrument in `payment.instruments[]` (/complete and GET): id, handler_id, type, `selected`, display (brand, description, last 4 digits, HTTPS card art) and billing address; never the credential, its token or signals (`Checkout::confirmed_instrument`, stored by `SessionManager::mark_completed`).
- Google Pay merchant ID: the health check fails in Production without one (warning in test mode), and saving General or Payments in Production without one shows a warning (`Diagnostics::google_pay_merchant_check`, `Settings::missing_merchant_id_text`).
- Payment errors at /complete return the checkout (HTTP 200, `ucp.status` success) with the message first, not an error response (`RestApi::checkout_with_messages`). Failures where nothing was charged (no gateway, Stripe unreachable before the confirm) are `payment_failed` + `recoverable` and are not replayed for the same Idempotency-Key.
- WooCommerce emails for a /complete request are deferred (`woocommerce_defer_transactional_emails`, `DeferredEmails`) and sent after the answer by WooCommerce's queue; filter `cucp_defer_emails`.
- The Stripe order-details update runs in the background after the order is paid (Action Scheduler `cucp_describe_payment`); shipping stays on the confirm.
- Google Pay `allowed_auth_methods` is `["PAN_ONLY"]`.
- `missing_billing_info` (recoverable, path `$.payment.instruments[n].billing_address[.field]`) when the instrument lacks the billing fields the handler requires (FULL: street, city, postal code, country; filter `cucp_required_billing_fields`), before any order or charge.
- `quantity_invalid_limit_exceeded` (recoverable, path `$.checkout.line_items[n].quantity`, maximum in the text) when the quantity is over what can be bought while the item is in stock; no stock left stays `out_of_stock`.
- Every checkout total has a `display_text`; links have a `title`.
- `continue_url` on open checkouts (product page for one item, else the shop page) and on error responses with an unrecoverable message; filter `cucp_continue_url`.
- Logged, not done: `context.address_country` (audit item 12), `WWW-Authenticate` on signature 401s, and the `ready_for_payment` / `error` question (section 6, question 14).
- Tests: test-native-checkout.php; test-order-attribution.php, test-checkout-pricing.php, test-order-totals.php, test-payment-handler.php, test-rest-complete.php and test-third-party-compat.php updated; the live Stripe test runs the background job.

### 2026-12-19: Stripe payment details and order attribution (branch `feat/order-attribution`, version 1.1.5; staging build 1.1.2)

- Stripe: the order's details go on the PaymentIntent in an update call (`POST /v1/payment_intents/{id}`, https://docs.stripe.com/api/payment_intents/update). Since 1.1.6 it runs in the background after the order is paid (Action Scheduler hook `cucp_describe_payment`, `StripePaymentAdapter::queue_describe` / `run_describe`), not during /complete; shipping stays on the confirm call. Declined attempts are no longer described. Description `<store name> - Google UCP order #<number>`; metadata `order_id`, `order_number`, `site_url`, `ucp_session_id`, `customer_name`, `customer_email` (the WooCommerce Stripe Gateway's key names, from its `get_metadata_from_order`; note that the gateway puts the order number in `order_id`, here `order_id` is the WooCommerce order id). Stripe merges metadata, so `cucp_session_id` stays for lookups. No `receipt_email`.
- Why an update call and not the create: the create's key is per session attempt (`attempt_key`), and a retry of the same attempt can be a new order (a technical failure deletes the order without advancing the attempt). Order details in the create would send other parameters under the same key, and Stripe refuses that (https://docs.stripe.com/api/idempotent_requests). The update's key is `cucp-{pi}-d{sha256(params)}`, so one key always carries one set of parameters. Its timeout is `DETAILS_TIMEOUT` (5 s); a failure is logged without customer data and the payment goes on. A linked earlier PaymentIntent gets the new order's details too.
- Shipping name, address and phone go in the confirm's `shipping` (https://docs.stripe.com/api/payment_intents/confirm#confirm_payment_intent-shipping). The confirm key gets `-s{sha256(shipping)}` when there is shipping; without it, it is the 1.1.1 key.
- Orders: `created_via` `google-ucp`; Order Attribution through `woocommerce_order_save_attribution_data` (as WooCommerce's own UCP route in 11.4 does) with source type `utm`, source "Google UCP", medium `ucp` (Origin "Source: Google UCP"; the `ai_shopper` type only exists from WooCommerce 11.4, staging runs 11.3.2); never over existing attribution; filter `cucp_order_attribution`. Order note `Placed via Google UCP (session <id>)`. Orders list filter `cucp_origin=google-ucp` (`_cucp_session_id` exists), for HPOS and the posts table.
- Tests: test-order-attribution.php (details, same-attempt retry with identical params per key, same order retried, shipping and confirm key, update failure, linked PaymentIntent, attribution, existing attribution kept, list filter); live: `test_order_details_reach_stripe_and_same_key_retries_are_accepted`, `test_shipping_reaches_stripe_on_the_confirm`.
- REST: a 401 from a UCP route carries `WWW-Authenticate: Bearer realm="ucp"`, with `error="invalid_token"` when a bearer token was sent and is invalid or expired (RFC 6750 section 3); the token endpoint keeps `Basic realm="ucp"` (`RestApi::add_www_authenticate`).

### 2026-12-19: request signature verification (branch `feat/signature-verification`, version 1.1.4)

- Per https://ucp.dev/2026-04-08/specification/signatures/ (REST Request Verification, Error Handling) and https://developers.google.com/merchant/ucp/guides/overview/authentication. New `SignatureVerifier`, called by `Auth::validate_rest_request` after the API key / OAuth check and before version negotiation: a request must pass both.
- Setting "Request signature verification" (Security): off (default), verify when present (invalid signatures rejected, unsigned allowed), required (unsigned rejected too).
- Keys: the profile named in `UCP-Agent` (trusted hosts only, the version-negotiation fetch). Every key in `signing_keys[]` is trusted; cached per `Cache-Control`, 60 s to 24 h; an unknown kid or failed check re-fetches a cached profile once (at most every 30 s per profile) before rejecting.
- ES256 only (raw r||s); `Content-Digest` sha-256 on requests with a body; coverage per the UCP rule (`@method @authority @path`, `@query` with a query string, `content-digest content-type` with a body, `idempotency-key ucp-agent signature-agent` when sent). `tag="web-bot-auth"` needs keyid = the JWK thumbprint; other tags are refused.
- Errors: `401 signature_missing / signature_invalid / key_not_found`, `400 digest_mismatch / algorithm_unsupported`.
- Overview health check shows the mode and the last result; rejections are logged without request data.
- Not done: a freshness window for `created`/`expires` (the spec does not fix one) and component parameters (`;sf`, `;key`, `;req`, `;bs`) are not supported (refused as `signature_invalid`).
- Tests: tests/phpunit/test-signature-verification.php (RFC 9421 Appendix B vectors, RFC 9530 example, end to end).

### 2026-12-19: third-party plugin compatibility (branch `fix/third-party-compat`, version 1.1.1)

- Staging (PixelYourSite active): every checkout create crashed with "Call to undefined method MemorySession::save_data()". `MemorySession` now extends `WC_Session_Handler` and overrides every public method in memory (no sessions table, no cookie); unknown methods are a logged no-op (`__call`). Test: test-memory-session.php (reflection: every handler method is overridden, so a new WooCommerce method fails the test).
- REST guard on every UCP route: a Throwable is recorded with its source plugin/theme/file (`ThirdPartyErrors`, option `cucp_third_party_errors`, last 50) and answers `503 service_unavailable` (UCP protocol error; Google has no business code for merchant-side failures: https://developers.google.com/merchant/ucp/guides/overview/error-codes). An in-memory session is in place for the request (WC()->session is null on REST).
- `/complete`: an error under the claim reconciles the payment at once (forced recovery by recorded PaymentIntent ids) and answers HTTP 200: completed / `payment_failed` recoverable (nothing charged, claim released) / `complete_in_progress` (unknown; the sweep finishes it). The sweep catches errors per session. Recovery that finds a paid order fires `cucp_order_paid_recovered`, which queues `order_created` once.
- Cart calculation: the hooks of every `WC_Cart_Session` are detached during the calculation (the real cart's are restored): no cart cookies, session saves or persistent-cart writes.
- Overview health check "Errors from other plugins" (7 days, by plugin, file:line).
- Tests: test-third-party-compat.php. PHPStan stub `tests/phpstan-woocommerce.stub` (WC()->session nullable).

### 2026-12-19: review round 5 (branch `feat/google-mvp`)

Review: docs/review-round5.md.

- Finding 1 (High): recovery that finds a paid PaymentIntent with no order creates the order from the session (`PaymentHandler::link_without_order`), checks the paid amount and currency against the new order, links the payment (`finalize_paid_order`, order-created webhook) and completes the session. If the session no longer matches the payment, the new order is deleted, the session stays `complete_in_progress` (cancel 409, never expired, kept by retention, skipped by the sweep) with merchant reason `paid_without_order`, and the Overview tab shows "A buyer was charged and has no order". `released_to_link` is removed. Tests in test-deleted-order.php.
- Finding 2 (Medium): `amount`, `charge_status` and `other_session` (a PaymentIntent of another checkout on the order) are merchant reasons: the sweep skips them, the Tools tab shows the reason and offers "Payment handled in Stripe, release". The accept action checks with the same expected amount and currency as reconcile (`expected_payment`). Tests in test-charge-after-release.php and test-payment-outcomes.php.
- Finding 3 (Medium): `record_charge_after_release` does nothing when the order is already paid with the same PaymentIntent (a forced release during the confirm). Test in test-charge-after-release.php.

### 2026-12-18: deleted-order edge case (branch `feat/google-mvp`, schema 1.1.5)

- Every payment attempt's PaymentIntent id is recorded on the session row (`wp_cucp_sessions.payment_intents`, tokens `a{attempt}:{id}`; `ok:{id}` for one the merchant accepted), appended atomically without touching the row version or lock, and read back before the confirm call (no record: nothing is confirmed).
- Every lookup (before a charge and in recovery) fetches the session-recorded ids by id too, so an order that was deleted, trashed or moved to another status no longer hides a payment. Recovery with no unpaid order decides "not paid" only when no PaymentIntent was recorded, or after Stripe said so for each. A payment that went through with its order gone is linked by recovery to a new order (changed in review round 5, see above).
- A retry of the same attempt does not cancel its own PaymentIntent (it is about to confirm it).
- Tests: test-deleted-order.php (deleted and trashed order then retry: no second charge; recovery fetches before "not paid"; unreadable stays unknown; same-attempt retry). Open question 13 added (shipping line type).

### 2026-12-18: review round 4 (branch `feat/google-mvp`)

- A: a confirm refused with any error but a card error is decided by the PaymentIntent's live status (fetched by id); one that already succeeded is linked. A repeated create returns Stripe's saved original response (https://docs.stripe.com/api/idempotent_requests), so the create-replay branches were dead and are removed. The Stripe stub replays saved responses per key like Stripe. Tests: test-refused-confirm.php.
- B: a fully refunded charge counts as no payment. Partly refunded and disputed payments wait for the merchant: Tools tab "Waiting for you", skipped by the sweep, released with "Payment handled in Stripe, release" (accepted PaymentIntent recorded on its order). Tests in test-charge-after-release.php.
- C: checkout totals follow Google's tax-inclusive rule when WooCommerce prices are entered with tax: subtotal with tax and "Subtotal (including taxes)", fulfillment labelled "Shipping", no tax line; line prices and shipping options with tax. Checkout and order totals match. https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api ("Tax-inclusive pricing"). Tests in test-order-totals.php.
- D: order webhook fulfillment line labelled "Shipping" in tax-inclusive stores.
- E: the PaymentIntent id is read back from the database before the confirm call; nothing is confirmed if it did not stick. Test in test-intent-flow.php.
- F: "send shipped again with tracking" fills in the shipped event that had no tracking instead of adding a second one. Tests in test-tracking.php.
- Judgment call: Google does not say whether line prices and shipping option totals include tax; they do here, so the checkout adds up the way the buyer sees it (ucp.dev defines the subtotal as the sum of line item prices).

### 2026-12-18: review round 3 (branch `feat/google-mvp`, schema 1.1.4)

- Findings 1 + 6 (`3d4c26b`): PaymentIntent created unconfirmed with the attempt key, id saved on the order, claim re-checked, then confirmed; reconciliation by id with cancel-before-"not paid"; Search/List only for older orders; lookups capped at 20 s. Tests: test-intent-flow.php, plus 2 live tests (lost confirm response, unconfirmed PaymentIntent cancelled).
- Finding 2 (`9d7097e`): charges after a release kept in the plugin's own meta, never `_stripe_intent_id`; linking expands `latest_charge` and refuses refunded or disputed charges. Tests: test-charge-after-release.php.
- Finding 3 (`dc99cbc`): OAuth 2.0 client credentials (class-oauth.php, table `wp_cucp_oauth_tokens`, Security tab), `Authorization: Bearer` accepted, `X-API-Key` unchanged. Tests: test-oauth.php. https://developers.google.com/merchant/ucp/guides/overview/authentication
- Finding 4 (`04122e8`): tracking URL from Shipment Tracking's formatted provider link, then "Tracking URL per carrier"; Overview warning and order action for shipped orders without tracking. Tests: test-tracking.php.
- Finding 5 (`b94e493`): order webhook totals tax-inclusive per Google (subtotal includes tax, no tax line) and one `fee` line per fee. Tests in test-order-totals.php. https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle
- Lows (`e6189d4`): custom adapter reconciliation needs `cucp_reconcile_charge_result`; Overview alert for charged-after-release orders; no fixed cap on session order lookups; "try again" not stored under its Idempotency-Key; `CUCP_API_KEY` at least 32 characters. Digital orders: open question 12. Tests: test-review-round3-lows.php.
- ~~Not changed: checkout session totals keep a separate tax line in tax-inclusive stores~~ Wrong reason, corrected in review round 4: Google's native-checkout-api page has its own "Tax-inclusive pricing" section for checkout sessions.

### 2026-12-18: conformance round 7, after the review fixes (branch `feat/google-mvp`)

- Scratch site only (DB `ucp_conformance`): "Platform version check" set to Off, because the suite's platform profile is on `http://localhost`, which review finding 11 refuses. The WooCommerce Stripe Gateway was activated there in test mode with no keys, because review finding 8 allows simulated payments only with Stripe in test mode.
- Result: 131 tests, 12 failures, 0 errors, 59 passed (round 6: 11 failures). The one new failure is `test_version_negotiation`. It expects an unsupported version to be rejected, which cannot happen with the check off. The other 11 are unchanged: 9 order-webhook tests that need staging and Google's sandbox, and 2 raw card / mock handler tests refused by design. No PHP warnings or errors.

### 2026-12-18: follow-up to review finding 1: "not paid" is confirmed with the List API (branch `feat/google-mvp`)

- Found by the real Stripe test-mode run: Stripe Search (https://docs.stripe.com/search, eventually consistent) can miss a PaymentIntent on one call after returning it on another. Reconciliation then judged "not paid" and cancelled the charged order. No second charge happened: the next attempt's pre-charge check found the PaymentIntent and linked it to a new order. But the session should have completed on the kept order.
- Now, when Search finds no succeeded PaymentIntent and there was an earlier attempt, the List API (https://docs.stripe.com/api/payment_intents/list, strongly consistent) is read for every PaymentIntent created since 5 minutes before the session's first order, and matched on the `cucp_session_id` metadata. Up to 10 pages of 100. A failed call, or more than that, leaves the outcome unknown: the session stays locked and is never released as "not paid" or charged again.
- Same check before a new charge after an earlier attempt (`lookup_since`).
- This also removes the residual risk noted for review finding 1 (Search lag longer than the lock timeout).
- Tests: test-payment-outcomes.php (+2: Search lag covered by the List API with matching on metadata; List failure stays unknown). The live crash-recovery test now expects completion on the kept order.

### 2026-12-18: review finding 12: tracker contradictions fixed (branch `feat/google-mvp`)

- Rows that still said Idempotency-Key was deferred (Checkout idempotency, Security replay protection, Testing) now say it was built before launch, as section 5 does. `UCP-Agent` parsing and version negotiation (Discovery and Security rows) are marked done; only the platform signing-key fetch and rotation stay deferred with inbound RFC 9421.
- Also brought up to date: outbound webhook signing (RFC 9421 since step 7), admin settings validation (step 11), the test count, and a note that section 1 describes the state at the start of the audit.
- AGENTS.md: the definition of done and the security checklist say inbound RFC 9421 is deferred post-launch (review finding 9).

### 2026-12-18: review finding 11: platform profile fetches cannot reach internal hosts (branch `feat/google-mvp`)

- The `UCP-Agent` profile is fetched only over HTTPS (port 443, no user info) in every environment; the Sandbox exception for HTTP is gone.
- Trusted-host allowlist: new General setting "Trusted platform hosts" (`agent_profile_hosts`, filter `cucp_agent_profile_hosts`). Exact names, or `*.example.com` for subdomains. Default: `ucp.goog, *.ucp.goog, google.com, *.google.com, *.googleapis.com` (Google lists its profiles at https://ucp.goog/.well-known/ucp.json; confirm the host Google sends, open question 8). A profile on another host gets `400 invalid_profile_url` and is never fetched.
- Always `wp_safe_remote_get()` (refuses private, loopback and reserved addresses, also after DNS resolution), no redirects, 5 s timeout, response capped at 64 KB.
- Effect on the local conformance run: the suite's platform profile is on `http://localhost`, so with "Platform version check" on it now gets `invalid_profile_url`. On the scratch site set the check to Off (or serve the profile over HTTPS from a trusted host).
- Tests: test-agent-profile.php (3 new: HTTPS and allowlist in both environments, safe fetch arguments, host list parsing and default; the old "HTTP in sandbox" test is replaced) and test-settings.php (+1: host list normalized on save).

### 2026-12-18: review finding 10: session PII encrypted, privacy exporter and eraser (branch `feat/google-mvp`, schema 1.1.2)

- Session payloads in `wp_cucp_sessions` (buyer name, email, phone, addresses) are encrypted at rest with AES-256-GCM (`Secrets`, the same key as the other stored secrets). A new column `email_hash` (keyed HMAC of the lower-case email) lets privacy requests find a person's sessions without decrypting every row.
- Migration (DB version 1.1.2): existing plain JSON rows are encrypted in batches of 200 and get their email hash. Until then plain rows are still read.
- WordPress privacy tools (https://developer.wordpress.org/plugins/privacy/), new class `Privacy`:
  - Exporter "Google UCP checkout sessions": session id, status, created, order, email, name, phone, shipping address.
  - Eraser: deletes the person's sessions. A session in `complete_in_progress` is kept until it finishes (reported as retained). Stored webhook payloads of the person's orders (found by billing email) are replaced by the masked copy. An event still waiting to be sent to Google is kept until delivered. Orders themselves are covered by WooCommerce's own exporter and eraser.
  - Suggested privacy policy text (Settings > Privacy).
- The Diagnostics session table decrypts, then masks, before showing a payload.
- Not covered: Idempotency-Key results (encrypted, deleted after 48 h, not linked to an email).
- Tests: tests/phpunit/test-session-privacy.php (5: encrypted at rest and on update, migration, exporter, eraser, policy text).

### 2026-12-18: review finding 8: environment, HTTPS and simulated payments (branch `feat/google-mvp`)

- No default environment (`environment` defaults to `''`). Until the merchant chooses Sandbox or Production on the General tab, every UCP endpoint answers `503 cucp_environment_not_set`, a red notice shows on every admin screen, and the header badge reads "Environment not set". Existing installs keep their stored value. The Google Pay environment in the profile is `TEST` unless Production is chosen.
- The environment must match the WooCommerce Stripe Gateway mode: Sandbox = Stripe test, Production = Stripe live (new `Environment` class). Saving a mismatch is refused and the stored value kept (`cucp_environment_mismatch` notice). If Stripe's mode is changed later in its own settings, the endpoints answer `503 cucp_environment_mismatch` and the Environment health check fails, instead of only a Diagnostics warning.
- HTTPS is required in every environment (`403 cucp_ssl_required`), except when the site runs on localhost, `*.localhost` or a loopback address (filter `cucp_is_local_host`).
- Simulated payments only when `sandbox_mode` is on, the environment is explicitly Sandbox and the Stripe gateway is installed and in test mode. The switch cannot be saved on otherwise.
- Tests: tests/phpunit/test-environment.php (7). The test base now runs requests over HTTPS and the Stripe stub's mode can be switched (`WC_Stripe_Mode::$test`).

### 2026-12-18: review finding 7: order webhooks are not lost (branch `feat/google-mvp`, schema 1.1.1)

- Per https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle (order created, shipped and delivered are required).
- New columns `state` (`pending`, `delivered`, `failed`, `superseded`) and `next_attempt_at` on `wp_cucp_webhook_logs`, with a migration (DB version 1.1.1). Existing rows: 2xx become delivered, rows that were tried and gave up become failed, never-tried rows stay pending.
- Retry window instead of an attempt count: an undelivered event is retried until `webhook_retry_hours` after it was queued (Webhooks tab, default 24, 1–72; replaces `webhook_max_attempts`). The delay starts at 30 s and doubles up to one hour. Retried: timeouts, 408, 429, 5xx, and also a missing partner ID or API key, a signing failure, and a payload that cannot be decrypted (these used to drop the event). Other 4xx fail at once.
- Order per order id: an event waits (without using an attempt) while an older event of the same order is pending. When an event finishes, the next one of that order is sent at once. An event older than one already delivered for the same order is dropped as `superseded`, so an older snapshot never overwrites a newer one.
- Each attempt is claimed with `UPDATE ... WHERE attempts = n`, so two runs of the same attempt cannot both send.
- The 5-minute sweep (`cucp_recover_stuck_sessions`) also re-queues pending events whose scheduled action was lost.
- Retention never deletes pending events.
- Overview: an error notice when events failed in the last 7 days or are being retried, and a new health check "Order webhook delivery". "Retry now" reopens a failed event; delivered events are not resent.
- Tests: test-order-webhooks.php (+12: re-queue while not configured, retry window and the one-hour cap, unreadable payload kept, events sent in order, stale snapshot dropped, admin retry, duplicate run, sweep, Overview alert, retention, migration, retry setting).

### 2026-12-18: review finding 6: idempotency per 2026-04-08 (branch `feat/google-mvp`)

- Storage failure answers `503 idempotency_unavailable` (fail closed) and the request does not run. That covers a failed claim, a claimed key that cannot be read back, and a stored result that cannot be decrypted (these were 409). If the result cannot be stored after the request ran, the key is freed so a retry runs again.
- Not stored, so a retry runs again: 409 (e.g. "already being completed"; the retry must see the completed checkout), 429, 5xx and `complete_in_progress`.
- Missing `Idempotency-Key` on POST/PUT is always logged. New General setting "Require Idempotency-Key" (`idempotency_required`, default off) rejects such requests with `400 idempotency_key_required`. It stays off until the logs show that Google always sends the header.
- Tests: test-idempotency.php (+4: storage failure 503 and not run, unreadable result 503, 409 not stored, missing key logged / rejected when required).

### 2026-12-18: review finding 5: stuck sessions recover by themselves (branch `feat/google-mvp`)

- Action Scheduler job `cucp_recover_stuck_sessions`, every 5 minutes (`SessionManager::sweep`). It runs the reconciliation of `recover_stuck_session()` on every `complete_in_progress` session older than the lock timeout: paid sessions complete, confirmed unpaid ones are released, unknown ones wait for the next run. A platform following with GET sees the outcome without calling `/complete` again (the spec forbids polling with Complete).
- Idempotency: a key whose request never finished (`status_code` 0, e.g. a PHP fatal error) is treated as abandoned after the lock timeout. The retry with the same key runs instead of getting `409 idempotency_in_progress` for 48 h. The daily cleanup also removes such rows.
- Uninstall unschedules the job.
- Tests: tests/phpunit/test-stuck-sweep.php (5).

### 2026-12-18: review finding 3: the order is the approved checkout (branch `feat/google-mvp`)

- The order is built from the same calculation as the session.
  - `CartCalculator::calculate()` gets an optional callback that runs on the live, calculated cart.
  - `PaymentHandler` copies that cart into the order with WooCommerce's checkout helpers (`create_order_line_items`, `create_order_fee_lines`, `create_order_shipping_lines`, `create_order_tax_lines`, `create_order_coupon_lines`) and the cart totals, as `WC_Checkout::set_data_from_cart` does.
- What that fixes:
  - Cart fees are now on the order.
  - Line totals come from the cart, not from a per-unit rounded price.
  - Tax stays on the approved shipping address. There is no `calculate_totals()` against the Google Pay billing address, which is still stored as the billing address.
  - The chosen rate is the order's shipping line. Order items keep the checkout line and item ids.
- Before charging: if an approved discount code is missing from the order (or an extra one appears), there is an item problem, or the order total differs from the approved session total, the order is deleted, nothing is charged, and the response is `totals_changed` (recoverable). The amount charged is the order total.
- Bug found by the new tests: a non-default shipping option was ignored. WooCommerce keeps a chosen rate only while the session's `previous_shipping_methods` and `shipping_method_counts` match, and the throwaway cart's session cleared them after each calculation. So the totals used the first rate while the response named the chosen one. Fixed in `CartCalculator`.
- Tests: tests/phpunit/test-order-totals.php (6: fee, tax-inclusive rounding with a billing address in another state, chosen rate, coupon line, coupon that stops applying, total mismatch). test-payment-handler now uses real sessions (its fake 50.00 session no longer matched an order, as intended).

### 2026-12-18: review findings 1, 2, 4: unknown payment outcomes, lock floor, status guards (branch `feat/google-mvp`)

- Unknown outcome: a Stripe exception or timeout (the WooCommerce Stripe Gateway uses a 70 s timeout), an `api_error`, `idempotency_key_in_use`, an `idempotency_error` (the key was already used with other parameters, so an earlier request may have charged), or a `processing` / `requires_capture` PaymentIntent no longer counts as failed. The order stays pending (`_cucp_payment_unknown`, order note), the session stays `complete_in_progress`, and the response is the checkout in `complete_in_progress`, which is not stored under an Idempotency-Key.
- Reconciliation (`PaymentHandler::reconcile_session`, called by `SessionManager::recover_stuck_session` after the lock timeout):
  - The stuck row is re-claimed atomically first, so only one process reconciles it.
  - Then: a paid order, or a succeeded PaymentIntent with metadata `cucp_session_id` (Stripe Search), completes the session on the kept order with no new charge.
  - Confirmed none: the unpaid orders are cancelled, the attempt advances, and the session goes back to `ready_for_complete`.
  - Lookup failed or still processing: the session stays locked (outcome `unknown`).
- Stripe idempotency key: `cucp-<session>-a<attempt>-<hash of amount and currency>`, so it no longer depends on the token. The attempt advances only after Stripe confirmed nothing was charged: a `card_error` decline, `requires_action`, `invalid_request_error`, or reconciliation finding no payment.
- Lock timeout: minimum and default 180 s (was 30 s and 120 s), above Stripe's 70 s request timeout plus the Search lag.
- Status guards: update, cancel, `mark_completed` and the `/complete` revalidation write with `WHERE status IN (...)`. A PUT or cancel that loses the race to a `/complete` claim gets 409 and changes nothing.
- Tests: tests/phpunit/test-payment-outcomes.php (11: simulated Stripe timeout, api_error/processing, reconciliation paid / not paid / unknown, double recovery, PUT and cancel races, mark_completed guard, idempotent replay). Updated: test-stripe-payments (key per attempt), test-complete-lock and test-settings (180 s floor). A mutation check (guards removed) makes both race tests fail.

### 2026-12-18: Merchant Center checklist on the Overview tab (branch `feat/google-mvp`)

- Per https://developers.google.com/merchant/ucp/guides/overview/merchant-center ("Merchant Center settings": "You must define your return policies in Merchant Center"; "You must set your customer support information in Merchant Center") and the integration guide: manual checklist with return policy (https://support.google.com/merchants/answer/14011730), customer support (https://support.google.com/merchants/answer/13661344), account in good standing with free-listing approvals, Standard + Performance and insights roles, supplementary feed added, UCP Program Addendum agreed.
- Stored in `cucp_mc_checklist` (who confirmed, when; removed on uninstall); `manage_woocommerce` and nonce checked. New health check "Merchant Center setup" warns while items are open.
- Tests: tests/phpunit/test-merchant-center-checklist.php (5).

### 2026-12-18: feed sends the full native_commerce group and item groups (branch `feat/google-mvp`)

- Per https://developers.google.com/merchant/ucp/guides/overview/merchant-center: "The `native_commerce` attribute group is fully overwritten with each upload ... You must include all applicable flags in every update, or missing flags will be erased." Every row now carries `checkout_eligibility` and `cart_eligibility` (TSV column `native_commerce(checkout_eligibility:cart_eligibility)`, values like `true:true`; XML `<g:native_commerce>` with both). The flags are forced back in after the `cucp_feed_row` filter.
- New setting `cart_eligibility` (Merchant Center feed tab): true for every item (default, Google's default when omitted), same as checkout eligibility, or false.
- Variations: `item_group_id` (the variable product's id in the item-id format, e.g. `woocommerce_gpf_12`, max 50 characters, filter `cucp_feed_item_group_id`) and `item_group_title` (its name, max 150) per https://support.google.com/merchants/answer/6324507 and https://support.google.com/merchants/answer/17085146; setting "item_group_id / item_group_title" (default on). Supplementary values override the main feed, so the group id must match the main feed plugin's.
- Tests: test-supplementary-feed.php (+2, existing ones updated).

### 2026-12-18: Google's ineligible product categories (branch `feat/google-mvp`)

- Per https://developers.google.com/merchant/ucp/guides/overview/merchant-center ("Product restrictions": "Ensure these items have `native_commerce(checkout_eligibility)` empty or set to `FALSE`"): `Eligibility::exclusion_reasons()` lists Google's categories: used, refurbished, final sale, pre-order, age-restricted, personalized, freight/special shipping, services, rentals, virtual items, plus subscriptions, installments, bundled services, gifting, in-store activation, software dependency, prohibited.
- Set per product (product edit screen, meta `_cucp_exclusion_reasons`; variations inherit the parent's), or per category and product tag (Products tab, setting `exclusion_rules`: one row per reason, categories and tags in one list).
- A match gives reason `restricted:<key>`: `item_ineligible` at checkout, `checkout_eligibility` false in the feed, shown in the Products tab preview.
- Tests: tests/phpunit/test-exclusion-reasons.php (7).

### 2026-12-18: version negotiation (branch `feat/google-mvp`)

- Per https://ucp.dev/2026-04-08/specification/overview/ (Negotiation, Request-Time Validation): the `UCP-Agent` header (`profile="..."`, RFC 8941) names the platform profile; it is fetched (no redirects, 5 s timeout, `wp_safe_remote_get` in Production, HTTPS only in Production) and cached for its `max-age` (floor 60 s, cap 1 day). Its `ucp.version` must be ours or in `cucp_supported_versions`, else `422 version_unsupported`. Unfetchable: `424 profile_unreachable`; bad URL: `400 invalid_profile_url`; no valid `ucp.version`: `422 profile_malformed`.
- Setting "Platform version check" (General): check when the header is sent (default), require the header, or off. Google does not document its `UCP-Agent` value (open question 8), so the header is not required by default.
- Runs after the API key check (`Auth::validate_rest_request` → `AgentProfile::validate`).
- Conformance round 5: 11 failures, 0 errors (was 15): the idempotency (3) and version-negotiation (1) tests pass. Left: order webhooks to the platform (9, need staging and Google's sandbox) and raw card / mock handler (2, refused by design).
- Tests: tests/phpunit/test-agent-profile.php (6).

### 2026-12-18: Idempotency-Key (branch `feat/google-mvp`, schema 1.1.0)

- Per https://ucp.dev/2026-04-08/specification/checkout-rest/ (Specific Header Requirements): with an `Idempotency-Key`, a repeat with the same body returns the stored result (same status and body); the same key with a different body is `409` `idempotency_conflict` and is not executed; a request still running is `409` `idempotency_in_progress`. Without the header requests run normally (the binding says SHOULD).
- Applies to create, update, complete and cancel. Keys are scoped by method + route (the session id is in the route). The body is compared after sorting object keys. 5xx results are not stored, so a retry runs again; an exception releases the key.
- New table `wp_cucp_idempotency` (lookup = sha256 of method, route and key; request hash; status; response). Stored responses contain buyer data and are encrypted (`Secrets`, AES-256-GCM). Kept 48 h (`Idempotency::RETENTION_HOURS`, filter `cucp_idempotency_retention_hours`, never under the spec's 24 h); removed by the daily retention cleanup and dropped on uninstall.
- Migration: schema version 1.1.0 (`Activator::DB_VERSION`); `Activator::maybe_upgrade()` runs dbDelta on `init` when the stored `cucp_db_version` is older, so updates without reactivation get the table. Plugin version 1.1.0.
- Tests: tests/phpunit/test-idempotency.php (8).

### 2026-12-18: ucp-schema validation (branch `feat/google-mvp`)

- Tool: ucp-schema 2.2.0, the official Windows release binary (SHA-256 checked against the release's `SHA256SUMS`; building from source with the Rust GNU toolchain failed for lack of MinGW binutils). https://github.com/Universal-Commerce-Protocol/ucp-schema
- Valid (self-describing, `--response`): create, update, read, complete, cancel checkout responses and the `GET /orders/{id}` response; the profile's `ucp` object against `ucp.json#/$defs/business_schema`; the business-error envelope against `ucp.json#/$defs/error` and its message against `types/message_error.json`.
- Fixed: the `ucp.capabilities` entries of checkout and order responses carried only `version`. Valid per `capability.json#/$defs/response_schema`, but not self-describing, so the tool could not compose the fulfillment/discount schemas. They now carry the same `version`/`spec`/`schema`/`extends` as the profile (`Discovery::capability_entry()`).
- `--strict true` (unknown fields rejected): order, create, update and complete pass once the Google Pay handler `config` is removed; with it, strict mode rejects every `config` field because the handler's config schema is Google's (pay.google.com) and is not composed by the tool. Not a defect of the response.

### 2026-12-18: Google MVP step 13 (local part), UCP conformance suite (branch `feat/google-mvp`)

- Suite: https://github.com/Universal-Commerce-Protocol/conformance (head of 2026-12-18, `ucp-sdk` 0.4.6), run against a throwaway local copy (own database `ucp_conformance`, PHP built-in server on localhost:8182, flower-shop fixtures as WooCommerce products/coupons/zones, simulated payments). The `ucp` site database was not used.
- Local-only shim: the suite sends no platform credentials (RFC 9421 request signing is not covered yet), so a mu-plugin in the throwaway site adds `X-API-Key`. The plugin is unchanged.
- Rounds: 1) 49 failures + 1 error · 2) 24 + 2 · 3) 20 + 2 · 4) 15 + 0 (131 tests, 60 skipped for optional fixtures/capabilities).
- Fixed:
  - **Fatal error on every pricing request** (HTTP 500 after the JSON was sent): the throwaway `WC_Cart`'s `WC_Cart_Session` stayed hooked into `shutdown` and called `get_cart_hash()` on the restored (null) cart. `CartCalculator` now removes the session hooks it added. Not visible in PHPUnit (no shutdown); regression test added.
  - Incomplete checkouts now say what is missing: `missing_buyer_info` (`$.buyer.email`) and `missing_fulfillment_info`, recoverable (Google error codes); closed checkouts do not carry them.
  - Applied discount codes are echoed as the platform sent them (WooCommerce lowercases).
  - `GET /orders/{id}` (UCP 2026-04-08 REST binding `get_order`): the order entity, UCP orders only (others 404), 404 while the order capability is off.
- Remaining failures and why:
  - Order webhooks to the platform (9): we send to Google's fixed endpoint only (Google's design), never for simulated payments, HTTPS only. Needs staging with real test payments and Google's sandbox.
  - Idempotency-Key replay/409 (3): deferred post-launch (decision 2026-12-18).
  - Version negotiation via the `UCP-Agent` profile (1): needs profile fetch, part of the deferred inbound-auth work.
  - Raw card credential / `mock_payment_handler` (2): refused by design (Google Pay tokens only; no raw card data).
- `--platform=google` fails before running: the suite's `platforms/google.yaml` requires a handler named `google_pay`. Google's own example profile uses a business-chosen id (a UUID) under `com.google.pay` and echoes it as `handler_id` (https://developers.google.com/merchant/ucp/implementation/2026-04-08/publish-profile). Ours is `gpay`; kept. Confirm with Google.
- ucp-schema not run yet: it is a Rust tool (`cargo install ucp-schema`) and Rust is not installed here. Responses were checked by the suite's SDK models (pydantic, generated from the schemas).

### 2026-12-18: capability switches and settings from section 8 (branch `feat/google-mvp`)

- Capabilities tab: switches for fulfillment, discount and order webhooks (`cucp_capabilities`), reflected in `/.well-known/ucp` and in the checkout `ucp` envelope. Checkout is always on. Settings stored before this change keep everything on (`Options::value()` falls back to defaults).
- Google requires order webhooks ("you must push status updates to Google using the order webhook", https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle), so the order switch defaults to on, warns when saved off, and fails the Production health check. Per-event switches exist only for the recommended events (cancellation, refund, return, dispute); created, shipped and delivered cannot be switched off while order webhooks are on.
- Fulfillment off: products that need shipping are ineligible (`needs_shipping` → `item_ineligible`, and ineligible in the feed); the feed is rebuilt on save. Discount off: promo codes are ignored.
- New settings: profile cache time (General), ship-to countries (Checkout; destinations outside get `address_undeliverable` on `$.fulfillment.methods[0].destinations[0].address_country`).
- The checkout response's order permalink now goes through `cucp_order_permalink` like the webhook entity.
- Tests: tests/phpunit/test-capabilities.php (10) and a settings sanitize test. Suite 123 tests.

### 2026-12-18: Google MVP step 11, settings tabs (branch `feat/google-mvp`)

- Admin page rebuilt on the WordPress Settings API (https://developer.wordpress.org/plugins/settings/settings-api/) with the AGENTS.md tabs: Overview · General · Capabilities · Products & eligibility · Checkout · Payments · Security · Webhooks · Merchant Center feed · Logs & debugging · Tools.
- Settings split from the single `cucp_settings` array into one option per tab (`Options`, includes/class-options.php). `Options::maybe_migrate()` copies the old values once (the `sku`/`id` mapping becomes an item-id format) and records `cucp_options_version`; `cucp_settings` is kept for rollback and removed on uninstall.
- Every field has a typed sanitize callback, a default and help text with its reference URL. Saving one tab can no longer change another. `manage_woocommerce` is required per option group (`option_page_capability_*`).
- Rules kept on save: Production turns sandbox mode off; an invalid item-id format keeps the previous one; the webhook URL must be HTTPS.
- Bug fixed: `esc_url_raw` removed `{partner_id}` from saved webhook URLs.
- Moved: the webhook API key form is now on the Webhooks tab; diagnostics are split into Overview (health checks) and Tools (stuck sessions, rewrite flush, new "Run data retention cleanup now", live profile). Logs & debugging shows recent sessions and webhook deliveries. The old `?tab=diagnostics` link opens Overview.
- Tests: tests/phpunit/test-settings.php (migration, tab isolation, validation, capability, rendering, no secrets in options or HTML).

### 2026-12-18: Google MVP step 10, tests for steps 1–9 (branch `feat/google-mvp`)

- New test files: `test-stripe-payments.php` (12), `test-complete-lock.php` (7), `test-order-webhooks.php` (10), `test-secrets-and-keys.php` (5), `test-checkout-pricing.php` (9), `test-products-eligibility.php` (12 incl. data sets), `test-supplementary-feed.php` (5). Suite: 103 tests, 634 assertions.
- Stripe: offline stubs of the WooCommerce Stripe Gateway classes (`tests/phpunit/stubs/`), loaded by default with "connected" off unless a test opts in. Real Stripe TEST mode only on demand: `CUCP_STRIPE_TEST_SK=sk_test_… CUCP_STRIPE_TEST_PK=pk_test_… composer test:stripe-live` loads the real plugin (`tests/phpunit/live/`, group `stripe-live`, excluded from `composer test`); live keys are refused, keys are only filtered in memory, only api.stripe.com is reachable.
- Bugs found by the new tests and fixed:
  - **Saving the "Products & feed" tab wiped the General settings** (partner id, privacy/terms URLs, webhook URL, environment → sandbox). Introduced in step 9: the feed-button handler broke the `if/elseif` chain, so the General save ran with empty fields after every Products save. `admin/class-settings.php` handles exactly one form per request again.
  - **SKU-based item ids with two SKU placeholders could not resolve** when a SKU contains the separator (e.g. `shop-{parent_sku}-{sku}` with SKU `MUG-1`). `ProductIds::by_format()` now tries the other splits; every match is still confirmed by rebuilding the id.

### 2026-12-18: Google MVP step 12, privacy (branch `feat/google-mvp`)

- `PiiMasker`: masks values under personal-data and secret keys at any depth (email, phone, names, company, street/locality/postal code, token, credential, API keys, authorization, card, IP, user agent, tracking number, order key); emails become `j***@e***.org`. In free text it masks emails, phone numbers (9–15 digits with `+` or separators; ISO dates, bare ids and amounts are left alone), Luhn-valid card numbers, Stripe keys and WooCommerce order keys.
- `Logger` masks every entry (message and context) before writing, so no call site can leak PII.
- Webhook log: the order entity is stored encrypted (`Secrets`, AES-256-GCM) while pending, so retries still send the exact bytes; after a 2xx it is replaced by a masked copy. Response bodies are masked. Diagnostics shows session payloads masked.
- Retention: setting `log_retention_days` (General, default 30, 1–365). Daily Action Scheduler job `cucp_retention_cleanup` deletes webhook log rows and expired sessions older than that (sessions with a completion in progress are kept). WooCommerce log files follow WooCommerce's own retention.
- `uninstall.php`: drops both tables, deletes all `cucp_*` options and transients, unschedules the plugin's Action Scheduler jobs, removes the feed files and the per-product exclude flag; keeps order meta. Multisite: every site. Opt-out: `define( 'CUCP_KEEP_DATA_ON_UNINSTALL', true )`.
- Tests: `tests/phpunit/test-privacy.php` (masking, logger, encrypted/masked webhook payload, retry keeps the encrypted payload, retention, uninstall). Table drop verified separately on `ucp_test` (the WordPress test case turns DROP TABLE into a temporary-table drop).

### 2026-12-18: Google MVP step 9, supplementary feed (branch `feat/google-mvp`)

- `SupplementaryFeed`: `id` + `native_commerce(checkout_eligibility)` (lowercase true/false, from `Eligibility` and stock) for every published simple product and variation, same ids as checkout (`ProductIds`); optional `variant_option` (default on; skipped for "any" variations so a group shares one set of option names) and `price`/`sale_price`/`availability` (default off).
- TSV (default) or XML (RSS 2.0, `g:` namespace). Built in batches of 200 by Action Scheduler (`cucp_feed_build`), recurring every `feed_interval_hours` (default 24), plus "Generate feed now" and on settings save. Written to `uploads/cucp-feed/` (deny-all `.htaccess`, file name derived from the token) and served only at `/?cucp_feed=<40-char token>` with `hash_equals`; "New feed URL" rotates the token.
- Settings on the Products & feed tab (feed on/off, format, columns, interval, URL, last build stats); Diagnostics warns when the feed is off or stale.
- Open: Google documents both `true/false` and `TRUE/FALSE` (lowercase used, per the attribute help page); no documented way to clear values in a supplemental source.

### 2026-12-18: Google MVP step 8, variations and eligibility (branch `feat/google-mvp`)

- `ProductIds`: one Google item-id format for checkout and feed (template with `{id}`, `{parent_id}`, `{sku}`, `{parent_sku}` and any prefix, or a custom meta key); lookups are confirmed by rebuilding the id, so a wrong prefix or junk never matches.
- `Eligibility`: variable parents, "any attribute" variations, excluded types (default grouped, external, subscription, variable-subscription, booking, accommodation-booking), excluded categories, per-product "Exclude from Google UCP checkout" (product edit screen; applies to variations), not purchasable. Checkout returns Google's `item_ineligible`; unpublished products return `item_unavailable` without their name.
- Variations: title with attributes, variation price, parent image fallback; order line keeps the variation.
- Admin: "Products & feed" tab replaces "Feed & Product Mapping" (ID source/format, eligibility, preview of latest products' ids). The save handler now saves only the submitted tab's fields (no hidden copies of other tabs).

### 2026-12-18: Google MVP step 7, order webhooks (branch `feat/google-mvp`)

- New `OrderEntity` (full UCP order from a WooCommerce order; append-only fulfillment events and adjustments in order meta) and `MessageSigner` (RFC 9421 + RFC 9530 Content-Digest, ES256 raw r‖s).
- `OrderWebhooks` rewritten: Google endpoint with `{partner_id}` (setting `webhook_url`), `X-Goog-Api-Key` (Security tab, encrypted, or `CUCP_WEBHOOK_API_KEY`), `UCP-Agent`, `Idempotency-Key`, `Webhook-Id`, `Webhook-Timestamp` (RFC 3339 per Google's docs; decided 2026-12-18 to follow Google where ucp.dev differs), signature.
- Events: order created (payment complete, once), shipped, delivered (order action "Google UCP: send delivered"), canceled + cancellation, refund, return/dispute hooks. Simulated orders never sent. Unconfigured endpoint/key: event logged as `not_configured`, resend from Diagnostics later.
- Retries: setting `webhook_max_attempts` (default 5), 429/5xx/timeouts only, frozen body (replaced by a 24 h retry window, see review finding 7). B16 fixed. Diagnostics shows errors and a webhook health check; log times are UTC.
- Order items now keep the checkout line id and item id (`_cucp_line_item_id`, `_cucp_item_id`); simulated-order meta is set before `payment_complete()`.
- `permalink_url`: WooCommerce's guest-accessible order-received page with the order key (decided 2026-12-18; filter `cucp_order_permalink`). Open: no sandbox endpoint is documented by Google; webhook payloads are masked since step 12.

### 2026-12-18: Google MVP step 6, payments (branch `feat/google-mvp`)

- Google Pay charged through the WooCommerce Stripe Gateway plugin (PaymentIntents, 3DS-required cards declined as recoverable, idempotency key per session + token + amount, no `receipt_email`). The order gets payment method `stripe`, `_stripe_intent_id` and the charge id, so refunds can go through the Stripe plugin.
- Double-charge guard: before every charge, Stripe Search looks up a succeeded PaymentIntent with `metadata.cucp_session_id`; if found, it is linked to the order and nothing is charged. If an earlier attempt left an unpaid order and the lookup fails, the charge is refused (`payment_failed`).
- Error codes per Google's list: `payment_declined` (Stripe `card_error`), `rejected_for_fraud` (decline code `fraudulent`), `payment_failed` (technical: invalid keys, API errors, network), `payment_ineligible` (unknown handler), `totals_changed` (replaces `price_changed`).
- B13: failed attempts are logged (session id, error code, amount) and their unpaid order deleted.
- `/complete` lock timeout (setting `complete_lock_timeout`, default 120 s): a stale lock is recovered on the next `/complete` (paid order found → completed; else back to `ready_for_complete`). Diagnostics lists stuck sessions with a "Release stuck session" button (nonce, `manage_woocommerce`). Lock timestamps are now UTC.
- Diagnostics: Stripe connected/mode, publishable key, stuck sessions.
- Verified against Stripe test mode (WooCommerce 11.4.1, Stripe Gateway 11.3.0): Google Pay token with `tok_visa` and bare `tok_mastercard` complete; `tok_chargeDeclined`, insufficient funds, expired card and `tok_threeDSecure2Required` → `payment_declined` (no order left); `tok_chargeDeclinedFraudulent` → `rejected_for_fraud`; retry after a decline completes; unknown handler → `payment_ineligible` with no PaymentIntent; a charge followed by a simulated crash is found by Stripe Search (~30 s) and linked on retry with another card: one PaymentIntent, no second charge, stale order cancelled. Suite, PHPStan and PHPCS pass on WooCommerce 11.4.1.

### 2026-12-18: Google MVP steps 1–5 (branch `feat/google-mvp`)

Built functionality first by decision; tests for the new behaviour are deferred (step 10). The existing suite was moved to the new request/response contract and passes after every step (35 tests).

- Step 1 `1ac7edd`: atomic claim on `/complete` (S3).
- Step 2 `71f52be`: Secrets helper, `X-API-Key` auth, Security tab (S4, S5; S6 partly).
- Step 3 `16ed89b`: ES256 key, 2026-04-08 profile, cart/identity removed (B1, B10).
- Step 4 `6af1af4`: checkout payload rewrite (B3, B4, B5 partly, B11, B17, S14).
- Step 5 `00164eb`: WooCommerce engines for price, tax, shipping, coupons, stock (B7, B8, B9, B20).
- Test environment: leftover MyISAM WooCommerce tables in `ucp_test` ignored the per-test rollback (order items and shipping zones leaked between runs); the bootstrap now converts them to InnoDB.
- Spec gaps to confirm with Google: which message codes explain an `incomplete` checkout; ~~our own warning code `price_changed`~~ (replaced by Google's `totals_changed` in step 6); Google's examples disagree on `extends` (string vs array) and on payment-handler versions.

### 2026-12-18: unknown or sold-out items return UCP errors (B19, B12)

- Reference: https://developers.google.com/merchant/ucp/guides/overview/error-codes (codes `item_unavailable`, `out_of_stock`; severity examples).
- New `UcpMessages` (includes/class-ucp-messages.php): shared builder for `messages[]` entries and the error envelope. The payment errors now use it too (same output as before).
- Create and update report every bad item at once: HTTP 200, `ucp.status=error`, `messages[]`. Single-item: unrecoverable, no path. Multi-item with at least one valid item: recoverable, `path: $.checkout.line_items[i]`. Nothing is created or changed. Empty `line_items` stays a 400.
- Tests: 8 new REST-level tests; the skipped B19 test is enabled. Suite 35 tests, 0 skipped. Reverting the REST change or forcing unrecoverable makes tests fail. PHPStan baseline 19 → 14.
- Tracked, not fixed: B20 (percent-coupon fatal).

### 2026-12-18: mock-payment path removed (S2 / B2)

- `StripePaymentAdapter` no longer simulates anything; with no Stripe classes it reports `gateway_unavailable` (non-decline). New `is_available()` on `PaymentAdapterInterface` (breaking for third-party adapters, acceptable pre-release).
- New `SimulatedPaymentAdapter` (test only). It is not registered, so an agent cannot select it with `handler_id`.
- `PaymentHandler` resolves the adapter **before** creating an order: real adapter if available; simulated only if `sandbox_mode` = yes and environment is not production; otherwise `payment_failed` (HTTP 200, `messages[]`, unrecoverable) and no order is created. The reason goes to the log (no token, no PII); the response text is generic.
- Declines now return `messages[]` with `payment_declined` (recoverable) instead of the custom `error{}` object. REST layer checks `is_payment_error`.
- Setting `sandbox_mode` (default `no`; absent counts as off), General tab checkbox with help text; blocked in Production (save forces it off with an error; the runtime check ignores it; a red notice and a Diagnostics failure show). While on in a non-production environment: a persistent warning notice on every admin screen for users with `manage_woocommerce`, plus a Diagnostics warning row. Simulated orders get meta `_cucp_simulated_payment`, an order note, and the payment title "Google Pay (UCP) - SIMULATED, NOT CHARGED".
- Tests (tests/test-local-ucp.php): TEST 5 rewritten; TESTS 6-13 added (no gateway, key absent, `handler_id` "simulated", sandbox on, sandbox + production, decline token, real gateway wins, technical failure). Result: 13 of 13 with `OPENSSL_CONF` set; 10 of 13 without it (tests 1-3, environment issue above). Putting the old mock behaviour back makes tests 6, 7, 8 and 10 fail.
- Not changed: REST route behavior beyond the payment-error check, the unknown-handler fallback (deferred), webhooks for simulated orders (deferred).

## 11. Tooling baseline (2026-12-18, branch `chore/test-tooling`)

Commands (run from the plugin folder; Composer dev tools only, no runtime dependencies):

| Command | What it does | Result today |
|---|---|---|
| `composer test` | PHPUnit 9.6 + WP_UnitTestCase (WordPress 7.2, WooCommerce 11.4.1, this plugin; Stripe stubbed) | 103 tests, 634 assertions, 0 failures (after MVP step 10) |
| `composer test:stripe-live` | The `stripe-live` group against real Stripe TEST mode (needs `CUCP_STRIPE_TEST_SK`/`CUCP_STRIPE_TEST_PK`, test keys only) | On demand; not run with `composer test` |
| `composer lint` | PHPCS with WordPress-Extra + WordPress-Docs + PHPCompatibilityWP (PHP 8.2+, minimum WP 6.5) | exit 0: 0 errors, 114 warnings (after MVP step 5; 136 after B19) |
| `composer analyse` | PHPStan level 5 with WordPress and WooCommerce stubs | exit 0: 7 errors in `phpstan-baseline.neon` (after MVP step 5; 14 after B19, 19 at start) |
| `composer lint:fix` | `phpcbf` auto-fix. Rewrites files; review the diff. Not run. | n/a |
| `composer test:coverage` | PHPUnit with Xdebug coverage; HTML report in `.phpunit.cache/coverage/` (git-ignored). No Composer timeout. | 289 s on PHP 8.4: 39.6% of lines (634/1601), 25% of methods. Admin and Activator 0%; PaymentHandler 85%; Auth 80%; SessionManager 57%; RestApi 64%; OrderWebhooks 34%. |

**PHP versions.** Minimum is **PHP 8.2** (8.1 is end-of-life; raised 2026-12-18). Develop and test on **PHP 8.4**. Plan: raise the minimum to **PHP 8.3 in early 2027**.
Results on PHP 8.4.28 (2026-12-18): tests, lint and PHPStan all pass unchanged; no deprecations, even with deprecations turned into failures; `openssl.cnf` is still found by the bootstrap (bare PHP 8.4 still needs it). With Xdebug in `develop` mode the runs were very slow (test 303 s, lint 256 s, analyse 40 s). Since 2026-12-18 the Composer scripts set `XDEBUG_MODE=off` themselves, so `php.ini` can keep Xdebug on: test 36 s, lint 5 s, analyse 9 s (wall time incl. Composer). Only `composer test:coverage` turns Xdebug on (coverage mode). Composer 2.5.4 prints many "Deprecation Notice" lines on PHP 8.4 (from Composer itself, not the plugin); `composer self-update` fixes that.

**Test environment.**
- Test database `ucp_test` on the same MySQL server as the site (MySQL 9.7, port 3306). The site database `ucp` is never touched. The test config aborts unless the DB name ends in `_test`, because the WP test suite drops all tables.
- Your machine has two servers: MySQL 9.7 on 3306 (site and other projects) and MariaDB 11.4 on 3307 (the default of the `mysql` CLI client). Use `-P3306` with the CLI to see `ucp_test`.
- Overrides: `CUCP_TEST_DB_NAME|USER|PASSWORD|HOST`, `CUCP_WP_ABSPATH` (WordPress folder; default is this site), `CUCP_WC_PATH` (WooCommerce folder), `CUCP_OPENSSL_CONFIG`.
- Tests block outbound HTTP and WooCommerce log files.

**Lint debt.** Raw run on today's code: 454 violations in the production code (249 errors, 205 warnings). `.phpcs.xml.dist` (marked TRACKED DEBT):
- Disabled as formatting only (about 280 violations, mostly auto-fixable): statement/array alignment, multi-line call layout, function declaration/operator/parenthesis spacing, embedded PHP, line endings.
- Demoted to warnings (139 remain, visible): doc comments (about 100), translators comments, short ternaries, one-object-per-file, unused parameter, reserved parameter name, admin GET reads without nonce (5, review in the settings rework), `urlencode`.
- False positives configured: `manage_woocommerce` capability, base64url for JWK.
- Short array syntax `[ ]` is allowed project-wide. The test files are fully clean.

**PHPStan baseline (14; was 19).** The 8 entries first flagged as real risks:

| Risk (plain language) | Severity | Agent-triggerable? | Status |
|---|---|---|---|
| Item lookup returns an error object from a method declared to return a list: fatal error, HTTP 500, for an unknown or sold-out item (3 entries) | High | Yes, any bad or sold-out item | Fixed (B19), removed from baseline |
| Error checks that could never be true; on update a bad item was silently ignored (2 entries) | Medium-High | Yes | Fixed (B19/B12), removed from baseline |
| Percent-coupon math divides a text amount by 100; a blank amount is a fatal error (1) | Low-Medium | Yes, with an existing blank percent coupon | Tracked as B20 |
| Shipping cost passed as a number where WooCommerce expects text (1) | Low | No visible effect | Open (harmless) |
| Product image ID passed as text where a number is expected (1) | Low | No visible effect | Open (harmless) |
- Missing stubs: `WC_Stripe_API` and `WC_Stripe_Helper` unknown (2, the Stripe plugin has no stubs here).
- Unused or always-true code: `Diagnostics::$auth` and `RestApi::$logger` never read (2), always-true conditions (6), `Logger::$wc_logger` type (1), always-false `if` in the main file (1).

**Not done.** CI, fixing the remaining lint or PHPStan findings.
