I reviewed `feat/google-mvp` against `main` (73 files, about 15k lines) and didn't change anything. The money path is careful work and holds up against most races I tried. I found two High issues, both in rare "claim lost or slow Stripe" situations where money ends up wrong, and one launch question about which auth header Google sends.

## High

**1. The 90-second charge-budget check runs before the slow Stripe lookups, so a second charge is possible**
- **Where:** [class-payment-handler.php:742](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L742) checks the budget. The charge call at [:763](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L763) then runs `lookup_session_payment()` at [:358](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L358) before the POST at [:410](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L410).
- **The gap:** the lookup is one Search call, one fetch by id, and up to 10 List pages. Each uses the Stripe plugin's 70 s timeout (`class-wc-stripe-api.php` lines 305 and 404). So the real charge can start long after the 180 s lock has run out.
- **Failure:** Stripe is slow but not failing. The 5-minute sweep, or a platform retry after 180 s (the unfinished idempotency key has counted as abandoned since [class-idempotency.php:97](wp-content/plugins/wordpress-google-ucp/includes/class-idempotency.php#L97)), reconciles the session:
  1. No PaymentIntent exists yet, so the outcome is "not paid". The order is cancelled, the attempt number advances and the session is released.
  2. A new `/complete` charges with key `a(N+1)`.
  3. The original request then charges with key `aN`. That is two PaymentIntents for one checkout.
- The admin "Release stuck session" (force) opens the same gap.
- No test covers the time the lookups take ([test-claim-recheck.php:89-95](wp-content/plugins/wordpress-google-ucp/tests/phpunit/test-claim-recheck.php#L89-L95) only tests `claim_held`).
- **Fix:** re-check `holds_claim(CHARGE_BUDGET)` right before `WC_Stripe_API::request`, for example through a callback passed in `$extra_params`. Also cap the total time the lookups may take.

**2. A charged order that was already cancelled gets auto-refunded by the Stripe plugin, and this plugin can still link that refunded payment as paid**
- **What this plugin does:** [`record_charge_after_release()`](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1125-L1132) copies `_stripe_intent_id` onto an order that may already be cancelled.
- **What the Stripe plugin does:** its `payment_intent.succeeded` handler finds orders by that meta key (`get_order_by_intent_id` fallback, webhook handler around line 3527). For a cancelled order it defers the event and automatically refunds it (`handle_deferred_payment_for_cancelled_order`, around line 2318, filter `wc_stripe_auto_refund_cancelled_order`, on by default).
- **Why linking still happens:** the next `/complete` links that PaymentIntent as paid. [`checked_link()`](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L214-L224) only checks status, amount and currency. A refunded PaymentIntent keeps `status: succeeded`.
- **Result:** a paid WooCommerce order and an order-created webhook to Google, with no money kept. If the link wins the race, two orders carry the same intent id and the refund can still land on it.
- **Fix:** pick one policy. Either keep the charge for linking (use your own meta, or return false from `wc_stripe_auto_refund_cancelled_order` for UCP orders), or let it refund and never link. In either case, `checked_link` should expand `latest_charge` and refuse charges that are refunded or disputed.

## Medium

**3. Google's checkout page says it sends `Authorization: Bearer`, but only `X-API-Key` is accepted**
- [class-auth.php:67](wp-content/plugins/wordpress-google-ucp/includes/class-auth.php#L67) rejects anything without `X-API-Key`.
- Google's native-checkout-api page has a page-level note: "Google includes an `Authorization: Bearer <access_token>` header in requests to these endpoints." The authentication guide lists API key or OAuth but doesn't say how the choice is made.
- If Google's integration sends only the Bearer token, every call returns 401. Add this to the "Confirm with Google" list as a launch blocker.

**4. Shipped events usually lack `tracking_url`**
- [class-order-webhooks.php:359-373](wp-content/plugins/wordpress-google-ucp/includes/class-order-webhooks.php#L359-L373) reads only `custom_tracking_link`. As far as I know, Shipment Tracking leaves that empty for its built-in carriers (UPS, USPS and so on) and builds the link when it is displayed.
- Without the plugin, WooCommerce "completed" sends `shipped` with no tracking at all. The code only logs a warning ([:326](wp-content/plugins/wordpress-google-ucp/includes/class-order-webhooks.php#L326)).
- Google: "The `tracking_number` and `tracking_url` fields are required for shipped events." It is not in the rejection list, so the likely effect is that Google can't group items on "My orders", not a hard rejection.

**5. Order-webhook totals are wrong for tax-inclusive stores, and fees are missing**
- [class-order-entity.php:341-371](wp-content/plugins/wordpress-google-ucp/includes/class-order-entity.php#L341-L371).
- Google ("Tax-inclusive pricing"): "omit separate `"tax"` entries". Its example also says the subtotal "must include tax". The code always adds `tax` when tax is enabled, and uses the pre-tax `get_subtotal()`.
- Since the order-totals review fix, cart fees are on the order, but no `fee` line is sent. The parts then don't add up to `total`, unlike the checkout totals in [class-checkout.php:221](wp-content/plugins/wordpress-google-ucp/includes/class-checkout.php#L221).

**6. The List API check doesn't scale and adds latency to `/complete`**
- [class-payment-handler.php:185-202](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L185-L202) reads up to 1,000 of the merchant's PaymentIntents since the session's oldest order.
- On a busy store, or a session that stays unknown for hours (the window keeps growing), the result is `lookup_failed` every time, so the session stays locked forever.
- Each retry and each sweep run also makes up to 12 sequential Stripe calls, against a 10 s complete target. The sweep handles up to 50 sessions.
- **Fix:** store the PaymentIntent id on the order before confirming it (create, save the id, then confirm), then fetch it by id. That also removes most of the Search/List logic.

## Low / nits

- **Custom adapters:** [class-payment-handler.php:1009-1031](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1009-L1031) says a custom adapter can answer `paid` through `cucp_reconcile_payment`, but `paid` with no `$intent` falls through to "unknown". The `cucp_reconcile_charge_result` filter named in the docblock doesn't exist.
- **Charged after release:** `_cucp_charged_after_release` is only an order note and a log line. No Overview alert, although the buyer may have been charged with no paid order.
- **Order lookup limit:** `session_orders()` is capped at 20 ([:896](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L896)). With more orders, `lookup_since` can start after the oldest attempt.
- **Replayed retry message:** the recoverable "Try again" `payment_failed` from the budget check ([:749-756](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L749-L756)) is stored under the Idempotency-Key, so a retry with the same key replays it for 48 h.
- **Digital orders:** these go straight to `delivered` without `shipped` ([class-order-webhooks.php:158-162](wp-content/plugins/wordpress-google-ucp/includes/class-order-webhooks.php#L158-L162)). Google says the shipped-then-delivered order is mandatory; check with Google whether digital orders are exempt.
- **API key constant:** `CUCP_API_KEY` has no minimum length ([class-secrets.php:215](wp-content/plugins/wordpress-google-ucp/includes/class-secrets.php#L215)).

## Checked and fine

- **`/complete` claims:** an atomic claim on the version that was read; status guards on update, cancel and complete; recovery re-claims the row and fences out older requests; a request that loses its claim never marks an order paid. The atomic claim and the re-check before marking paid work; the remaining gap is finding 1.
- **Stripe outcomes:** unknown outcomes and the per-attempt idempotency key handle timeouts, `api_error` and `idempotency_error` correctly. A declined attempt deletes its order only when Stripe charged nothing.
- **Idempotency:** fails closed with 503; 409, 429, 5xx and `complete_in_progress` are not stored; same key with a different body gets 409. This matches the 2026-04-08 REST and signatures pages.
- **Webhooks:** one claim per attempt row, ordered per order, older snapshots dropped, 24 h retry window, RFC 9421 signing, API key sent in a header, not the URL.
- **Auth and secrets:** API key stored as an HMAC hash and compared in constant time; AES-256-GCM at rest; no secrets in forms; admin actions have nonces and capability checks; profile fetches limited to trusted hosts.
- **Privacy:** session data encrypted with an email hash, PII masking in logs, exporter and eraser, retention job.
- **Payment errors:** HTTP 200 with `messages[]`, as Google's Sep 2026 update requires.

Two spec conflicts I left alone: ucp.dev's REST header table marks `Idempotency-Key` as required while its prose says SHOULD, and Google says "no authentication is required" while the spec says businesses SHOULD authenticate. The plugin's handling of both is reasonable.

I can turn this into a shareable review page for the developer if that's useful.
