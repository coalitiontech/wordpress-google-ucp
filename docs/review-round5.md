## Round 5: final pre-merge review. Round 4 is fixed, but a deleted order can still leave a buyer charged with no order

I reviewed `feat/google-mvp` against `main` at `2c4a040` (64 commits, 83 files), focusing on the payment path: charge, reconcile, recovery, refunds and deleted orders. I ran `composer test`: 285 tests and 1,855 assertions pass. I didn't run lint, PHPStan or the live Stripe suite, and I didn't change any code.

**Recommendation:** fix finding 1 before merging. The rest can be follow-ups.

### The round-4 findings

| # | Commit | Verdict |
|---|---|---|
| **A** refused confirm read as "nothing charged" | e398262 | **Fixed.** After any confirm error other than a card error, the PaymentIntent is fetched by id and its live status decides. `api_error`, `idempotency_error` and `idempotency_key_in_use` stay unknown. The stub now replays the original create response. |
| **B** refunded payment locks the session | 49481e9 | **Fixed** for full refunds (counted as nothing paid) and for partly refunded or disputed payments (Tools tab, skipped by the sweep). Other "unconfirmed" reasons still lock the session: see finding 2. |
| **C** checkout totals and the tax-inclusive rule | 5ca5071 | **Fixed.** |
| **D** shipping line label | 78a6a6a | **Fixed.** |
| **E** PaymentIntent id not read back | 6d270fe | **Fixed.** The id is read back from the database before the confirm call. |
| **F** second `shipped` event | e36eb11 | **Fixed.** |
| Deleted orders | 2c4a040 | **Mostly fixed.** Every PaymentIntent is recorded on the session row, and recovery fetches it by id. What happens after the session is released to link the payment is finding 1. |

### High

