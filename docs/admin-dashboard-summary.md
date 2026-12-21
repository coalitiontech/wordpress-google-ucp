# Google UCP plugin: admin dashboard summary

A short overview of the plugin's dashboard. For every setting in detail, see the [full admin guide](admin-guide.md).

## What the plugin does

The plugin lets shoppers buy from the store directly inside Google's AI shopping (Google AI Mode and Gemini), paying with Google Pay, without visiting the website. Each purchase becomes a normal WooCommerce order, paid through the store's Stripe account, and the plugin keeps Google informed as the order is shipped, delivered, cancelled or refunded. The store stays the seller of record.

## Where to find it

In wp-admin, go to **WooCommerce > Google UCP**. Shop Managers and Administrators can open it. A coloured badge next to the title shows the mode: red "Environment not set", yellow "Sandbox" (test) or green "Production" (live).

## The dashboard tabs

**Overview:** the status page. Start here. See the next section.

**General:** the basics.
- Environment: Sandbox (test) or Production (live). Nothing works until one is chosen, and it must match Stripe's mode.
- Merchant Center account ID: needed to send order updates to Google.
- Require Idempotency-Key: protects against duplicate requests. Turn it on once Google is confirmed to send the key.

**Capabilities:** which optional features are offered to Google.
- Fulfillment: shipping options. Leave on unless the store only sells digital products.
- Discounts: lets shoppers use WooCommerce coupons.
- Order webhooks: sends order updates to Google. Google requires this, so keep it on.

**Products & eligibility:** which products Google can sell, and how they're identified.
- ID format: the product ID must match the ID used in Merchant Center. A preview shows the result.
- Excluded product types and categories: products that can't be bought through Google.
- Ineligible categories (Google): kinds of products Google doesn't allow, such as used, personalised or age-restricted items.

**Checkout:** checkout rules.
- Ship to countries: set to United States, since Google checkout serves US shoppers.
- Privacy policy and terms URLs: links Google shows to the shopper.
- Session lifetime: how long an unfinished checkout stays open (24 hours by default).

**Payments:** Google Pay and Stripe.
- Stripe status: shows whether Stripe is connected, and in test or live mode. Stripe itself is set up in WooCommerce's payment settings.
- Google Pay merchant ID: required for live payments.
- Sandbox mode: simulates payments when Stripe isn't available. Test only, and it can't be turned on in Production.

**Security:** how Google proves who it is.
- API key or OAuth client: the credentials Google uses. They're shown once when created and must be entered in Merchant Center.
- Request signature verification: an optional extra check. It's off by default.
- Signing key: the store's own key for signing order updates. It can be renewed at any time.

**Webhooks:** order updates sent to Google.
- Google webhook API key: provided by Google during onboarding. Without it, order updates are queued but not sent.
- Events: "order created", "shipped" and "delivered" are always sent. Cancellations, refunds, returns and disputes are optional and on by default.
- Tracking URL per carrier: builds tracking links, which Google requires on shipped orders.

**Merchant Center feed:** tells Google which products can be bought through its checkout.
- Feed: must be on, or no product is eligible.
- Fetch URL: a private address to add in Merchant Center. Treat it like a password.
- Rebuild every: how often the feed is refreshed (daily by default).
- Prices: only needed if the main product feed doesn't keep prices up to date.

**Logs & debugging:** records and housekeeping.
- Debug logging: detailed logs, with personal details always hidden.
- Data retention: how long logs and expired checkouts are kept (30 days by default). Orders are never deleted.
- The tab also lists the order updates sent to Google and the most recent checkouts.

**Tools:** maintenance actions. See "Tools and actions" below.

## The Overview tab

- **Alerts** appear at the top only when something needs attention:
  - order updates to Google are failing;
  - a shopper may have been charged without a paid order;
  - shipped orders were reported to Google without tracking.
- **Production pre-flight** lists what must be ready before going live: the environment and Stripe mode, the Google Pay merchant ID, the encryption key, caching rules, the server's scheduled tasks, the ship-to countries and the plugin folder name.
- **Merchant Center setup** is a checklist of items set up in Merchant Center, which the plugin can't check, such as the return policy and customer support details. Tick each one once it's done there.
- **Health checks** show the status of each part: HTTPS, Stripe, Google Pay, order updates, the feed, stuck checkouts, errors caused by other plugins, and more.

Each check shows **Pass**, **Notice** (works, but should be improved) or **Fail** (Google checkout won't work properly).

## Tools and actions

| Action | Where | Safe on a live store? |
|---|---|---|
| Open the store profile | Overview | Safe: view only |
| Save the Merchant Center checklist | Overview | Safe |
| Retry a failed order update | Logs & debugging | Safe |
| Release a stuck checkout (checks with Stripe first) | Tools | Safe, once the payment attempt has finished |
| Mark a payment as handled in Stripe, then release | Tools | Safe only after the payment is refunded or resolved in Stripe |
| Flush rewrite rules (fixes a missing store profile) | Tools | Safe |
| Run the data clean-up now | Tools | Safe, but deleted logs can't be recovered |
| Generate the feed now | Merchant Center feed | Safe |
| Create a new feed URL | Merchant Center feed | **Unsafe** unless Merchant Center is updated straight away: the old URL stops working |
| Generate or rotate the API key, or rotate or remove the OAuth client | Security | **Unsafe**: Google is locked out until Merchant Center has the new credentials |
| Rotate the signing key | Security | Safe: the old key keeps working for 7 days |
| Send "delivered" or re-send "shipped" with tracking | Order screen | Safe |

## Staging vs production

| Setting | Staging | Production |
|---|---|---|
| Environment | Sandbox | Production |
| Stripe keys | Test keys only, Stripe in test mode | Live keys, entered by the Stripe account owner, Stripe in live mode |
| Google Pay merchant ID | Optional | Required |
| Feed URL | The staging site's own URL, used for testing only | The production site's own URL, added to the live Merchant Center account |
| Debug logging | On | On during launch, then as the team decides |

Going live has its own step-by-step list: [production checklist](production-checklist.md).

## Key warnings

- **Never delete the plugin.** Deleting it wipes all its settings, keys and records, and Google checkout stops until everything is set up again. Deactivating is safe. Updates are done by uploading the new version and choosing "Replace current with uploaded".
- **Use test keys only on staging.** Never put live Stripe keys or real cards on a staging or test site, and never share keys in tickets, chat or email.
- **Set CUCP_ENCRYPTION_KEY before going live.** A developer or the host adds this to the site's configuration file. Without it, a routine security change on the server can break Google checkout until every key is recreated. Set it once and never change it.

## Full details

See the [admin guide](admin-guide.md) for every setting, its default and recommended values, how to fix each warning, and troubleshooting.
