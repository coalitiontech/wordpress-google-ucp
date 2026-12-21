# Staging/production split: classification

Step 1 of the split: classification only. No code has changed. This document is the input for the next steps.

**Goal.** The production build shows only what a live store needs. The staging build keeps everything. No feature is deleted or broken, and saved option names don't change.

**Sources.** Plugin 1.1.8 code (`admin/`, `includes/`, `coalition-google-ucp.php`, `uninstall.php`) and [admin-guide.md](admin-guide.md). Items marked **DECIDE** need a decision before step 2.

## Groups

| Group | Meaning |
|---|---|
| **1 Core** | Production core: shown in production. |
| **2 Safety** | Production safety: always active, no setting. |
| **3 Advanced** | Production advanced: the code stays active; in production the field sits in a collapsed "Advanced" section showing its current value or default. |
| **4 Staging** | Staging only: left out of the production ZIP. |

Counts are in [Summary](#summary).

## Classification

### Overview tab

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Description and "Open /.well-known/ucp" button | Overview | `Settings::render_overview_tab` | 1 Core | Read-only. Useful in production. |
| Alert: order webhooks to Google are failing | Overview | `OrderWebhooks::delivery_problems` | 2 Safety | Live problem the merchant must act on. |
| Alert: buyer may have been charged with no paid order | Overview | `PaymentHandler::charged_after_release_orders` | 2 Safety | Money at stake. |
| Alert: buyer was charged and has no order | Overview | `SessionManager::needs_merchant` (`paid_without_order`) | 2 Safety | Money at stake. |
| Alert: shipped orders sent without tracking | Overview | `OrderWebhooks::shipped_without_tracking` | 2 Safety | Google requires tracking. |
| Production pre-flight table | Overview | `Admin\Preflight::checks` | 2 Safety | Still catches live breakage after go-live, for example the cron stopping or WP Rocket rules being removed. |
| Pre-flight "Fix before switching to Production." prefix, and every problem shown as Notice | Overview | `Preflight::problem` (non-production branch) | 4 Staging | Only meaningful before the switch. In production the rows keep their real severity. |
| Pre-flight row "Environment and Stripe mode", Sandbox message | Overview | `Preflight::environment_check` (sandbox branch) | 4 Staging | The sandbox branch only. The row itself stays (2 Safety). |
| Merchant Center setup checklist and **Save checklist** | Overview | `Admin\MerchantCenterChecklist`, option `cucp_mc_checklist` | 2 Safety | Google requirements (return policy, support), confirmed by the merchant. |
| Health check: Environment | Overview | `Diagnostics::run_health_checks` | 2 Safety | 503 gate. |
| Health check: SSL / HTTPS | Overview | same | 2 Safety | Requests are refused without HTTPS. |
| Health check: WooCommerce HPOS | Overview | same | 2 Safety | Informational. |
| Health check: Signing key (ES256) | Overview | same | 2 Safety | Webhooks are signed with it. |
| Health check: Secrets encryption key | Overview | same | 2 Safety | Credentials break if it changes. |
| Health check: API key (CUCP_API_KEY) too short | Overview | same | 2 Safety | Shown only when it applies. |
| Health check: Action Scheduler | Overview | same | 2 Safety | All background work depends on it. |
| Health check: WooCommerce Stripe Gateway | Overview | same | 2 Safety | Payments. |
| Health check: Google Pay tokenization | Overview | same | 2 Safety | Payments. |
| Health check: Google Pay merchant ID | Overview | `Diagnostics::google_pay_merchant_check` | 2 Safety | Required in PRODUCTION. |
| Health check: Order webhooks (configuration) | Overview | `Diagnostics::run_health_checks` | 2 Safety | Partner ID and webhook API key. |
| Health check: Order webhook delivery | Overview | same | 2 Safety | Failures and retries. |
| Health check: Supplementary feed | Overview | same | 2 Safety | Eligibility depends on it. |
| Health check: Stuck /complete sessions | Overview | same | 2 Safety | Payment recovery. |
| Health check: Sandbox mode | Overview | same (`sandbox_mode` row) | 4 Staging | Simulated payments can't run in production. **DECIDE** whether production instead shows a Fail row if the stored `sandbox_mode` is `yes` (see [Risks](#risks)). |
| Health check: Merchant Center setup | Overview | same | 2 Safety | Mirrors the checklist. |
| Health check: Errors from other plugins | Overview | `Diagnostics::third_party_errors_check` | 2 Safety | Live diagnosis. |
| Health check: Request signature verification | Overview | `Diagnostics::signature_check` | 2 Safety | Shows the mode and the last result. |
| Health check: Order webhooks (capability on/off) | Overview | `Diagnostics::run_health_checks` | 2 Safety | Google requires order updates. |

### General tab (option `cucp_general`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Environment | General | `cucp_general[environment]` | 1 Core | Required. Both values must stay in production: the rollback to Sandbox in production-checklist.md needs them. |
| Merchant Center account ID | General | `cucp_general[partner_id]` | 1 Core | Needed for order webhooks. |
| UCP version (read-only) | General | `cucp_general[ucp_version]` | 3 Advanced | Informational. |
| Profile cache (seconds) | General | `cucp_general[profile_cache_seconds]` | 3 Advanced | The default (3600) suits live. |
| Platform version check | General | `cucp_general[agent_profile_check]` | 3 Advanced | Protocol detail. The default suits live. |
| Trusted platform hosts | General | `cucp_general[agent_profile_hosts]` | 3 Advanced | Protocol detail. Change it only on Google's advice. |
| Require Idempotency-Key | General | `cucp_general[idempotency_required]` | 3 Advanced | Off by default. Turned on once Google is confirmed to send the header. |
| Save notices: environment required, mismatch, no SSL, missing merchant ID, missing partner ID | General (after save) | `Settings::sanitize_general` | 2 Safety | Validation. Prevents a broken setup. |
| Save notice and action: Production turns sandbox mode off | General (after save) | `Settings::sanitize_general` | 4 Staging | Moves with sandbox mode. **DECIDE** whether production keeps a silent "force `sandbox_mode` to `no`" as a guard (see [Risks](#risks)). |

### Capabilities tab (option `cucp_capabilities`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Fulfillment | Capabilities | `cucp_capabilities[cap_fulfillment]` | 3 Advanced | On for almost every store. Turning it off makes shipped products ineligible. |
| Discounts | Capabilities | `cucp_capabilities[cap_discount]` | 3 Advanced | On by default. |
| Order webhooks | Capabilities | `cucp_capabilities[cap_order]` | 3 Advanced | Google requires it on. **DECIDE:** hide it under Advanced, or lock it on in production. |
| Save notice: order webhooks are off | Capabilities (after save) | `Settings::sanitize` (`cucp_order_off`) | 2 Safety | Warning. |
| "Advertised" capabilities table (read-only) | Capabilities | `Settings::render_capabilities_tab` | 3 Advanced | Informational. |

### Products & eligibility tab (option `cucp_products`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| ID format | Products & eligibility | `cucp_products[item_id_format]` | 1 Core | Must match Merchant Center, or checkout fails (`item_not_found`). |
| ID preview table (8 newest products) | Products & eligibility | `Settings::render_id_preview` | 1 Core | Needed to check the ID format. |
| ID source | Products & eligibility | `cucp_products[product_id_mapping]` | 3 Advanced | **DECIDE:** stores whose feed plugin keeps the id in product meta need it (core for them). |
| Custom meta key | Products & eligibility | `cucp_products[custom_meta_field]` | 3 Advanced | Only used with "Custom product meta key". |
| Excluded product types | Products & eligibility | `cucp_products[excluded_product_types]` | 3 Advanced | The defaults cover the usual types. |
| Excluded categories | Products & eligibility | `cucp_products[excluded_categories]` | 3 Advanced | Business choice, rarely changed. |
| Ineligible categories (Google) | Products & eligibility | `cucp_products[exclusion_rules]` | 3 Advanced | **DECIDE:** it's Google policy compliance (age-restricted, personalised and so on), so it could be core. |
| Save notices: bad ID format kept, custom meta key missing | Products & eligibility (after save) | `Settings::sanitize_products` | 2 Safety | Validation. |
| Product screen: "Exclude from Google UCP checkout" checkbox | Product edit > Product data > General | `Admin\ProductFields`, meta `_cucp_exclude` | 1 Core | Per-product control. Not a dashboard field, so not counted towards the ~8. |
| Product screen: "Google ineligible category" ticks | Product edit > Product data > General | `Admin\ProductFields`, meta `Eligibility::REASONS_META` | 1 Core | Per-product compliance. Not counted towards the ~8. |

### Checkout tab (option `cucp_checkout`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Ship to countries | Checkout | `cucp_checkout[allowed_countries]` | 1 Core | US only for Google. Covered by a pre-flight row. |
| Session lifetime (hours) | Checkout | `cucp_checkout[session_ttl_hours]` | 3 Advanced | The default (24) suits live. |
| Complete lock timeout (seconds) | Checkout | `cucp_checkout[complete_lock_timeout]` | 3 Advanced | Payment safety. Only the minimum and default (180) are safe; don't encourage changes. |
| Privacy policy URL | Checkout | `cucp_checkout[privacy_policy_url]` | 3 Advanced | Defaults to the WordPress privacy page. **DECIDE:** shown to buyers, so it could be core. |
| Terms of service URL | Checkout | `cucp_checkout[terms_of_service_url]` | 3 Advanced | Defaults to the WooCommerce terms page. Same **DECIDE** as the privacy URL. |

### Payments tab (option `cucp_payments`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Google Pay merchant ID | Payments | `cucp_payments[gpay_merchant_id]` | 1 Core | Required in PRODUCTION. |
| Stripe status (TEST, LIVE, not connected) | Payments | `Settings::render_payments_tab`, `StripePaymentAdapter::is_available` | 1 Core | Read-only. Confirms live mode. |
| Publishable key (masked) | Payments | `StripePaymentAdapter::publishable_key` | 1 Core | Read-only. Confirms `pk_live_`. |
| "Simulated payments: Active / Not active" row | Payments | `PaymentHandler::is_sandbox_mode_active` | 4 Staging | Simulation only. |
| Sandbox mode (simulate payments) | Payments | `cucp_payments[sandbox_mode]` | 4 Staging | Test only. Already blocked in Production by code. |
| Save notice: sandbox blocked | Payments (after save) | `Settings::sanitize` (`cucp_sandbox_blocked`) | 4 Staging | Moves with sandbox mode. |
| Save notice: missing Google Pay merchant ID in Production | Payments (after save) | `Settings::sanitize` (`cucp_missing_gpay_merchant`) | 2 Safety | Validation. |

### Security tab (option `cucp_auth`, secrets in `cucp_security`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| API key status, **Generate API key** / **Rotate API key** | Security | `Secrets::rotate_api_key`, `cucp_security` | 1 Core | Google's credential. Not a settings field. |
| Encryption key source (read-only) | Security | `Secrets::uses_dedicated_key` | 1 Core | Confirms `CUCP_ENCRYPTION_KEY`. |
| Notice: encryption key changed | Security | `Secrets::key_changed` | 2 Safety | Credentials unreadable. |
| Notice: CUCP_API_KEY too short | Security | `Secrets::api_key_constant_too_short` | 2 Safety | Fails closed. |
| OAuth: token endpoint and client ID (read-only) | Security | `OAuth::token_url`, `OAuth::client_id` | 1 Core | Given to Google. |
| **Create OAuth client** / **Rotate client secret** / **Remove OAuth client** | Security | `OAuth::rotate_client`, `OAuth::remove_client` | 1 Core | Google's credential. |
| Notice: OAuth constants invalid | Security | `OAuth::constants_invalid` | 2 Safety | Fails closed. |
| Access token lifetime (seconds) | Security | `cucp_auth[oauth_token_lifetime]` | 3 Advanced | The default (3600) suits live. |
| Request signature verification | Security | `cucp_auth[signature_verification]` | 3 Advanced | Off by default. Optional per Google. |
| Signing key: active key ID and **Rotate signing key** | Security | `Auth::generate_and_save_keypair`, `cucp_signing_keys` | 3 Advanced | The key itself is 2 Safety (created automatically). Rotation is rare. **DECIDE:** Advanced or Tools. |

### Webhooks tab (option `cucp_webhooks`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Endpoint (read-only) | Webhooks | `OrderWebhooks::endpoint` | 1 Core | Shows "Not configured" without the partner ID. |
| Google webhook API key (own form, **Save webhook API key**) | Webhooks | `cucp_security[webhook_api_key]` (encrypted) | 1 Core | Without it, updates aren't sent. |
| Tracking URL per carrier | Webhooks | `cucp_webhooks[tracking_url_templates]` | 1 Core | Google requires tracking on shipped events. |
| Order webhook URL | Webhooks | `cucp_webhooks[webhook_url]` | 3 Advanced | Empty means Google's endpoint. |
| Retry for (hours) | Webhooks | `cucp_webhooks[webhook_retry_hours]` | 3 Advanced | The default (24) suits live. |
| Events (optional: cancellation, refund, return, dispute) | Webhooks | `cucp_webhooks[webhook_events]` | 3 Advanced | All on by default. |
| Save notices: webhook URL must be HTTPS, tracking lines dropped | Webhooks (after save) | `Settings::sanitize` | 2 Safety | Validation. |

### Merchant Center feed tab (option `cucp_feed`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Feed (on/off) | Merchant Center feed | `cucp_feed[feed_enabled]` | 1 Core | Without it no product is eligible. |
| Fetch URL (secret) and "Last built" line | Merchant Center feed | `SupplementaryFeed::url`, `cucp_feed_state` | 1 Core | Added to Merchant Center. |
| Merchant Center setup instructions (text) | Merchant Center feed | `Settings::render_feed_tab` | 1 Core | How to add the feed. |
| **Generate feed now** | Merchant Center feed | `SupplementaryFeed::start_build` | 1 Core | Safe at any time. |
| **New feed URL** | Merchant Center feed | `SupplementaryFeed::rotate_token` | 1 Core | Needed if the URL leaks. Confirm dialog kept. **DECIDE:** Core or Advanced. |
| Format | Merchant Center feed | `cucp_feed[feed_format]` | 3 Advanced | TSV default. |
| variant_option | Merchant Center feed | `cucp_feed[feed_variant_options]` | 3 Advanced | On by default. |
| item_group_id / item_group_title | Merchant Center feed | `cucp_feed[feed_item_group]` | 3 Advanced | On by default. |
| cart_eligibility | Merchant Center feed | `cucp_feed[feed_cart_eligibility]` | 3 Advanced | Google's default. |
| Prices | Merchant Center feed | `cucp_feed[feed_price]` | 3 Advanced | Off by default. |
| Rebuild every (hours) | Merchant Center feed | `cucp_feed[feed_interval_hours]` | 3 Advanced | 24 by default. |

### Logs & debugging tab (option `cucp_logs`)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Debug logging | Logs & debugging | `cucp_logs[debug_logging]` | 3 Advanced | Kept in both builds. Default on in staging, off in production. **DECIDE** how the production default is applied (see [Risks](#risks)). |
| Data retention (days) | Logs & debugging | `cucp_logs[log_retention_days]` | 3 Advanced | The default (30) suits live. |
| Order webhook deliveries log, search, **Clear Filter** | Logs & debugging | `Diagnostics::render_webhook_logs` | 2 Safety | Live diagnosis of order updates. |
| **Retry Now** (per log row) | Logs & debugging | `OrderWebhooks::retry_now` | 2 Safety | Resends a failed update. |
| Recent checkout sessions (JSON viewer) | Logs & debugging | `Diagnostics::render_recent_sessions` | 4 Staging | Debugging aid. PII is masked, but it isn't needed live. **DECIDE:** live support may want it. |

### Tools tab

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Stuck sessions list and **Release stuck session** | Tools | `Diagnostics::render_stuck_sessions`, `SessionManager::recover_stuck_session` | 2 Safety | Payment recovery. |
| **Payment handled in Stripe, release** | Tools | `PaymentHandler::accept_payment_issues` | 2 Safety | Merchant settles disputed or refunded payments. |
| **Flush rewrite rules** | Tools | `Diagnostics::handle_log_actions` | 2 Safety | Fixes a 404 on the profile. |
| **Run data retention cleanup now** | Tools | `Retention::cleanup` | 2 Safety | Also runs daily. |
| Live /.well-known/ucp profile (read-only) | Tools | `Discovery::get_profile_data` | 2 Safety | Check the live Google Pay config (PRODUCTION, `pk_live_`). |

### Admin notices (every admin screen)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| "Google UCP is not ready" (no environment, or mismatch) | All admin screens | `Settings::render_environment_notice` | 2 Safety | 503 gate. |
| "Google UCP sandbox mode is ON" / "simulated payments are blocked" | All admin screens | `Settings::render_sandbox_notice` | 4 Staging | Simulation only. |
| PHP / WordPress / WooCommerce version notices | All admin screens | `coalition-google-ucp.php` requirement checks | 2 Safety | The plugin won't load without them. |

### Order screens

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| Orders list filter "Google UCP" | WooCommerce > Orders | `Admin\OrderListFilter` (`?cucp_origin=google-ucp`) | 1 Core | Find Google orders. |
| Order action: send "delivered" to Google | Order edit > Order actions | `OrderWebhooks::order_action_mark_delivered` | 1 Core | Required event for physical orders. |
| Order action: send "shipped" again with tracking | Order edit > Order actions | `OrderWebhooks::order_action_send_tracking` | 1 Core | Fixes untracked shipped events. |
| Order action: payment after release handled, hide the alert | Order edit > Order actions | `PaymentHandler::dismiss_charge_alert` | 2 Safety | Closes a money alert. |
| Order notes ("Placed via Google UCP", payment, unknown outcome, recovery) | Order edit | `OrderAttribution::tag`, `PaymentHandler` | 2 Safety | Audit trail. |
| Order note "SIMULATED PAYMENT" and meta `_cucp_simulated_payment` | Order edit | `PaymentHandler::finalize_paid_order` (`'simulated'` branch) | 4 Staging | Written only by simulated payments. The check that keeps such orders out of webhooks (`OrderWebhooks::is_ucp_order`) stays in core (see [Risks](#risks)). |
| Order attribution "Source: Google UCP" | Orders list Origin column | `OrderAttribution` | 2 Safety | Reporting. |

### Background features (no screen)

| Item | Where (tab/screen) | Option/class | Group | Reason |
|---|---|---|---|---|
| UCP REST API (checkout sessions create, get, update, complete, cancel) | REST `/wp-json/ucp/v1` | `RestApi`, `SessionManager`, `CartCalculator`, `Checkout` | 2 Safety | The product itself. |
| Profile `/.well-known/ucp` (rewrite, serving, cache headers) | Public URL | `Discovery` | 2 Safety | Google reads it. |
| OAuth token endpoint | REST `/wp-json/ucp/v1/oauth/token` | `OAuth` | 2 Safety | Credential exchange. |
| Request authentication (API key, OAuth, HTTPS, 503 gate) | Every UCP request | `Auth::validate_rest_request`, `Environment` | 2 Safety | Security. |
| Inbound signature verification | Every UCP request | `SignatureVerifier` | 2 Safety | Active per its setting (off by default). |
| Platform profile check (UCP-Agent) | Every UCP request | `AgentProfile` | 2 Safety | Active per its setting. |
| Idempotency (replay of POST/PUT) | Every UCP request | `Idempotency`, table `cucp_idempotency` | 2 Safety | Prevents duplicates. |
| Double-charge protection (complete lock and claim, attempt numbers, Stripe idempotency) | /complete | `SessionManager`, `PaymentHandler` | 2 Safety | Money. |
| Payment reconciliation with Stripe (unknown outcome, charged after release, paid without order) | /complete and sweep | `PaymentHandler` | 2 Safety | Money. |
| Stuck-session recovery sweep (every 5 minutes) | Action Scheduler `cucp_recover_stuck_sessions` | `SessionManager::run_sweep` | 2 Safety | Payment recovery. |
| Session payload encryption migration (batched) | Same sweep | `Activator::continue_payload_encryption` | 2 Safety | Finishes the 1.1.2 migration. |
| Stripe Google Pay adapter | /complete | `StripePaymentAdapter` | 2 Safety | Charges payments. |
| Simulated payment adapter | /complete (sandbox mode only) | `SimulatedPaymentAdapter` | 4 Staging | Test only. Never registered as a normal adapter. |
| Stripe order details job (description, metadata) | Action Scheduler (`StripePaymentAdapter::DESCRIBE_HOOK`) | `StripePaymentAdapter::describe_job` | 2 Safety | Stripe dashboard shows the order. |
| Deferred order emails during /complete | /complete | `DeferredEmails` | 2 Safety | Keeps /complete fast. |
| Order webhooks: queue, sign, dispatch, retry with backoff, ordering, sweep for lost events | Action Scheduler `cucp_dispatch_order_webhook` | `OrderWebhooks`, table `cucp_webhook_logs` | 2 Safety | Google requires updates. |
| Order webhook triggers (payment complete, completed, cancelled, refunded, hooks) | WooCommerce order hooks | `OrderWebhooks` | 2 Safety | Same. |
| Signing key (created automatically, previous key published 7 days) | Profile `signing_keys` | `Auth` | 2 Safety | Webhook signatures. |
| Supplementary feed build (batched), schedule, secret-URL serving | Action Scheduler `cucp_feed_build`, `cucp_feed_schedule`; `?cucp_feed=` | `SupplementaryFeed` | 2 Safety | Eligibility in Merchant Center. Active only when the feed is on. |
| Product eligibility rules | Checkout and feed | `Eligibility`, `ProductIds` | 2 Safety | Same rules in both. |
| Data retention cleanup (daily) | Action Scheduler `cucp_retention_cleanup` | `Retention`, `Idempotency::cleanup`, `OAuth::cleanup` | 2 Safety | Housekeeping. |
| Errors from other plugins (catch and record) | UCP requests | `ThirdPartyErrors`, option `cucp_third_party_errors` | 2 Safety | Live diagnosis. |
| Logger with PII masking | All logging | `Logger`, `PiiMasker` | 2 Safety | Logs mask PII. |
| Privacy policy text and personal data export/erase | Settings > Privacy | `Privacy` | 2 Safety | GDPR/CCPA. |
| Secrets encryption | Storage | `Secrets` | 2 Safety | Secrets encrypted at rest. |
| Options storage and migration from the legacy option | Storage | `Options` (all `cucp_*` option names) | 2 Safety | Saved option names must not change. |
| Activation: tables, defaults, rewrite rules | Activation | `Activator` | 2 Safety | Install and upgrade. |
| Uninstall (wipes data unless `CUCP_KEEP_DATA_ON_UNINSTALL`) | Plugins > Delete | `uninstall.php` | 2 Safety | Must still list every option, including `sandbox_mode`'s group, in both builds. |
| Test suite, PHPUnit/PHPCS/PHPStan config, `vendor/`, review docs | Repository | `tests/`, `phpunit.xml.dist`, `.phpcs.xml.dist`, `phpstan*`, `composer.*`, `vendor/`, `docs/review-round*.md`, `UCP_AUDIT_PROMPT.md` | 4 Staging | Dev only. Never in a production ZIP. **DECIDE:** whether the staging ZIP includes them (today's staging ZIP contents need checking). |

## Summary

| Group | Rows | Of which settings-form fields |
|---|---|---|
| 1 Core | 26 | **7**: Environment, Merchant Center account ID, ID format, Ship to countries, Google Pay merchant ID, Tracking URL per carrier, Feed on/off. With the Google webhook API key (own form) that's **8 inputs**. |
| 2 Safety | 71 | 0 |
| 3 Advanced | 32 | 30 |
| 4 Staging | 12 | 1 (Sandbox mode) |
| **Total** | **141** | 38 settings fields, of which 37 are editable and 1 (UCP version) is read-only |

Every one of the 38 settings fields in `Settings::fields()` appears once above. Core buttons (API key, OAuth, feed), read-only displays and order actions are counted as Core rows, not as fields.

## Proposed production tab layout

The plan as written in step 1. Step 4 built it with the Decisions applied, and the staging build uses the same five tabs: see [Step 4, as implemented](#step-4-as-implemented).

Production shows five tabs plus a collapsed **Advanced** section. Staging keeps today's eleven tabs unchanged.

| Production tab | Contents | Advanced (collapsed, same tab) |
|---|---|---|
| **Overview** | Alerts, Production pre-flight, Merchant Center checklist, health checks, Open /.well-known/ucp. | none |
| **Setup** | Environment · Merchant Center account ID · Google Pay merchant ID · Ship to countries. Stripe status and publishable key (read-only). API key and OAuth buttons, token endpoint, client ID, encryption key source. Google webhook API key. | Profile cache, Platform version check, Trusted platform hosts, Require Idempotency-Key, UCP version; Fulfillment, Discounts, Order webhooks and the capabilities table; Session lifetime, Complete lock timeout, Privacy URL, Terms URL; Access token lifetime, Request signature verification, Signing key rotation |
| **Products & feed** | ID format and preview. Feed on/off, Fetch URL, last built, **Generate feed now**, **New feed URL**, Merchant Center instructions. | ID source, Custom meta key, Excluded product types, Excluded categories, Ineligible categories (Google); Format, variant_option, item_group, cart_eligibility, Prices, Rebuild every |
| **Orders & logs** | Tracking URL per carrier. Webhook endpoint (read-only). Order webhook deliveries log, search, **Retry Now**. | Order webhook URL, Retry for, Events; Debug logging, Data retention |
| **Tools** | Stuck sessions with Release and "Payment handled", Flush rewrite rules, Run retention cleanup, Live profile. | none |

In production, the Setup tab's collapsed Advanced section holds 14 fields plus the capabilities table and signing-key rotation, Products & feed holds 11, and Orders & logs holds 5 (30 Advanced fields in all; the 2 other Advanced rows are the capabilities table and signing-key rotation).

Old tab URLs (`&tab=general`, `&tab=security` and so on) should redirect to the new tab, as `Settings::active_tab()` already does for `diagnostics`.

**Saving is the hard part.** A production tab mixes fields from several option groups, but one `options.php` form saves exactly one group. See risk 1 and the **DECIDE** on the save approach.

## Files and classes that would move to `staging/`

The plan as written in step 1. For what was built, see [Step 3, as implemented](#step-3-as-implemented).

| Moves to `staging/` | Today | Notes |
|---|---|---|
| `staging/class-simulated-payment-adapter.php` (`SimulatedPaymentAdapter`) | Inside `includes/class-payment-handler.php` | The autoloader maps it to `class-payment-handler.php` (`coalition-google-ucp.php`, co-located class list) and must learn the new path. |
| `staging/class-staging-admin.php` (new): Sandbox mode field and its sanitize rule, sandbox admin notices, the "Simulated payments" row, the Sandbox mode health row, the "Fix before switching" pre-flight prefix, Recent checkout sessions viewer | Spread over `admin/class-settings.php`, `admin/class-diagnostics.php`, `admin/class-preflight.php` | Hooks itself in through filters and actions, so the core files only fire hooks. |
| Dev files: `tests/`, `phpunit.xml.dist`, `.phpcs.xml.dist`, `phpstan*.neon*`, `composer.json`, `composer.lock`, `vendor/`, `docs/review-round*.md`, `UCP_AUDIT_PROMPT.md` | Repository root | Not moved; excluded from the production ZIP by the build. |

### Every place core calls into staging code (each needs a guard)

| # | Core call site | Calls | Guard needed |
|---|---|---|---|
| 1 | `PaymentHandler::resolve_adapter()` (`includes/class-payment-handler.php`) | `new SimulatedPaymentAdapter()` when `is_sandbox_mode_active()` | `class_exists()` check, or ask a filter (`cucp_fallback_adapter`). Without it, production fatals if the stored `sandbox_mode` is `yes`. |
| 2 | `PaymentHandler::is_sandbox_mode_active()` | Reads `sandbox_mode` | Return `false` when the staging module isn't loaded. Used by `Settings` (notice, Payments row) and `Diagnostics` (health row). |
| 3 | Autoloader in `coalition-google-ucp.php` | Maps `SimulatedPaymentAdapter` to `class-payment-handler.php` | Map it to `staging/`. A missing file must return quietly, not fatal. |
| 4 | `Settings::fields()` (`cucp_payments` group) | Defines `sandbox_mode` | The field is added by a filter from the staging module. |
| 5 | `Settings::sanitize()`, `cucp_payments` branch | Forces `sandbox_mode` off outside Sandbox/test | Moves with the field. **DECIDE** whether production keeps a silent force-off (risk 4). |
| 6 | `Settings::sanitize_general()` | Turns `sandbox_mode` off on Production and shows a notice | Same as #5. |
| 7 | `Settings::__construct()` | `add_action( 'admin_notices', 'render_sandbox_notice' )` | The staging module registers it instead. |
| 8 | `Settings::render_payments_tab()` | "Simulated payments" row | A hook such as `do_action( 'cucp_payments_status_rows' )`. |
| 9 | `Diagnostics::run_health_checks()` | Sandbox mode row | A filter such as `cucp_health_checks`. |
| 10 | `Settings::render_logs_tab()` | `$diagnostics->render_recent_sessions()` | Moves to the staging module, behind an action. |
| 11 | `Preflight::problem()` and `Preflight::environment_check()` | Sandbox wording and "Fix before switching" prefix | **DECIDE:** filter or keep in core. These are strings on an environment branch, not a separate class. |
| 12 | `PaymentHandler` reconcile (`'simulated' === $adapter_id`) and `finalize_paid_order` (`_cucp_simulated_payment`, "SIMULATED PAYMENT" note) | String compare on the adapter id; no class call | Can stay in core: harmless without the adapter. Keeps any existing simulated orders and sessions consistent. |
| 13 | `OrderWebhooks::is_ucp_order()` | Reads `_cucp_simulated_payment` | Stays in core: simulated orders must never be sent to Google, whichever build reads them. |
| 14 | `Options::GROUPS['cucp_payments']['sandbox_mode']` and `uninstall.php` | Default and clean-up | Stay in core: saved option names must not change. |
| 15 | Tests (`tests/phpunit/class-cucp-test-case.php`, `test-payment-handler.php`, `test-rest-complete.php`, `test-settings.php`, `test-environment.php`, `test-order-webhooks.php`, `live/test-stripe-live.php`) | `SimulatedPaymentAdapter`, `sandbox_mode`, `render_recent_sessions` | Run against the full (staging) tree. Add a test that loads core without `staging/` (production build smoke test). |

## Risks

1. **Hidden fields wiped on save.** `Settings::sanitize()` rebuilds the whole group from what's posted. A field that isn't posted becomes:
   - checkbox: `no`;
   - URL: empty;
   - product types, categories, countries and events: empty lists;
   - exclusion rules: empty.

   Hiding a field by not rendering it would therefore silently turn off order webhooks, fulfillment and discounts, clear the privacy and terms URLs, and drop all exclusions and optional events the next time the tab is saved. Advanced fields must still be rendered (collapsed, not removed) inside the same form, or sanitize must keep the stored value for keys that weren't posted. **This is the main checkout and webhook risk.**
2. **One form saves one option group.** The proposed Setup tab mixes `cucp_general`, `cucp_payments`, `cucp_checkout`, `cucp_capabilities` and `cucp_auth`. `options.php` updates only the group named in `option_page`. **DECIDE:** one form per group on the same tab, or a custom save handler that runs each group's sanitize. Either way the option names stay as they are.
3. **Option names and defaults.** Keep every `cucp_*` option and key in `Options::GROUPS`, including `sandbox_mode`, in both builds. The legacy migration and `uninstall.php` depend on them, and so does switching an install between builds.
4. **A stored `sandbox_mode = yes` on a production build.** Simulation is already blocked unless the environment is Sandbox with Stripe test mode. But production keeps Sandbox as an environment for rollback, so if a site rolls back to Sandbox with Stripe test mode while `sandbox_mode` is still `yes`, the adapter would be requested and `SimulatedPaymentAdapter` would be missing. Guards #1 and #2 must make that fail closed: `payment_failed`, no fatal and no fake paid order.
5. **Debug logging default.** Changing the default in `Options::GROUPS` affects only installs where `cucp_logs` isn't stored. Existing production sites keep `yes`. Activation's `add_defaults()` only adds missing groups. **DECIDE:** a build-specific default only, or a one-time production migration that sets it off.
6. **Payments must not depend on staging code.** The Stripe adapter, reconciliation, the stuck-session sweep and the "charged after release" paths stay in core. Only `SimulatedPaymentAdapter` moves.
7. **Order webhooks.** Hiding the Order webhooks capability behind Advanced is fine. Removing it from the form is not: see risk 1, which would turn it off. The simulated-order exclusion in `is_ucp_order()` must stay.
8. **Feed IDs.** ID format and ID source change the item ids Google sends. They must stay editable in production (Core, and Advanced for ID source), or stores whose ids differ can't be fixed.
9. **Folder names and build.** Staging installs use `wordpress-google-ucp-main` and production `wordpress-google-ucp` (pre-flight "Plugin folder name"). The build must produce the staging ZIP from the full tree and the production ZIP without `staging/` and dev files, each in its own folder. There's no build script in the repository today.
10. **Old links.** Bookmarks and notices link to `&tab=general`, `security`, `webhooks` and so on (`Settings::tab_url()`). Production tabs need redirects, or the links land on Overview.
11. **Overview messages that name tabs.** Health checks, alerts and pre-flight rows tell the merchant to open "the General tab", "the Payments tab" and so on. In production those texts must name the new tabs.

## Decisions

The answers to the DECIDE list below.

| # | Decision |
|---|---|
| 1 | **Save approach:** one custom save handler per tab. It writes each option group separately, with that group's existing sanitize rules. |
| 2 | **Hidden fields:** both. Advanced fields stay in the form (collapsed), **and** saving changes only the fields that were submitted. Each checkbox gets a hidden "present" marker, so an unticked box still saves as off. *Implemented first (see below).* |
| 3 | **Order webhooks capability:** locked on in production, shown as status only. Switchable in staging. |
| 4 | **ID source and Custom meta key:** Advanced. |
| 5 | **Ineligible categories (Google):** not shown (changed in 1.2.1; first decided: visible on Products & feed, core). Stored rules keep working in checkout and the feed, are kept when the tab is saved, and are listed on one line ("Google rules active: …"). **Excluded categories** (Advanced) is the place to exclude a whole category. **Excluded product types and Excluded categories:** Advanced. |
| 6 | **Privacy policy URL and Terms of service URL:** core. |
| 7 | **New feed URL button:** Advanced. |
| 8 | **Signing key rotation:** Tools tab, with a confirm dialog. |
| 9 | **Debug logging:** the default changes to off in production only. A health check Notice shows while it's on in production. |
| 10 | **Stored `sandbox_mode = yes` on a production build:** no extra work. The production ZIP has no simulation code, and the existing guard fails safely. |
| 11 | **Recent checkouts viewer:** kept in production, under Orders & logs. |
| 12 | **"Fix before switching to Production" wording and Sandbox pre-flight text:** move to `staging/`. |
| 13 | **Staging ZIP:** the production files plus `staging/`. No tests or dev files. Folder `wordpress-google-ucp-main`. |
| 14 | **Build script:** a PHP build script in the repository builds both ZIPs from a tag. |
| 15 | **Staging plug-in mechanism:** hooks fired from core. |

These change the classification above as follows. Step 2 updates the tables when it implements them.
- Ineligible categories (Google), Privacy policy URL and Terms of service URL move from 3 Advanced to 1 Core, which makes 10 core settings fields.
- New feed URL moves from 1 Core to 3 Advanced.
- Signing key rotation moves to Tools (2 Safety).
- Recent checkout sessions moves from 4 Staging to production (Orders & logs).

### Decision 2, as implemented

`Settings::sanitize()` changes only the fields that were submitted. A field counts as submitted when its key is in the posted values, or when the form's hidden marker `<group>[_present][]` names it. Every rendered field emits that marker. Text, number, select, URL and textarea inputs are always posted anyway; the marker matters for checkboxes, checkbox lists and multi-selects, which post nothing when empty.
- **Submitted:** sanitized exactly as before. An unticked checkbox saves as `no`. An emptied list saves as empty.
- **Not submitted:** the stored value is kept unchanged. A key that was never stored stays unstored, so readers keep using its default.
- **Read-only UCP version:** always reset to the plugin's version, as before.
- **Group rules after the fields** (environment and Stripe match, Production turning sandbox mode off, ID format check, sandbox mode allowed check, webhook HTTPS check, tracking-line clean-up) run as before. The webhook URL is re-cleaned only when it was submitted.
- Option names and keys are unchanged.

Since step 3, the two sandbox mode rules (Production turning it off, and the Sandbox and Stripe test mode check) run in `staging/` on the `cucp_sanitize_settings` filter.

## Step 3, as implemented

The staging-only code lives in `staging/`. The main plugin file loads `staging/bootstrap.php` only if that file exists (and `CUCP_DISABLE_STAGING` isn't defined as true). Core never names a staging class: it fires hooks, and `staging/` registers on them. Without `staging/`, nothing is registered on those hooks, and every hook's default is the production behaviour.

### Files

| File | Contents |
|---|---|
| `staging/bootstrap.php` | Defines `CUCP_STAGING_LOADED`, loads the three classes below, registers their hooks. |
| `staging/includes/class-simulated-payment-adapter.php` | `Coalition\GoogleUCP\SimulatedPaymentAdapter`, moved unchanged from `includes/class-payment-handler.php`. Removed from the autoloader's list. |
| `staging/includes/class-sandbox-payments.php` | `Coalition\GoogleUCP\Staging\SandboxPayments`: when simulation is allowed (Sandbox mode on, Sandbox environment, Stripe in test mode), the fallback adapter, the reconcile answer for simulated payments, and the order flag (meta `_cucp_simulated_payment`, "SIMULATED, NOT CHARGED" title, order note, log warning). |
| `staging/admin/class-sandbox-admin.php` | `Coalition\GoogleUCP\Staging\SandboxAdmin`: the Sandbox mode field, its save rules and notices, the sandbox admin notices, the "Simulated payments" row, the Sandbox mode health row, the "Fix before switching to Production." pre-flight wording, and the simulated payments sentence in the Environment help. |

Core files changed: `coalition-google-ucp.php`, `includes/class-payment-handler.php`, `admin/class-settings.php`, `admin/class-diagnostics.php`, `admin/class-preflight.php`. `Settings::notice()` is now public so `staging/` can raise save notices.

### Hooks

**All of these hooks are internal.** They exist so that `staging/` can plug into core. They are not a public API for other plugins or themes: their names, arguments and the places they fire may change in any release without notice. The same applies to the step 4 hooks below.

| # | Hook | Type | Fired in | Default without `staging/` | `staging/` uses it for |
|---|---|---|---|---|---|
| 1 | `cucp_sandbox_mode_active` | filter (bool) | `PaymentHandler::is_sandbox_mode_active()` | `false` | Sandbox mode on, Sandbox environment, Stripe test mode. |
| 2 | `cucp_fallback_payment_adapter` | filter (`?PaymentAdapterInterface`, handler id) | `PaymentHandler::resolve_adapter()`, only when no real adapter is available **and** #1 is true | `null`: `payment_failed` | The simulated adapter. |
| 3 | `cucp_reconcile_payment` | filter (existing) | `PaymentHandler` reconciliation | unchanged | `not_paid` for adapter id `simulated`. |
| 4 | `cucp_before_payment_complete` | action (order, adapter id, session, logger) | `PaymentHandler::finalize_paid_order()`, before `payment_complete()` | nothing | Flags simulated orders. |
| 5 | `cucp_settings_fields` | filter (field definitions) | `Settings::fields()` | the core fields | Adds `sandbox_mode` to `cucp_payments` and the Environment help sentence. |
| 6 | `cucp_sanitize_settings` | filter (existing) | end of `Settings::sanitize()` | unchanged | Sandbox mode refused outside Sandbox with Stripe test mode; Production turns it off. |
| 7 | `admin_notices` | WordPress action | every admin screen | — | "Sandbox mode is ON" and "simulated payments are blocked" notices. |
| 8 | `cucp_payments_status_rows` | action | Payments tab, gateway status table | no row | "Simulated payments: Active / Not active". |
| 9 | `cucp_health_checks` | filter (rows) | end of `Diagnostics::run_health_checks()` | the core rows | The Sandbox mode row. |
| 10 | `cucp_preflight_problem` | filter (row, Production severity) | `Preflight::problem()` | the row as built | The "Fix before switching to Production." prefix before the switch. |

Constants: `CUCP_STAGING_LOADED` (set by `staging/bootstrap.php`), `CUCP_DISABLE_STAGING` (set it to true to run a full tree as the production build; the tests use it).

### The 15 call sites

| # | Call site | Now |
|---|---|---|
| 1 | `resolve_adapter()` | Hook #2, only when #1 is true. |
| 2 | `is_sandbox_mode_active()` | Hook #1; `false` without `staging/`, whatever `sandbox_mode` holds. |
| 3 | Autoloader | No longer maps `SimulatedPaymentAdapter`; `staging/bootstrap.php` requires it. |
| 4 | `Settings::fields()` | Hook #5. |
| 5 | `Settings::sanitize()` payments rule | Hook #6. |
| 6 | `Settings::sanitize_general()` sandbox rule | Hook #6. |
| 7 | Sandbox admin notice | Hook #7, registered by `staging/`. |
| 8 | Payments "Simulated payments" row | Hook #8. |
| 9 | Health row | Hook #9. |
| 10 | Recent checkouts viewer | Stays in core (decision 11). |
| 11 | `Preflight::problem()` wording | Hook #10. |
| 12 | Reconcile branch and order flag | Hooks #3 and #4. |
| 13 | `OrderWebhooks::is_ucp_order()` | Stays in core: a simulated order is never sent, whichever build reads it. |
| 14 | `Options::GROUPS` default and `uninstall.php` | Stay in core; option names unchanged. |
| 15 | Tests | Run in both modes (below). |

### What stays in core, and why

- **The Sandbox environment** (Environment setting, `Preflight::environment_check()` sandbox message), for rollback.
- **Pre-flight rows show as Notice before the switch.** Decision 12 moves only the wording. Without `staging/`, a site back on Sandbox still sees Notices, without the "Fix before switching" prefix.
- **A stored `sandbox_mode`.** `Settings::sanitize()` keeps stored keys of a group that have no field, so saving the Payments tab without `staging/` leaves `sandbox_mode` as stored. Core never reads it.

### Tests in both modes

- `composer test`: full tree, `staging/` loaded. `Test_Production_Build` skips.
- `composer test:production` (`CUCP_TEST_NO_STAGING=1`): `staging/` not loaded. The six tests that need simulation skip (`require_staging()`); the pre-flight test checks the wording only when `staging/` is loaded. `tests/phpunit/test-production-build.php` checks checkout create and update, complete with Stripe, the queued order-created webhook, settings save (no Sandbox mode field, stored value kept), the Overview and Payments tabs, and that simulation is impossible even with `sandbox_mode = yes` in Sandbox with Stripe test mode.
- `composer analyse` covers `staging/`; `composer analyse:production` checks core alone. `composer lint` covers `staging/`.

## Step 4, as implemented

The dashboard layout. Both builds show the same five tabs; the staging build adds its staging-only items and a "Preview production view" toggle. Option names, sanitizing and behaviour are unchanged, except where a Decision says otherwise (decisions 3 and 9).

### Tabs and fields, production build (no `staging/`)

| Tab | Shown (core) | Advanced (collapsed, in the same form) | Not in the form |
|---|---|---|---|
| **Overview** | Description, Open /.well-known/ucp, alerts, Production pre-flight, Merchant Center checklist, health checks (with a **Debug logging** row: Notice while on). | none | |
| **Setup** | **Store and environment:** Environment, Merchant Center account ID. **Payments:** Stripe status and publishable key (read-only), Google Pay merchant ID. **Checkout:** Ship to countries, Privacy policy URL, Terms of service URL. | **Protocol:** UCP version (read-only), Profile cache, Platform version check, Trusted platform hosts, Require Idempotency-Key. **Capabilities:** Fulfillment, Discounts, Order webhooks (status only, locked on) and the capabilities table. **Checkout sessions:** Session lifetime, Complete lock timeout. **Security:** Access token lifetime, Request signature verification. | API key (status, encryption key source, Generate/Rotate), OAuth client (token endpoint, client ID, Create/Rotate/Remove), Google webhook API key. Each has its own form. |
| **Products & feed** | **Product IDs and eligibility:** ID format, and the "Google rules active" line when Google ineligible-category rules are stored (1.2.1: the field itself is no longer shown). **Merchant Center feed:** Feed. | **Product IDs and exclusions:** ID source, Custom meta key, Excluded product types, Excluded categories. **Feed contents:** Format, variant_option, item_group_id / item_group_title, cart_eligibility, Prices, Rebuild every. | ID preview; feed instructions, Fetch URL, last built, **Generate feed now**; **New feed URL** under its own collapsed Advanced (decision 7). |
| **Orders & logs** | **Order webhooks:** endpoint (read-only), Tracking URL per carrier. | **Order webhooks:** Order webhook URL, Retry for, Events. **Logs and data retention:** Debug logging, Data retention. | Order webhook deliveries log (search, Retry Now), Recent checkout sessions (decision 11). |
| **Tools** | Stuck sessions (Release, Payment handled), Flush rewrite rules, Run retention cleanup, Live profile, **Signing key** with **Rotate signing key** and its confirm dialog (decision 8). | none | |

The production build has 37 settings fields (36 editable plus the read-only UCP version): 10 shown (decisions 5 and 6 moved Ineligible categories, Privacy and Terms to core) and 27 under Advanced. The staging build adds Sandbox mode, the 38th. Since 1.2.1, Ineligible categories (Google) is a hidden field (`'hidden' => true`: defined and sanitized, on no form), so 36 fields are on the forms: 9 shown and 27 under Advanced. The table in `tests/phpunit/test-dashboard-layout.php` (`test_core_fields_are_open_and_advanced_fields_collapsed_in_the_same_form`) is the reference.

### Staging build (with `staging/`)

The same tabs and sections, plus:

| Item | Where |
|---|---|
| Sandbox mode | Setup > Payments (added to `cucp_payments` by `cucp_settings_fields`, placed in the group's first section) |
| "Simulated payments: Active / Not active" | Setup > Payments status table |
| Order webhooks as an on/off switch (decision 3) | Setup > Advanced > Capabilities |
| Sandbox mode health row | Overview |
| "Fix before switching to Production." pre-flight wording | Overview |
| Simulated payments sentence in the Environment help | Setup |
| Debug logging default `yes` (decision 9) | Orders & logs > Advanced (default only) |
| **Preview production view** toggle | Above the tabs |
| Sandbox ON / blocked admin notices | Every admin screen (hidden on the plugin page in the preview; simulation itself is unchanged) |

**Preview production view** is view only. It is a URL argument (`cucp_preview=1`), carried by the tab links, the log search and the forms' return address, and never stored: no option, no user meta, no Environment change. In the preview the staging-only fields are not rendered, so saving a tab from the preview keeps their stored values (decision 2), and the Order webhooks lock is shown as status without posting anything.

### How it works

- **Layout:** `admin/class-layout.php` (`Admin\Layout`) lists the tabs, each tab's sections (core or Advanced) and their fields, the save order of each tab's option groups, and the old tab slugs. Field definitions and sanitizing stay in `Settings`.
- **One save handler per tab** (decision 1): each settings tab is one form posting to `admin-post.php?action=cucp_save_tab` with the nonce `cucp_save_tab_<tab>`. `Settings::handle_save_tab()` checks `manage_woocommerce` and the nonce, then `Settings::save_tab()` saves each option group of the tab separately with `update_option()`, so each group's existing Settings API sanitize callback runs (present markers, only-submitted fields, every validation). Save order: Setup saves `cucp_payments`, `cucp_checkout`, `cucp_capabilities`, `cucp_auth`, then `cucp_general` (its Production checks read the merchant ID). Notices work as before and a notice raised by two groups shows once. The handler then returns to the tab with the notices, as `options.php` does. Option groups stay registered, so `options.php` still saves a single group.
- **Order webhooks locked on** (decision 3): the field has `'locked' => true`. In the production build it renders as status and the form posts `yes` with its present marker, so saving Setup turns it back on if a staging site had turned it off. In the staging build it's the normal checkbox.
- **Debug logging** (decision 9): `Options::GROUPS` now holds the production default (`no`). Every default is read through `Options::group_defaults()`, which `staging/` changes back to `yes` with `cucp_option_defaults`. Only unstored values and new installs are affected; a stored value is kept. The health row is shown outside the staging view.
- **Old tab URLs:** `Layout::LEGACY_TABS` maps `general`, `capabilities`, `checkout`, `payments`, `security` → `setup`; `feed` → `products`; `webhooks`, `logs` → `orders`; `diagnostics` → `overview`. A GET to an old tab is redirected (`load-` hook of the page, `Settings::maybe_redirect_legacy_tab()`), keeping the log search. A POST to an old URL is not redirected: it's handled, then the new tab renders.
- **Texts that named tabs** (risk 11) now name the new tabs.

### Step 4 hooks (internal)

| Hook | Type | Fired in | Default | `staging/` uses it for |
|---|---|---|---|---|
| `cucp_admin_view` | filter (string) | `Settings::view()` | `production` | `staging`, or `preview` while `cucp_preview=1` |
| `cucp_admin_before_tabs` | action (active tab) | `Settings::render_page()`, above the tabs | nothing | The "Preview production view" toggle |
| `cucp_option_defaults` | filter (defaults, group) | `Options::group_defaults()` | `Options::GROUPS` | Debug logging default `yes` |

The step 3 hooks are unchanged. `staging/` reads the view with `Settings::shows_staging_items()` to hide its field, rows and wording in the preview.

### Files

New: `admin/class-layout.php`, `staging/admin/class-staging-view.php`, `tests/phpunit/test-dashboard-layout.php`. Changed: `admin/class-settings.php` (tabs, forms, save handler, redirect, view), `admin/class-diagnostics.php` (debug logging row, log links), `admin/class-preflight.php`, `admin/class-merchant-center-checklist.php` and `includes/*` (texts naming tabs), `includes/class-options.php` (`group_defaults()`, debug default), `staging/bootstrap.php`, `staging/admin/class-sandbox-admin.php`, the admin guide and summary.

## Step 5, as implemented: release build

Decisions 13 and 14. `bin/build-release.php` builds both ZIPs from a tag or commit. It uses `git archive`, so only committed files are included, with the line endings as committed.

### Build command

From the plugin folder, with a clean working tree:

```
php bin/build-release.php v1.1.9
```

| Argument | Meaning |
|---|---|
| `<tag-or-commit>` | What to build. Default `HEAD`. |
| `--out=<dir>` | Where the ZIPs go. Default: the `CUCP_RELEASE_DIR` environment variable, else `ucp-releases` in your home folder (for example `C:\Users\<you>\ucp-releases`). |
| `--force` | Replace ZIPs that already exist. Without it, the build refuses. |

`composer build -- v1.1.9` runs the same command.

It writes:

| ZIP | Top folder | Contents |
|---|---|---|
| `wordpress-google-ucp-<version>-<shortsha>.zip` (production) | `wordpress-google-ucp` | The plugin without `staging/` and without the excluded files below. |
| `wordpress-google-ucp-main-<version>-<shortsha>.zip` (staging) | `wordpress-google-ucp-main` | The production files plus `staging/`. |

`<shortsha>` is the first 7 characters of the commit.

### Checks before building

The build refuses when:
- the working tree has uncommitted or untracked files;
- the plugin header `Version` and `CUCP_VERSION` differ;
- the tag named on the command line, or any version tag (`v1.2.3` or `1.2.3`) on the commit, doesn't match that version. A commit without a version tag builds with a note;
- a ZIP of that name already exists (unless `--force`).

### Left out of both ZIPs

- Folders: `tests/`, `bin/`, `vendor/`, `node_modules/`, `.github/`, `.claude/`, `.phpunit.cache/`.
- Dev and config files: `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `phpunit.xml(.dist)`, `.phpcs.xml(.dist)` / `phpcs.xml(.dist)`, `phpstan*.neon(.dist)` (including the baseline), `.gitignore`, `.gitattributes`, `.gitmodules`, `.editorconfig`, `.env*`, `.DS_Store`.
- Agent files: `AGENTS.md`, `CLAUDE.md`, `UCP_AUDIT_PROMPT.md`.
- Internal docs: `docs/review-round*.md`, `docs/staging-production-split.md` (this file), `docs/ucp-status.md` (the dev status tracker).

Both ZIPs keep `README.md`, `CHANGELOG.md`, `uninstall.php`, `docs/admin-guide.md`, `docs/admin-dashboard-summary.md` and `docs/production-checklist.md`. `vendor/` holds only dev tools (PHPUnit, PHPCS, PHPStan): the plugin loads nothing from it, and it isn't committed. The list lives in `CUCP_BUILD_EXCLUDE` at the top of the script: update both together.

### Checks after building

The script reopens both ZIPs and checks that:
- every entry is in the ZIP's top folder;
- both contain `coalition-google-ucp.php` with the expected version;
- the production ZIP has no `staging/` file, and no file that names a staging class. The class names are read from the `staging/` PHP files (today `SandboxAdmin`, `StagingView`, `SandboxPayments`, `SimulatedPaymentAdapter`), plus the `Coalition\GoogleUCP\Staging` namespace;
- the staging ZIP is exactly the production files plus `staging/` (with `staging/bootstrap.php`);
- neither ZIP holds a test, dev or config file, and each matches the exported files byte for byte.

If any check fails, it deletes both ZIPs and exits with an error.

### Also in step 5

In **Preview production view**, the "sandbox mode is ON" and "simulated payments are blocked" notices are hidden on the plugin page, as on the production build. Sandbox mode itself isn't changed, and the notice still shows on other admin screens.

## DECIDE list

1. **Save approach for mixed tabs:** one form per option group on the same production tab, or one custom save handler (risk 2).
2. **Hidden-field handling:** render Advanced fields collapsed in the same form, or change sanitize to keep stored values for keys that weren't posted, or both (risk 1).
3. **Order webhooks capability in production:** Advanced, or locked on with no switch.
4. **ID source and Custom meta key:** Advanced, or Core for stores that use meta.
5. **Ineligible categories (Google), Excluded product types, Excluded categories:** Advanced, or Core (policy compliance).
6. **Privacy policy URL and Terms of service URL:** Advanced, or Core (shown to buyers).
7. **New feed URL button:** Core, or Advanced.
8. **Signing key rotation:** Advanced on Setup, or the Tools tab.
9. **Debug logging default in production:** build default only, or a one-time migration that sets it off (risk 5).
10. **Stored `sandbox_mode = yes` in production:** silent force-off on save and activation, plus a Fail health row, or only the fail-closed guard (risk 4).
11. **Recent checkout sessions viewer:** staging only, or kept for live support (PII is masked).
12. **"Fix before switching to Production" prefix and Sandbox wording in pre-flight:** move behind a filter into `staging/`, or keep in core (they're strings on an environment branch).
13. **Staging ZIP contents:** whether the staging ZIP includes `tests/` and dev files, and whether staging keeps the `wordpress-google-ucp-main` folder (risk 9).
14. **Build script:** add one to the repository (for example `bin/build-zip.sh` with a production exclusion list), since ZIPs are built by hand today.
15. **Mechanism for staging hooks:** filters and actions fired from core (proposed: `cucp_settings_fields`, `cucp_health_checks`, `cucp_payments_status_rows`, `cucp_fallback_adapter`), or `class_exists()` checks only.
