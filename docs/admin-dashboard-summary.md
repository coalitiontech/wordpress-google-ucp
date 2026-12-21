# Google UCP plugin: admin dashboard summary

A short overview of the plugin's dashboard. For every setting in detail, see the [full admin guide](admin-guide.md).

## What the plugin does

The plugin lets shoppers buy from the store directly inside Google's AI shopping (Google AI Mode and Gemini), paying with Google Pay, without visiting the website. Each purchase becomes a normal WooCommerce order, paid through the store's Stripe account, and the plugin keeps Google informed as the order is shipped, delivered, cancelled or refunded. The store stays the seller of record.

## Where to find it

In wp-admin, go to **WooCommerce > Google UCP**. Shop Managers and Administrators can open it. A coloured badge next to the title shows the mode: red "Environment not set", yellow "Sandbox" (test) or green "Production" (live).

## The dashboard tabs

There are five tabs: **Overview · Setup · Products & feed · Orders & logs · Tools**. Each settings tab shows what most stores need. Settings that are rarely changed sit in a collapsed **Advanced** section at the bottom of the same tab; their defaults suit most stores. Saving a tab saves everything on it, Advanced included, and nothing on the other tabs. Old links to the earlier tabs (for example General or Payments) open the tab that holds those settings now.

**Overview:** the status page. Start here. See the next section.

**Setup:** the store's connection to Google.
- Environment: Sandbox (test) or Production (live). Nothing works until one is chosen, and it must match Stripe's mode.
- Merchant Center account ID: needed to send order updates to Google.
- Stripe status: shows whether Stripe is connected, and in test or live mode. Stripe itself is set up in WooCommerce's payment settings.
- Google Pay merchant ID: required for live payments.
- Ship to countries: set to United States, since Google checkout serves US shoppers.
- Privacy policy and terms URLs: links Google shows to the shopper.
- API key or OAuth client: the credentials Google uses. They're shown once when created and must be entered in Merchant Center.
- Google webhook API key: provided by Google during onboarding. Without it, order updates are queued but not sent.
- Advanced: protocol details (such as Require Idempotency-Key), the features offered to Google (shipping, discounts, order updates), checkout session timing, and request signature verification (an optional extra check, off by default). Order updates are required by Google, so the production version keeps them switched on.

**Products & feed:** which products Google can sell, how they're identified, and the feed that tells Google about them.
- ID format: the product ID must match the ID used in Merchant Center. A preview shows the result.
- Google rules: rules set in earlier versions for kinds of products Google doesn't allow (such as used or age-restricted items) still apply, and are listed on one line. To exclude a whole category, use Excluded categories under Advanced.
- Feed: must be on, or no product is eligible.
- Fetch URL: a private address to add in Merchant Center. Treat it like a password.
- Advanced: where the product ID comes from, excluded product types and categories, what the feed contains (such as prices, only needed if the main product feed doesn't keep them up to date), how often it's rebuilt (daily by default), and creating a new feed URL.

**Orders & logs:** order updates sent to Google, and records.
- Tracking URL per carrier: builds tracking links, which Google requires on shipped orders.
- The order updates sent to Google, with a retry button, and the most recent checkouts.
- Advanced: a different address for order updates (normally left empty), how long failed updates are retried, which optional updates are sent (cancellations, refunds, returns and disputes, all on by default), debug logging (detailed logs with personal details always hidden; off by default in production), and how long logs and expired checkouts are kept (30 days by default; orders are never deleted).

**Tools:** maintenance actions, and the store's signing key. See "Tools and actions" below.

**On the staging site only:** a few test-only items, such as simulated payments ("Sandbox mode"), and a **Preview production view** button above the tabs. The preview shows the dashboard as the live site will see it. It's view only: it changes no setting.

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
| Retry a failed order update | Orders & logs | Safe |
| Release a stuck checkout (checks with Stripe first) | Tools | Safe, once the payment attempt has finished |
| Mark a payment as handled in Stripe, then release | Tools | Safe only after the payment is refunded or resolved in Stripe |
| Flush rewrite rules (fixes a missing store profile) | Tools | Safe |
| Run the data clean-up now | Tools | Safe, but deleted logs can't be recovered |
| Generate the feed now | Products & feed | Safe |
| Create a new feed URL | Products & feed (Advanced) | **Unsafe** unless Merchant Center is updated straight away: the old URL stops working |
| Generate or rotate the API key, or rotate or remove the OAuth client | Setup | **Unsafe**: Google is locked out until Merchant Center has the new credentials |
| Rotate the signing key (asks to confirm) | Tools | Safe: the old key keeps working for 7 days |
| Send "delivered" or re-send "shipped" with tracking | Order screen | Safe |

## Staging vs production

| Setting | Staging | Production |
|---|---|---|
| Environment | Sandbox | Production |
| Stripe keys | Test keys only, Stripe in test mode | Live keys, entered by the Stripe account owner, Stripe in live mode |
| Google Pay merchant ID | Optional | Required |
| Feed URL | The staging site's own URL, used for testing only | The production site's own URL, added to the live Merchant Center account |
| Debug logging | On by default | Off by default; a Notice shows on the Overview while it's on |
| Dashboard | The live tabs, plus test-only items and a **Preview production view** button | The five tabs only |

Going live has its own step-by-step list: [production checklist](production-checklist.md).

## Key warnings

- **Never delete the plugin.** Deleting it wipes all its settings, keys and records, and Google checkout stops until everything is set up again. Deactivating is safe. Updates are done by uploading the new version and choosing "Replace current with uploaded".
- **Use test keys only on staging.** Never put live Stripe keys or real cards on a staging or test site, and never share keys in tickets, chat or email.
- **Set CUCP_ENCRYPTION_KEY before going live.** A developer or the host adds this to the site's configuration file. Without it, a routine security change on the server can break Google checkout until every key is recreated. Set it once and never change it.

## Full details

See the [admin guide](admin-guide.md) for every setting, its default and recommended values, how to fix each warning, and troubleshooting.