**1. `release_to_link` can leave a buyer charged with no order and no alert.**
- **Where:** [class-session-manager.php:799-812](wp-content/plugins/wordpress-google-ucp/includes/class-session-manager.php#L799-L812). When Stripe says "paid" but the order is gone, recovery sets the session back to `ready_for_complete`. Only a later `/complete` links the payment.
- **Nothing makes that later `/complete` happen.** From `ready_for_complete`, each of these loses the payment:
  - The platform cancels the session. [cancel_session():897-904](wp-content/plugins/wordpress-google-ucp/includes/class-session-manager.php#L897-L904) allows it and never checks the recorded PaymentIntents.
  - The session expires. [get_session():417-419](wp-content/plugins/wordpress-google-ucp/includes/class-session-manager.php#L417-L419) reports it as canceled, and `/complete` answers 409.
  - Retention deletes the row, together with its `payment_intents` column. [class-retention.php:94](wp-content/plugins/wordpress-google-ucp/includes/class-retention.php#L94) skips only `complete_in_progress` rows.
  - The platform gave up after `/complete` returned `complete_in_progress`, which is likely after an unknown outcome.
- **What the merchant sees:** one `logger->error` line, plus a one-time admin notice if they pressed Release themselves. The "charged after release" alert on the Overview tab needs an order, and here the order is gone. Clearing `needs_merchant` at :797 removes the last trace.
- **Fix:** keep the session locked, or create the order and link the payment during recovery. At minimum, show an Overview alert stored outside the session row (an option, like `NEEDS_MERCHANT_OPTION`). Also block cancel and retention for sessions with a succeeded payment that isn't linked.

### Medium

**2. An "unconfirmed" payment whose reason isn't partly-refunded or disputed locks the session for good.**
- **Where:** `MERCHANT_REASONS` ([class-payment-handler.php:1076](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1076)) covers only `partly_refunded` and `disputed`. The other reasons (`amount`, `charge_status`, `status`, and the metadata mismatch at [:392](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L392)) become `unknown` everywhere:
  - `/complete` returns `intent_unconfirmed` (:779-782).
  - Reconcile returns `unknown` (:1719).
  - Admin Release returns `unknown`.
  - `accept_payment_issues()` won't act on them (:1612).
  - The sweep calls Stripe for the session every 5 minutes, indefinitely.
- **How it happens (finding 1's path):**
  1. Recovery returns `released_to_link`.
  2. A WooCommerce price, tax or coupon change, or a buyer PUT, changes the session total. [revalidate_for_completion():1153-1166](wp-content/plugins/wordpress-google-ucp/includes/class-session-manager.php#L1153-L1166) saves the new total, and PUT is allowed in `ready_for_complete`.
  3. The next `/complete` compares the paid amount X to the new total Y, gets `held('amount')`, and the session locks.
- **Fix:** add `amount` to the reasons the merchant can settle from the Tools tab, and show the reason there. Better still, when releasing to link, freeze the session so it can't be changed until the payment is linked.

**3. A forced release while a charge is running can put a "refund this in Stripe" note on a correctly paid order.**
- **Where:** [finalize_paid_order():1812-1816](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1812-L1816) sends every order that isn't `pending`, `failed` or `on-hold` to `record_charge_after_release()`, including one already marked paid.
- **How it happens:** the Tools tab lists every `complete_in_progress` session, including fresh ones ([class-diagnostics.php:361-398](wp-content/plugins/wordpress-google-ucp/admin/class-diagnostics.php#L361-L398)), and Release passes `force=true`.
  1. The merchant releases while a confirm is in flight.
  2. Recovery's `settle_intent` sees the payment succeeded and marks the order paid.
  3. The original request returns, `finalize_paid_order` sees status `processing` and calls `record_charge_after_release()`.
  4. That sets `_cucp_charged_after_release` on the paid order and adds the note "The order was not marked paid… otherwise refund it in Stripe". The Overview alert appears, and the merchant may refund a valid order.
- The same can happen without the admin action if `cucp_stripe_lookup_seconds` is raised. 70 s for the confirm plus up to 60 s for the fetch after a refused confirm (:938) is more than the 90 s budget.
- **Fix:** in `record_charge_after_release`, do nothing when the fresh order is paid and its `_stripe_intent_id` matches. Optionally, offer Release only for sessions older than the lock timeout.

### Low

- **Transient failures tell the buyer to stop.** `intent_lookup_failed`, `intent_create_failed`, `intent_not_saved` and `gateway_unavailable` (:790, :818, :839, :848) end as `payment_failed` + `unrecoverable` ([:1407-1411](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1407-L1411)). Nothing was charged and a retry is safe, so these should be recoverable "try again". This matters most after finding 1: a short Stripe outage during the retry that would link the payment tells Google to give up.
- **The attempt number may not advance.** The release in [recover_stuck_session():824](wp-content/plugins/wordpress-google-ucp/includes/class-session-manager.php#L824) ignores the return value of `advance_payment_attempt()`. If it returns 0, the session is released on the old attempt. The next `/complete` replays the cancelled PaymentIntent and the buyer gets one unnecessary unrecoverable failure. There is no money risk.
- **Stale entries in `cucp_needs_merchant`.** The option is only cleared in `recover_stuck_session`, so entries for sessions that retention later deletes stay forever.
- **Limit of 200 in `charged_after_release_orders()`** ([:1473](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L1473)). Orders that are already linked count toward the 200, so on a long-running store older open alerts drop out of the list.
- **Out-of-date test count in the CHANGELOG.** The Verification section says 279 tests and 1,806 assertions; the suite now runs 285 and 1,855.

### Checked and fine

- **Create, then record, then confirm:** an id that doesn't stick is never confirmed. The session record is required before confirm. `can_charge` is re-checked after the slow lookups.
- **The current attempt's own PaymentIntent** isn't cancelled when it's only on the session (cancel=false). It is cancelled when it's on a previous order, but recovery has advanced the attempt in that case.
- **Refused confirm:** decided by the PaymentIntent's live status. Without a fetch, it is never read as "nothing charged". `api_error`, `idempotency_error` and `idempotency_key_in_use` stay unknown.
- **Refund checks:** full refund counts as none. Partly refunded and disputed payments wait for the merchant, and the sweep skips them. Accepted ids are stored in both the order meta and the session record.
- **Auto-refund conflict from round 3:** `_stripe_intent_id` is set only by `finalize_paid_order`.
- **Refund, cancellation and created webhooks:** cancelling unpaid attempts sends nothing (the `CREATED_SENT_META` guard). Stripe-dashboard refunds reach `woocommerce_order_refunded`.
- **Claim handling in REST:** versioned claim, fenced release and advance, unknown keeps the lock, exceptions keep the lock.

### Gaps in the tests

These match the findings above:
- `test-deleted-order.php` only covers the happy path of `released_to_link`. There is no test for cancel, expiry, a changed total or retention after it.
- There is no test for a forced release while a confirm is in flight.
