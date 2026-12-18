## Round-3 re-review: all eight findings are fixed, but there are two new payment issues and checkout totals still break Google's tax-inclusive rule

I reviewed the 8 commits from d1bb7a1 to 6e2d1ce (29 files). I ran `composer test`: 262 tests pass. I didn't run lint or PHPStan, and I didn't change, save or commit anything.

### Your tax question: yes, the rule applies to checkout totals too

Google's native-checkout-api page for 2026-04-08 has its own **"Tax-inclusive pricing"** section under "Create checkout session". It says the rules apply "when providing checkout session data":
- The `subtotal` must include all taxes.
- Leave out the `type: "tax"` entry.
- Give `display_text` for `subtotal` (e.g. "Subtotal (including taxes)") and for `fulfillment`.

Google's create-response example carries the same notes. The update example and the full-checkout example don't, but nothing limits the rule to orders.

The code always does the opposite:
- [class-cart-calculator.php:259](wp-content/plugins/wordpress-google-ucp/includes/class-cart-calculator.php#L259) builds a subtotal without tax.
- [class-checkout.php:227](wp-content/plugins/wordpress-google-ucp/includes/class-checkout.php#L227) always adds a separate `tax` line.

So the reason given in [ucp-status.md:266](wp-content/plugins/wordpress-google-ucp/docs/ucp-status.md#L266) for leaving checkout unchanged ("the rule is stated for the order entity") is wrong. There's also a side effect: since b94e493, a tax-inclusive store shows the buyer a subtotal without tax at checkout and a subtotal with tax on the order.

Two points the docs don't settle:
- No page says whether line-item prices or shipping-option totals should include tax.
- ucp.dev defines `subtotal` as the "Sum of line item prices". So prices that include tax would keep the checkout consistent with itself, but that's my inference, not a stated rule.

### The round-3 findings

| # | Commit | Verdict |
|---|---|---|
| **1** (High) charge-time check ran before the slow lookups | 3d4c26b | **Fixed.** The PaymentIntent is now created unconfirmed and its id saved on the order. The claim is re-checked (`can_charge`) right before confirming. The confirm call (≤ 70 s) fits inside the 90 s budget, and all lookups share a 20 s cap. |
| **2** (High) auto-refund, then a refunded PaymentIntent linked as paid | 9d7097e | **Fixed.** `_stripe_intent_id` is no longer put on unpaid orders, and refunded or disputed charges are never linked. But this creates new finding B below. |
| 3 Bearer auth | dc99cbc | **Fixed** with OAuth client credentials. The token endpoint and token storage look sound, and the admin action has its capability check and nonce. |
| 4 Tracking URL | 04122e8 | **Fixed.** |
| 5 Order totals | b94e493 | **Mostly fixed.** One part is missing: finding D. |
| 6 List API scan | 3d4c26b | **Fixed.** Orders now carry their PaymentIntent id; only orders from before this change still use Search/List. |
| Lows | e6189d4 | **Fixed**, except digital orders, which the team made open question 12. |

### New findings

**A. Medium-High: a confirm refused because the payment already succeeded is treated as "nothing charged".**
- **Where:** the error handling after confirm ([class-payment-handler.php:753](wp-content/plugins/wordpress-google-ucp/includes/class-payment-handler.php#L753)), and the replay branches after create at lines 685 and 693.
- **What goes wrong:** When an idempotent create is repeated, Stripe returns the original response (`requires_payment_method`), not the PaymentIntent's current state.
  - So the "already paid" branch at :685 never runs against real Stripe.
  - The code then confirms a PaymentIntent that may already have succeeded. Stripe refuses with `invalid_request_error` / `payment_intent_unexpected_state`.
  - The code reads that as "no charge": it deletes the order, moves to the next attempt, and tells the buyer the payment failed (unrecoverable).
  - A retry then charges again under the next attempt's key: a double charge.
- **When it can happen:** the order that holds that PaymentIntent id has left the four statuses being checked. For example, the merchant deleted, trashed or changed the status of a cancelled order, or the id was never saved.
- **Why tests pass:** the test stub returns the PaymentIntent's current state on a repeated create ([class-wc-stripe-stubs.php:205](wp-content/plugins/wordpress-google-ucp/tests/phpunit/stubs/class-wc-stripe-stubs.php#L205)), which real Stripe doesn't do.
- **Fix:** after any confirm error other than a card error, fetch the PaymentIntent by id and decide from its live status. Make the stub return the original create response on a repeat.

**B. Medium: a refunded or disputed payment locks the checkout session for good.**
- **What goes wrong:** `unconfirmed` outranks `none` (:264), so one refunded PaymentIntent on any of the session's orders blocks everything.
  - Every `/complete` call returns "unknown" and leaves the session locked.
  - Reconciliation maps `unconfirmed` to unknown, and the admin "release" returns unknown too ([class-diagnostics.php:65-69](wp-content/plugins/wordpress-google-ucp/admin/class-diagnostics.php#L65-L69)).
  - The new "dismiss" action only hides the alert.
  - The 5-minute sweep keeps calling Stripe for that session indefinitely.
- **Why it matters now:** the plugin's own order note tells merchants to refund in Stripe, which leads straight into this lock.
- **Fix:** treat a fully refunded charge as "nothing paid", and give the merchant a way to release partly refunded or disputed sessions.

**C. Medium: checkout totals ignore the tax-inclusive rule.** Details are in the answer to your question above.

**D. Low: order-webhook totals for tax-inclusive stores lack a `display_text` on the shipping line.**
- **Where:** [class-order-entity.php:374](wp-content/plugins/wordpress-google-ucp/includes/class-order-entity.php#L374).
- **Why:** Google's order-lifecycle guide asks for one on the fulfillment line, e.g. "Shipping".

**E. Low: the code doesn't check that the PaymentIntent id was saved before confirming.**
- **Where:** :699.
- **What goes wrong:** if that save fails silently, the order looks like one that was "never confirmed". Reconciliation would then call it "not paid" even if the payment went through.
- **Fix:** re-read the order from the database and check the id before confirming.

**F. Nit: "send shipped again with tracking" adds a second `shipped` event.** The first one, without tracking, stays in the order data sent to Google.
