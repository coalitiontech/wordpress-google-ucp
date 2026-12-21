# Coalition Google UCP: admin guide

This guide is for the person who sets up and runs the plugin on a WooCommerce store: an agency or client admin, not a developer. It explains what each screen and setting does, in the order you see them in wp-admin.

Written for plugin version 1.2.1 with the five-tab dashboard (Overview · Setup · Products & feed · Orders & logs · Tools), from the plugin's code. Where the code doesn't settle a question, the guide says **TODO: confirm** instead of guessing.

Contents:

1. [Overview](#1-overview)
2. [Quick setup](#2-quick-setup)
3. [Dashboard tabs, field by field](#3-dashboard-tabs-field-by-field)
4. [Overview tab: health and pre-flight checks](#4-overview-tab-health-and-pre-flight-checks)
5. [Diagnostics and tools](#5-diagnostics-and-tools)
6. [Supplementary feed](#6-supplementary-feed)
7. [Authentication](#7-authentication)
8. [Orders](#8-orders)
9. [Payments](#9-payments)
10. [Going to production](#10-going-to-production)
11. [Troubleshooting](#11-troubleshooting)
12. [Warnings](#12-warnings)
13. [Settings reference](#13-settings-reference)

---

## 1. Overview

### What the plugin does

Google's AI shopping surfaces (Google AI Mode and Gemini) can buy from your store directly, without sending the buyer to your website. This is Google's **native checkout**, built on the **Universal Commerce Protocol (UCP)**. The plugin connects your WooCommerce store to it:

- **Profile.** It publishes a public description of your store at `https://your-site/.well-known/ucp`: what it supports, how to pay, and its public signing key. Google reads it.
- **Checkout.** Google creates, updates and completes checkouts through the plugin's REST API (`/wp-json/ucp/v1/...`). Prices, tax, shipping and stock are always recalculated by WooCommerce, never taken from Google.
- **Payment.** The buyer pays with Google Pay. The plugin charges the Google Pay token through the **WooCommerce Stripe Gateway** plugin.
- **Orders.** A completed checkout becomes a normal WooCommerce order. The plugin then tells Google when the order is created, shipped, delivered, canceled or refunded (**order webhooks**).
- **Feed.** It builds a **supplementary feed** for Google Merchant Center that marks which products can be bought through Google checkout.

Your store stays the **merchant of record**: the order, the payment and the customer relationship are yours.

Google's documentation: [Google UCP overview](https://developers.google.com/merchant/ucp/) · [Native checkout](https://developers.google.com/merchant/ucp/guides/overview/native-checkout)

### Where to find it in wp-admin

**WooCommerce > Google UCP.** You need the **manage_woocommerce** capability (Shop Managers and Administrators have it).

The page title shows a coloured badge with the current environment:

| Badge | Meaning |
|---|---|
| Red **Environment not set** | Nothing works yet. Google's requests get an error (HTTP 503) until you choose an environment. |
| Yellow **Sandbox** | Test mode: Google Pay TEST, Stripe test mode, no real money. |
| Green **Production** | Live: real buyers, real payments. |

The plugin also adds:

- an **Origin: Google UCP** filter on **WooCommerce > Orders** ([section 8](#8-orders));
- Google UCP order actions on each Google order ([section 8](#8-orders));
- a **Google UCP** checkbox (**Exclude from Google UCP checkout**) on each product's **Product data > General** panel ([section 3.2](#32-products--feed)).

### Requirements

| Requirement | Why |
|---|---|
| WordPress 6.5 or later | Checked on activation. Older versions show an error notice and the plugin stays off. |
| PHP 8.2 or later | Required by the plugin. |
| WooCommerce 11.0 or later, active | Checked on activation. The Stripe Gateway version used for Google Pay needs WooCommerce 11. |
| **WooCommerce Stripe Gateway** plugin, connected | Charges the Google Pay payment. Without it, payments fail. Only the staging build can simulate them, in Sandbox, if you allow it. |
| **HTTPS** | Google's requests are refused over plain HTTP, except on a local development site (`localhost`). |
| **Server cron** (recommended) | Order updates to Google, the feed, stuck-checkout recovery and clean-up run in the background. WordPress's built-in cron only runs when someone visits the site. See [section 11](#server-cron). |
| Google Merchant Center account | Your products and the Google UCP integration live there. |
| Google Pay & Wallet Console account | Needed for the Google Pay merchant ID in Production. |

---

## 2. Quick setup

These are the minimum steps to get Google checkout working. Each tab is explained in full in [section 3](#3-dashboard-tabs-field-by-field).

### Staging (Sandbox / TEST)

1. **WooCommerce > Settings > Payments > Stripe:** connect Stripe in **test mode** with test keys (`pk_test_...`, `sk_test_...`).
2. **wp-config.php:** add `define( 'CUCP_ENCRYPTION_KEY', '<at-least-32-random-characters>' );` before you create any keys ([section 12](#12-warnings)).
3. **Setup tab:** set **Environment** to **Sandbox**, **Merchant Center account ID** to your Merchant Center ID, and **Ship to countries** to **United States**. Select **Save Changes**.
4. **Setup tab**, below the form: select **Generate API key**, copy the key (it's shown once), and give it to Google in Merchant Center. If Google asks for OAuth instead, select **Create OAuth client** and copy the client secret ([section 7](#7-authentication)).
5. **Setup tab**, at the bottom: paste the API key Google gave you for order updates into **Google webhook API key** and select **Save webhook API key**.
6. **Products & feed tab:** set **ID format** (and, under **Advanced**, **ID source** if your feed plugin keeps the id in a product field) so the **Google item id** column in the preview matches the item ids in your Merchant Center product feed. Tick **Feed**. Select **Save Changes**.
7. **Products & feed tab**, below the preview: add the **Fetch URL** to Merchant Center as a supplemental data source ([section 6](#6-supplementary-feed)).
8. **Overview tab:** work through any **Fail** rows, and tick the **Merchant Center setup** checklist once each item is done in Merchant Center.
9. Test a checkout with a Stripe test card token. **Never** use a real card on staging.

### Production

Follow [docs/production-checklist.md](production-checklist.md) step by step. In short:

1. The plugin folder is `wp-content/plugins/wordpress-google-ucp`.
2. `CUCP_ENCRYPTION_KEY` is in `wp-config.php` (then re-create the keys, as the checklist explains).
3. The Stripe owner enters the **live** keys in the Stripe Gateway (test mode still on for now).
4. **Setup tab:** **Google Pay merchant ID** is set.
5. **Setup tab:** **Ship to countries** is United States.
6. WP Rocket (if installed), the server cron and the firewall (for example Wordfence) are set up.
7. At a quiet time: switch Stripe to **live** mode, then **Setup tab > Environment > Production**, and **Save Changes**.
8. Check the **Overview** tab and the live profile.

---

## 3. Dashboard tabs, field by field

The tabs, in the order they appear: **Overview · Setup · Products & feed · Orders & logs · Tools**.

Each settings tab shows the settings most stores need. The others are in a collapsed **Advanced** section at the bottom of the same form: select **Advanced** to open it. Their defaults suit most stores.

| Tab | Shown | Under **Advanced** | Also on the tab |
|---|---|---|---|
| **Setup** | Environment, Merchant Center account ID, Google Pay merchant ID, Ship to countries, Privacy policy URL, Terms of service URL. Stripe status (read-only). | UCP version, Profile cache, Platform version check, Trusted platform hosts, Require Idempotency-Key; Fulfillment, Discounts, Order webhooks and the capabilities table; Session lifetime, Complete lock timeout; Access token lifetime, Request signature verification. | API key, OAuth client and Google webhook API key, each with its own button. |
| **Products & feed** | ID format, Feed. The **Google rules active** line, if rules from an earlier version are stored. | ID source, Custom meta key, Excluded product types, Excluded categories; Format, variant_option, item_group_id / item_group_title, cart_eligibility, Prices, Rebuild every. | ID preview, Fetch URL, **Generate feed now**; **New feed URL** under its own **Advanced**. |
| **Orders & logs** | Tracking URL per carrier. Order webhook endpoint (read-only). | Order webhook URL, Retry for, Events; Debug logging, Data retention. | Order webhook deliveries log, Recent checkout sessions. |

The Overview and Tools tabs have no settings form: see [section 4](#4-overview-tab-health-and-pre-flight-checks) and [section 5](#5-diagnostics-and-tools). The signing key and its **Rotate signing key** button are on the Tools tab.

Links and bookmarks to the tabs of earlier versions still work: `&tab=general`, `capabilities`, `checkout`, `payments` and `security` open **Setup**; `feed` opens **Products & feed**; `webhooks` and `logs` open **Orders & logs**.

The staging build shows the same tabs plus a few staging-only items, and a **Preview production view** toggle: see [section 3.4](#34-staging-build-and-the-production-preview).

### How saving works (applies to every tab)

- Each settings tab has one form with one **Save Changes** button at the bottom. It saves every setting on that tab, including the ones under **Advanced**, even while that section is closed. Settings on other tabs are not touched.
- A tab's settings are stored in several WordPress options (see [section 13](#13-settings-reference)). Each is checked with its own rules, exactly as before.
- Some tabs also have separate buttons for one-off actions (keys, feed URL). Those act straight away and don't need **Save Changes**. Unsaved changes in the tab's form are **not** saved when you use them, so save the form first.
- After you save, a message appears at the top of the page. Read it: when the plugin refuses a value, it keeps the previous value and explains why there.
- **Numbers** outside the allowed range are silently moved to the nearest limit. An empty number field keeps its current value.
- A list choice that isn't one of the options keeps the current value.
- Each field has a short help text and, for most, a **Reference** link to Google's or the UCP documentation.

### 3.1 Setup

From top to bottom:

1. **Store and environment:** Environment, Merchant Center account ID.
2. **Payments:** read-only status of **Stripe** (connected in TEST or LIVE mode, or not connected) and the start and end of its **Publishable key**, then the Google Pay merchant ID. Stripe itself is set up in **WooCommerce > Settings > Payments > Stripe**.
3. **Checkout:** Ship to countries, Privacy policy URL, Terms of service URL.
4. **Advanced** (collapsed): **Protocol**, **Capabilities** (with a table of what's advertised right now), **Checkout sessions** and **Security**.
5. **Save Changes.**
6. Google's credentials, each with its own button: **API key (X-API-Key)** with the **Encryption key** source, **OAuth 2.0 (Authorization: Bearer)**, and **Google webhook API key**. See [section 7](#7-authentication). The key buttons act straight away and ask you to confirm first. They don't save the form.

#### Environment

- **What it does:** chooses between test (**Sandbox**: Google Pay TEST, Stripe test mode) and live (**Production**: Google Pay PRODUCTION, Stripe live mode). Until you choose, the plugin answers every Google request with an error (HTTP 503) and shows a red "Google UCP is not ready" notice on every admin screen.
- **Default:** none (**— Choose an environment —**).
- **Allowed values:** Sandbox, Production. It must match the Stripe Gateway's mode: Sandbox needs Stripe **test** mode, Production needs Stripe **live** mode. A mismatch is refused: you see an error and the environment is **not changed**. If Stripe's mode is changed later so the two no longer match, Google requests get HTTP 503 until they match again.
- **Recommended:** staging: **Sandbox**. Production: **Production**.
- **Notes:**
  - Saving **Production** warns you if the **Google Pay merchant ID** or the **Merchant Center account ID** is missing. In the staging build it also turns **Sandbox mode** (simulated payments) off.
  - If the site isn't on HTTPS, saving shows an error: Google requests are refused except on `localhost`.
  - Change it only together with the Stripe mode, at a quiet time. See [section 10](#10-going-to-production).

#### Merchant Center account ID

- **What it does:** your Google Merchant Center account (partner) ID. The plugin uses it to build the address it sends order updates to.
- **Default:** empty.
- **Allowed values:** text (the numeric ID, for example `123456789`).
- **Recommended:** staging and production: your Merchant Center account ID.
- **Notes:** without it, order updates are queued and retried but **not sent**. Saving Production without it shows a warning.

#### Google Pay merchant ID

- **What it does:** your merchant ID from the Google Pay & Wallet Console. It's published in the Google Pay part of your store profile.
- **Default:** empty.
- **Allowed values:** text.
- **Recommended:** staging: optional (ignored in TEST). Production: **required**.
- **Notes:** in Production without it, buyers can't pay. Saving shows a warning, and the Overview shows a **Fail**. [Google Pay: request production access](https://developers.google.com/pay/api/web/guides/test-and-deploy/request-prod-access)

#### Ship to countries

- **What it does:** the destination countries Google checkout accepts. Addresses in other countries get `address_undeliverable`.
- **Default:** none selected, which means the countries WooCommerce ships to (WooCommerce > Settings > General).
- **Allowed values:** any countries WooCommerce knows. Ctrl-click (Cmd-click on a Mac) to select several.
- **Recommended:** staging and production: **United States** only.
- **Notes:** Google UCP checkout serves buyers in the United States. This setting limits Google checkout only; your website keeps its own countries. The Overview pre-flight row **Ship-to countries** checks it.

#### Privacy policy URL

- **What it does:** a link Google shows the buyer on every checkout.
- **Default:** your WordPress privacy page, set when the plugin is first activated. If empty, the WordPress privacy page is used.
- **Allowed values:** a URL.
- **Recommended:** staging and production: your store's privacy policy page.

#### Terms of service URL

- **What it does:** a terms link Google shows the buyer on every checkout.
- **Default:** empty, which means the WooCommerce terms page (WooCommerce > Settings > Advanced).
- **Allowed values:** a URL.
- **Recommended:** staging and production: your terms page.

#### UCP version

*Under **Advanced**.*

- **What it does:** shows the protocol version the plugin implements (`2026-04-08`). It's published in the profile.
- **Default:** `2026-04-08`.
- **Allowed values:** read-only. It changes with plugin updates, not here.
- **Recommended:** leave as is.

#### Profile cache (seconds)

*Under **Advanced**.*

- **What it does:** how long Google may keep a copy of your store profile (`/.well-known/ucp`) before reading it again. Changes to capabilities or keys reach Google after at most this time.
- **Default:** 3600 (one hour).
- **Allowed values:** 60 to 86400 (one day). UCP requires at least 60.
- **Recommended:** staging: 60 to 3600 (lower while you're changing settings). Production: 3600.
- **Notes:** a lower value means more profile requests; a higher one means slower updates after a key rotation.

#### Platform version check

*Under **Advanced**.*

- **What it does:** when Google sends a `UCP-Agent` header, it names Google's own profile. The plugin can fetch that profile and check that Google uses a UCP version this store supports. If not, the request is refused (`version_unsupported`).
- **Default:** **Check the platform profile when the UCP-Agent header is sent (recommended)**.
- **Allowed values:**
  - **Check ... when the UCP-Agent header is sent:** checks only when the header is present.
  - **Require the UCP-Agent header on every request:** refuses requests without it.
  - **Off:** never fetches platform profiles.
- **Recommended:** staging and production: the default.
- **Notes:** Google doesn't document the exact `UCP-Agent` value it sends, so **Require** may block Google. Test it in Sandbox first. Profiles are fetched over HTTPS only in Production, and only from the **Trusted platform hosts**.

#### Trusted platform hosts

*Under **Advanced**.*

- **What it does:** the only web addresses the plugin will fetch platform profiles (and their signing keys) from. A profile on another host is refused (`invalid_profile_url`). Private or local network addresses are always refused.
- **Default:** `ucp.goog, *.ucp.goog, google.com, *.google.com, *.googleapis.com`.
- **Allowed values:** host names separated by commas. `*.example.com` allows any subdomain of example.com.
- **Recommended:** staging and production: the default.
- **Notes:** the help text asks you to confirm Google's profile host before launch. **TODO: confirm** with Google which host its UCP profile is served from.

#### Require Idempotency-Key

*Under **Advanced**.*

- **What it does:** Google sends an `Idempotency-Key` header so that a request repeated after a network error isn't processed twice. When this is on, create, update, complete and cancel requests without the header are refused (HTTP 400).
- **Default:** off.
- **Allowed values:** on / off.
- **Recommended:** staging: off at first, then on once the logs show Google always sends it. Production: on once confirmed on staging.
- **Notes:** requests without the header are always written to the log, even while this is off.

#### Fulfillment

*Under **Advanced**.*

- **What it does:** advertises shipping and delivery options, calculated by WooCommerce.
- **Default:** on.
- **Allowed values:** on / off.
- **Recommended:** staging and production: on (unless you only sell virtual or downloadable products).
- **Notes:** when off, no shipping address can be collected, so every product that needs shipping becomes ineligible (at checkout and in the feed). Saving the Setup tab rebuilds the feed.

#### Discounts

*Under **Advanced**.*

- **What it does:** lets Google send promo codes, checked as WooCommerce coupons.
- **Default:** on.
- **Allowed values:** on / off.
- **Recommended:** staging and production: on, if you use coupons.
- **Notes:** when off, promo codes from Google are ignored. [Google: promo codes](https://developers.google.com/merchant/ucp/guides/overview/promo-codes)

#### Order webhooks

*Under **Advanced**.*

- **What it does:** sends order updates (created, shipped, delivered, and the optional events on the Orders & logs tab) to Google.
- **Default:** on.
- **Allowed values:**
  - **Production build:** locked on. It shows as a status (**On**), not a switch. If it was turned off (for example on staging), saving the Setup tab turns it back on.
  - **Staging build:** on / off.
- **Recommended:** staging and production: **on**.
- **Notes:** Google requires order updates after checkout. Turn it off only for testing on staging: saving it off shows a warning, and the Overview tab shows a **Fail** in Production. [Google: order lifecycle](https://developers.google.com/merchant/ucp/guides/overview/order-lifecycle)

#### Session lifetime (hours)

*Under **Advanced**.*

- **What it does:** how long an unfinished Google checkout stays open before it expires.
- **Default:** 24.
- **Allowed values:** 1 to 72.
- **Recommended:** staging and production: 24.

#### Complete lock timeout (seconds)

*Under **Advanced**.*

- **What it does:** while a payment is running, the checkout is locked so it can't be charged twice. If the request crashes or Stripe's answer is unknown (for example a timeout), the plugin checks with Stripe after this time: paid checkouts are completed, unpaid ones are released so the buyer can try again.
- **Default:** 180.
- **Allowed values:** 180 to 3600. The minimum is 180 because Stripe can take up to 70 seconds to answer, plus its search delay.
- **Recommended:** staging and production: 180.
- **Notes:** stuck checkouts are also listed on the Tools tab ([section 5](#5-diagnostics-and-tools)).

#### Access token lifetime (seconds)

*Under **Advanced**.*

- **What it does:** how long an OAuth access token issued to Google stays valid. Google asks for a new one when it expires.
- **Default:** 3600.
- **Allowed values:** 300 to 86400.
- **Recommended:** staging and production: 3600.
- **Notes:** only matters if you use OAuth.

#### Request signature verification

*Under **Advanced**.*

- **What it does:** Google can sign its requests. This decides whether the plugin checks those signatures. It's checked **in addition to** the API key or OAuth token: a request must pass both.
- **Default:** **Off**.
- **Allowed values:**
  - **Off (default):** signatures are not checked.
  - **Verify when present:** an invalid signature is refused, an unsigned request is allowed.
  - **Required:** unsigned requests are refused too.
- **Recommended:** staging: try **Verify when present** and check the **Request signature verification** row on the Overview tab. Production: **Off** or **Verify when present** until Google confirms it signs every request. Choose **Required** only after that. **TODO: confirm** with Google whether it signs all UCP requests.
- **Notes:** the keys come from Google's platform profile (named in the `UCP-Agent` header), fetched only from the **Trusted platform hosts** on the Setup tab (Advanced). [UCP: signatures](https://ucp.dev/2026-04-08/specification/signatures/)

#### Google webhook API key (separate form)

- **What it does:** the API key Google gives you during onboarding for sending order updates. It's sent with every update.
- **Default:** not set.
- **How to set it:** paste it into the password field and select **Save webhook API key**. It's stored encrypted and never shown again; the Setup tab only shows its last four characters. Saving the field empty removes the key.
- **Recommended:** staging and production: set it. Without it, updates are queued but **not sent**.
- **Notes:** if `CUCP_WEBHOOK_API_KEY` is defined in `wp-config.php`, the form is replaced by "Defined in wp-config.php". **TODO: confirm** with Google whether the staging and production integrations use different webhook API keys.

### 3.2 Products & feed

Which id Google uses for each product, which products can't be bought through Google checkout, and the supplementary feed. From top to bottom:

1. **Product IDs and eligibility:** ID format, and the **Google rules active** line if rules are stored.
2. **Merchant Center feed:** Feed.
3. **Advanced** (collapsed): ID source, Custom meta key, Excluded product types, Excluded categories, and the feed contents.
4. **Save Changes.**
5. A **Preview** table of your 8 newest products with their **Google item id** and whether they're **Eligible** (with the reason if not). Compare those ids with your Merchant Center feed.
6. The feed: how to add it to Merchant Center, the **Fetch URL (secret)**, when it was last built, **Generate feed now**, and, under its own **Advanced**, **New feed URL** ([section 6](#6-supplementary-feed)).

Saving this tab reschedules and rebuilds the supplementary feed (in the background), so the feed always uses the same ids.

#### ID format

- **What it does:** the template for item ids. Placeholders: `{id}` (product or variation ID), `{parent_id}`, `{sku}`, `{parent_sku}`. Examples: `{id}`, `{sku}`, `woocommerce_gpf_{id}`, `gla_{id}`, `{parent_id}_{id}`.
- **Default:** `{id}`.
- **Allowed values:** must contain `{id}` or `{sku}`. Otherwise you see an error and the previous format is kept. Empty means `{id}`.
- **Recommended:** the format your main feed plugin uses. For example, Google Listings & Ads uses `gla_{id}`, and WooCommerce Google Product Feed uses `woocommerce_gpf_{id}`. Check the preview against Merchant Center. **TODO: confirm** each feed plugin's id format on the actual store.

#### Keeping products out of Google checkout

Google doesn't allow some kinds of products in UCP checkout (for example used, refurbished, final-sale, pre-order, age-restricted, personalized, freight, service, rental and subscription products). [Google: Merchant Center setup](https://developers.google.com/merchant/ucp/guides/overview/merchant-center)

- **A whole category:** add it to **Excluded categories** (under **Advanced** on this tab).
- **A whole product type:** **Excluded product types** (under **Advanced**).
- **A single product:** tick **Exclude from Google UCP checkout** (**Product data > General > Google UCP**) on its edit screen. It applies to all of its variations.

Excluded products get `item_ineligible` at checkout and `checkout_eligibility` false in the feed.

#### Google rules active

Earlier versions had an **Ineligible categories (Google)** setting here: a list of Google's kinds of restricted products, each with the categories and tags that hold them. It's no longer shown. Rules saved with it still apply in checkout and the feed, and saving this tab keeps them. While any are stored, the tab shows them on one line, for example **Google rules active: Used: Clearance (category), Second-hand (tag)**. To exclude more categories, use **Excluded categories**.

Earlier versions could also mark a single product with a Google ineligible category on its edit screen. That list is no longer shown either. A product with stored categories stays ineligible in checkout and the feed. Its edit screen shows them on one line, **Marked ineligible: <reasons>**, and saving the product keeps them.

#### Feed

- **What it does:** turns on the supplementary feed, which marks each product and variation as eligible or not for Google checkout.
- **Default:** off.
- **Allowed values:** on / off.
- **Recommended:** staging and production: **on**. Without it, no product is eligible for Google checkout.

#### ID source

*Under **Advanced**.*

- **What it does:** where the plugin gets the **Merchant Center item id** of each product. Google sends that id when a buyer checks out, so it must be exactly the id your main Merchant Center feed uses for the product or variation.
- **Default:** **ID format (template)**.
- **Allowed values:** **ID format (template)**, **Custom product meta key**.
- **Recommended:** whichever matches your main product feed. Most stores use **ID format**.

#### Custom meta key

*Under **Advanced**.*

- **What it does:** only for **Custom product meta key**: the name of the product field (meta key) that holds the Merchant Center id, for example `_gmc_offer_id`.
- **Default:** empty.
- **Allowed values:** a meta key (lowercase letters, numbers, `_` and `-`).
- **Recommended:** only if your feed plugin stores the id in a product field.
- **Notes:** if **Custom product meta key** is chosen but this is empty, you see a warning and the **ID format** is used.

#### Excluded product types

*Under **Advanced**.*

- **What it does:** products of these types can't be bought through Google checkout (`item_ineligible`) and are marked ineligible in the feed.
- **Default:** grouped, external, subscription, variable subscription, booking, accommodation booking.
- **Allowed values:** any product type WooCommerce knows, plus subscription, booking, bundle and composite types. Only checked boxes are saved.
- **Recommended:** staging and production: the default, plus any type that needs extra steps at checkout.
- **Notes:** variable parent products and "any attribute" variations (for example "Any colour") are never eligible: Google always sends a specific variation.

#### Excluded categories

*Under **Advanced**.*

- **What it does:** products in these categories get `item_ineligible` at checkout and are marked ineligible in the feed. This is the place to exclude a whole category, including the kinds of products Google doesn't allow.
- **Default:** none.
- **Allowed values:** your product categories. Ctrl-click (Cmd-click on a Mac) to select several.
- **Recommended:** the categories that hold products Google doesn't allow, plus any others as your business needs.

#### Format

*Under **Advanced**.*

- **What it does:** the feed's file format.
- **Default:** TSV.
- **Allowed values:** TSV, XML.
- **Recommended:** TSV (either works in Merchant Center).

#### variant_option

*Under **Advanced**.*

- **What it does:** adds the variation's options (for example `Size:Large`) to each variation's row.
- **Default:** on.
- **Allowed values:** on / off.
- **Recommended:** on, especially if your main feed sends `item_group_id`. [Google: variant_option](https://support.google.com/merchants/answer/17251586)

#### item_group_id / item_group_title

*Under **Advanced**.*

- **What it does:** adds the parent product's id (in the **ID format**) and name to each variation's row.
- **Default:** on.
- **Allowed values:** on / off.
- **Recommended:** on, unless your main feed uses a different group id.
- **Notes:** values here **override** your main feed. If your main feed uses another group id, a developer can change it (filter `cucp_feed_item_group_id`), or switch this off. [Google: item_group_title](https://support.google.com/merchants/answer/17085146)

#### cart_eligibility

*Under **Advanced**.*

- **What it does:** whether Google may transfer a cart to your website (cart transfer, a different feature from native checkout).
- **Default:** **true for every item (Google's default)**.
- **Allowed values:** true for every item; same as checkout_eligibility; false for every item (opt out of cart transfer).
- **Recommended:** staging and production: the default, unless you want to opt out of cart transfer.
- **Notes:** it's on every row because Google replaces the whole `native_commerce` group on each upload: a value set only in your main feed would otherwise be erased.

#### Prices

*Under **Advanced**.*

- **What it does:** adds `price`, `sale_price` and `availability` to each row. These **override** your main feed.
- **Default:** off.
- **Allowed values:** on / off.
- **Recommended:** off if your main feed already sends fresh prices (most stores). Turn it on only if your main feed's prices are often out of date.

#### Rebuild every (hours)

*Under **Advanced**.*

- **What it does:** how often the feed file is rebuilt.
- **Default:** 24.
- **Allowed values:** 1 to 168 (one week).
- **Recommended:** 24, or fewer hours if stock changes often.
- **Notes:** Merchant Center fetches once a day by default. Set its fetch time to shortly after a rebuild.

### 3.3 Orders & logs

Order updates sent to Google, and the logs. From top to bottom:

1. **Order webhooks:** the **Endpoint** the updates go to (read-only; "Not configured" while the Merchant Center account ID is missing), then Tracking URL per carrier.
2. **Advanced** (collapsed): Order webhook URL, Retry for, Events, Debug logging, Data retention.
3. **Save Changes.**
4. The **Order webhook deliveries** log and **Recent checkout sessions** ([section 5](#5-diagnostics-and-tools)).

See [section 8](#8-orders) for which order changes send which update. The Google webhook API key is on the Setup tab.

#### Tracking URL per carrier

- **What it does:** Google requires a tracking number **and** tracking link on every "shipped" update. When an order has a tracking number but no link, the plugin builds the link from this list. One carrier per line: `Carrier | https://...{tracking_number}...`.
- **Default:** lines for UPS, USPS, FedEx and DHL.
- **Allowed values:** each line needs a carrier name, `|`, and an HTTPS URL containing `{tracking_number}`. Other lines are dropped when you save, with an error saying how many.
- **Recommended:** staging and production: the default, plus any other carriers you use.
- **Notes:** a link from the WooCommerce Shipment Tracking plugin (a custom link, or the link it builds) is used first. Carrier names are matched to the Shipment Tracking provider name, ignoring capitals, spaces and dashes.

#### Order webhook URL

*Under **Advanced**.*

- **What it does:** where order updates are sent.
- **Default:** empty, which means Google's endpoint: `https://shoppingdataintegration.googleapis.com/v1/webhooks/partners/{partner_id}/events/order`.
- **Allowed values:** an HTTPS URL. `{partner_id}` is replaced with the Merchant Center account ID. A non-HTTPS URL is refused with an error and Google's endpoint is used.
- **Recommended:** staging and production: leave empty.
- **Notes:** change it only if Google gives you another address. [Google: order lifecycle (implementation)](https://developers.google.com/merchant/ucp/implementation/2026-04-08/order-lifecycle)

#### Retry for (hours)

*Under **Advanced**.*

- **What it does:** how long an update that couldn't be delivered keeps being retried. Retries happen after timeouts, HTTP 408, 429 and 5xx answers, and while the partner ID or the webhook API key is missing. The wait between tries doubles from 30 seconds up to one hour. Other 4xx answers are not retried. Updates for one order are always sent in order.
- **Default:** 24.
- **Allowed values:** 1 to 72.
- **Recommended:** staging and production: 24.
- **Notes:** failures show on the Overview tab and in the log on this tab.

#### Events

*Under **Advanced**.*

- **What it does:** which optional order updates are sent. **Order created**, **Shipped** and **Delivered** are required by Google and always sent (their boxes are ticked and can't be changed) while **Order webhooks** is on (Setup tab, Advanced).
- **Default:** Canceled, Refund, Return and Dispute all ticked.
- **Allowed values:** any of Canceled, Refund, Return, Dispute.
- **Recommended:** staging and production: all four (Google recommends them).

#### Debug logging

*Under **Advanced**.*

- **What it does:** writes detailed entries to the WooCommerce log (source `coalition-google-ucp`). View them under **WooCommerce > Status > Logs**.
- **Default:** off in the production build; on in the staging build. The default only applies to a new install: a site that already saved this setting keeps its value.
- **Allowed values:** on / off.
- **Recommended:** staging: on. Production: off; turn it on only while you investigate a problem, then off again.
- **Notes:** entries never contain names, emails, phone numbers, addresses, payment tokens or keys: they're masked before writing. In the production build, the Overview's health checks show a **Debug logging** row: **Notice** while it's on.

#### Data retention (days)

*Under **Advanced**.*

- **What it does:** order update logs and expired checkouts older than this are deleted every day. Orders are not affected.
- **Default:** 30.
- **Allowed values:** 1 to 365.
- **Recommended:** staging and production: 30.
- **Notes:** the WooCommerce log files follow WooCommerce's own retention (**WooCommerce > Status > Logs > Settings**).

---

### 3.4 Staging build and the production preview

The staging build is the plugin with its `staging/` folder. It shows the same tabs as production, plus these staging-only items:

- **Sandbox mode** (Setup > Payments, described below) and a **Simulated payments: Active / Not active** row in the Stripe status.
- **Order webhooks** as an on/off switch (Setup > Advanced > Capabilities). Production keeps it locked on.
- A **Sandbox mode** row in the health checks, and "Fix before switching to Production." in front of each open pre-flight item while the environment isn't Production.
- A sentence about simulated payments in the **Environment** help text.
- **Debug logging** on by default.

Above the tabs, the staging build shows **Preview production view**. It shows the dashboard as the production build shows it: the staging-only items above are hidden, and **Order webhooks** shows as a status. It's **view only**:

- It changes no setting and not the Environment. It isn't remembered either: it's part of the page address, and the tab links keep it until you select **Back to the staging view**.
- Saving a tab while you preview keeps the hidden items exactly as they are, including Sandbox mode and Order webhooks.
- The "sandbox mode is ON" (or "simulated payments are blocked") notice is hidden on the plugin page while you preview, as on the production build. Sandbox mode itself stays as it is, and the notice still shows on other admin screens.

#### Sandbox mode

- **What it does:** **Staging build only. TEST ONLY.** When on and the Stripe Gateway is **not** available, completing a checkout skips the charge and marks the order as paid without taking money. When Stripe is available, it is always used.
- **Default:** off.
- **Allowed values:** on only in the **Sandbox** environment with Stripe in test mode. Otherwise saving turns it back off and shows an error.
- **Recommended:** staging: off (use Stripe test mode). Production: the production build has no Sandbox mode, and a stored value is ignored.
- **Notes:** while on, a yellow "sandbox mode is ON" notice shows on every admin screen. Simulated orders get the note "SIMULATED PAYMENT: no card was charged" and are never sent to Google.

---

## 4. Overview tab: health and pre-flight checks

The Overview tab is the first thing to check. From top to bottom:

1. A short description, with a link to Google's UCP overview.
2. **Open /.well-known/ucp:** opens your public store profile in a new tab.
3. **Alerts** (only when there's a problem; see below).
4. **Production pre-flight:** the setup to finish before going live.
5. **Merchant Center setup (manual checks):** a checklist you tick yourself.
6. **Health checks:** the plugin's own status.

Each check shows **Pass** (green), **Notice** (yellow) or **Fail** (red).

### Alerts

| Alert | What it means | What to do |
|---|---|---|
| **Order webhooks to Google are failing.** | Some order updates failed in the last 7 days, or are being retried. | Open **Orders & logs**, look at the HTTP status and error, fix the cause (usually the webhook API key or the Merchant Center ID), then use **Retry Now**. |
| **A buyer may have been charged with no paid order.** | A Stripe payment succeeded after its checkout had been released, so the order wasn't marked paid. | If the buyer tries again, the plugin links that payment instead of charging twice. If they don't, refund it in Stripe, then on the order use the action **Google UCP: payment after release handled ... hide the alert**. |
| **A buyer was charged and has no order.** | A payment went through but its order was deleted and couldn't be re-created safely. The checkout stays locked. | Re-create the order and link the payment, or refund it in Stripe. Then release the checkout on the **Tools** tab. |
| **Shipped orders were sent to Google without tracking.** | Google requires a tracking number and link on "shipped" updates. | Add tracking (WooCommerce Shipment Tracking) or a carrier template (Orders & logs tab), then use the order action **Google UCP: send "shipped" again with tracking**. |

### Production pre-flight

In **Production**, a **Fail** means Google checkout doesn't work, and a **Notice** means it works but less reliably or less safely. In **Sandbox**, every open item is a **Notice**; the staging build marks it "Fix before switching to Production". Step-by-step instructions are in [docs/production-checklist.md](production-checklist.md).

| Check | A warning or fail means | How to fix |
|---|---|---|
| **Environment and Stripe mode** | No environment is chosen, or it doesn't match Stripe's mode (Google requests get HTTP 503). In Sandbox it's a Notice saying nobody is charged. | Set Stripe's mode in WooCommerce > Settings > Payments > Stripe (test for Sandbox, live for Production), then choose the matching environment on the Setup tab. |
| **Google Pay merchant ID** | Missing. Fail in Production. | Setup tab: enter the merchant ID from the Google Pay & Wallet Console. |
| **Encryption key (CUCP_ENCRYPTION_KEY)** | Secrets are encrypted with a key derived from the WordPress salts. Changing the salts would break the API key, OAuth, signing key and open checkouts. | Add `CUCP_ENCRYPTION_KEY` to `wp-config.php`, then re-create the keys. See [section 12](#12-warnings). |
| **WP Rocket cache exclusions** | WP Rocket is active and may cache Google's requests (an old profile, or another buyer's checkout). Fail in Production. | WP Rocket > Settings > Advanced Rules > Never Cache URL(s): add `/.well-known/ucp` and `/wp-json/ucp/(.*)`, save, clear the cache. |
| **Server cron** | Only WP-Cron runs background jobs, or `DISABLE_WP_CRON` is set but scheduled events are more than 15 minutes late. | Ask the host for a server cron every minute, then add `define( 'DISABLE_WP_CRON', true );`. See [section 11](#server-cron). |
| **Ship-to countries** | Google checkout accepts countries other than the US. | Setup tab > Ship to countries: United States. |
| **Plugin folder name** | The plugin isn't in `wordpress-google-ucp`, so uploading a release ZIP installs a second copy. | Deactivate, rename the folder by SFTP or file manager, activate again. **Never delete the plugin** to do this. |

### Merchant Center setup (manual checks)

These are set in Merchant Center, which the plugin can't read. Check each one there, tick it, and select **Save checklist**. The plugin records who confirmed each item and when.

| Item | Where to check |
|---|---|
| Return policy set in Merchant Center | Return cost, window and policy link. Required: Google shows it at checkout. [Help](https://support.google.com/merchants/answer/14011730) |
| Customer support set in Merchant Center | At least one contact method. Required: it becomes the "Contact merchant" link. [Help](https://support.google.com/merchants/answer/13661344) |
| Account in good standing, products approved for free listings | Merchant Center > Products. |
| Standard and Performance and insights roles | Your Merchant Center user has both (Settings > Access and services). |
| Supplementary feed added in Merchant Center | The feed URL from the Products & feed tab ([section 6](#6-supplementary-feed)). |
| UCP Program Addendum agreed | Merchant Center: Settings > UCP integration. |

### Health checks

| Check | A Notice or Fail means | How to fix |
|---|---|---|
| **Environment** | Not chosen, or doesn't match Stripe's mode. Google requests get HTTP 503. | As in the pre-flight row above. |
| **SSL / HTTPS** | Notice: HTTP on localhost (local testing only). Fail: the site isn't on HTTPS, so Google requests are refused. | Install an SSL certificate and set the WordPress and Site Address to `https://`. |
| **WooCommerce HPOS** | High-Performance Order Storage isn't on. A Notice only: the plugin works either way. | Optional: WooCommerce > Settings > Advanced > Features. |
| **Signing key (ES256)** | No usable signing key (usually missing OpenSSL support). | Open the Tools tab (it creates one); if that fails, ask the host about OpenSSL. |
| **Secrets encryption key** | The encryption key or WordPress salts changed, so stored secrets can't be read. | Generate a new API key (and OAuth secret, if used) on the Setup tab and update Merchant Center. |
| **API key (CUCP_API_KEY)** | Shown only when `CUCP_API_KEY` in `wp-config.php` is shorter than 32 characters. It's refused. | Set a key of at least 32 characters. |
| **Action Scheduler** | WooCommerce's background job runner is missing. | Make sure WooCommerce is active and up to date. |
| **WooCommerce Stripe Gateway** | Not active or not connected. Fail in Production. | Install, activate and connect the Stripe Gateway. |
| **Google Pay tokenization** | No Stripe publishable key, so Google Pay can't create a payment token for this store. Fail in Production. | Connect Stripe (the publishable key comes from there). |
| **Google Pay merchant ID** | As in the pre-flight row above. | Setup tab. |
| **Order webhooks** (first row) | The Merchant Center account ID or the Google webhook API key is missing; updates are kept and retried, not sent. Fail in Production. | Setup tab. |
| **Order webhook delivery** | Updates failed in the last 7 days (Fail) or are being retried (Notice). | Orders & logs tab, then **Retry Now**. |
| **Supplementary feed** | Off, or on but not built within twice the rebuild interval. | Turn it on (Products & feed tab). If it's on, check **WooCommerce > Status > Scheduled Actions** (group `cucp`) and the server cron. |
| **Stuck /complete sessions** | Checkouts are locked mid-payment (Notice), or some wait for your decision (Fail). | Tools tab ([section 5](#5-diagnostics-and-tools)). |
| **Sandbox mode** (staging build only) | Notice: simulated payments are on. Fail: it's on but blocked (wrong environment or Stripe mode). | Setup tab: turn Sandbox mode off. |
| **Merchant Center setup** | Some manual checks aren't ticked yet. | The checklist above. |
| **Errors from other plugins** | Another plugin or the theme threw errors during Google's requests in the last 7 days. The request answered an error instead of crashing, and payments were checked with Stripe. The row names the plugin, file and error. | Ask that plugin's developer, or check its settings. See [section 11](#errors-from-other-plugins). |
| **Request signature verification** | Shows the mode and the last result. Fail: the last signed request was rejected, or an unsigned request arrived in **Required** mode. Notice: unsigned requests are arriving in **Verify when present** mode. | See [section 7](#signature-verification). |
| **Order webhooks** (second row) | Order webhooks are off (Setup tab, Advanced). Fail in Production. | Setup tab: in the production build, save the tab (it turns them back on); in the staging build, tick **Order webhooks** under Advanced. |
| **Debug logging** (production build only) | Notice: debug logging is on. | Orders & logs tab, Advanced: turn **Debug logging** off unless you're investigating a problem. |

---

## 5. Diagnostics and tools

| Where | Button or action | What it does | Safe on a live store? |
|---|---|---|---|
| Overview | **Open /.well-known/ucp** | Opens your public profile. | Yes (read-only). |
| Overview | **Save checklist** | Saves the Merchant Center checklist ticks. | Yes. |
| Orders & logs | **Search Webhook Logs** / **Clear Filter** | Finds order updates by event ID, idempotency key or order number (up to 50 results; 20 newest without a search). | Yes (read-only). |
| Orders & logs | **Retry Now** (each log row) | Queues that update to be sent again straight away, continuing its attempt count. Already-delivered updates are not sent again. | Yes. Use it after fixing the cause of a failure. |
| Orders & logs | **View JSON** (Recent checkout sessions) | Shows the 10 newest checkouts and their data. Names, emails, phones and addresses are masked. | Yes (read-only). |
| Tools | **Release stuck session** | For a checkout locked mid-payment, checks with Stripe now. A confirmed payment completes it; confirmed "no payment" releases it so the buyer can try again; an unconfirmed result leaves it locked and changes nothing. It asks you to confirm first. | Yes, because it checks with Stripe first. Only use it once the payment request is no longer running. |
| Tools | **Payment handled in Stripe, release** | Shown only for checkouts waiting for you (a partly refunded, disputed, mismatched or failed payment). Marks that payment as handled so it no longer blocks the checkout, then releases it as above. | Only **after** you've settled the payment in Stripe (refunded it or answered the dispute). |
| Tools | **Flush rewrite rules** | Rebuilds WordPress's URL rules. Fixes `/.well-known/ucp` returning 404. | Yes. |
| Tools | **Run data retention cleanup now** | Deletes order update logs and expired checkouts older than the retention period (Orders & logs tab, Advanced), expired idempotency keys and expired OAuth tokens, and reports how many. Pending updates and checkouts mid-payment are kept. Orders are never touched. Also runs daily. | Yes, but deleted logs can't be recovered. |
| Tools | **Live /.well-known/ucp profile** | Shows the profile exactly as Google sees it. | Yes (read-only). |
| Tools | **Rotate signing key** | Creates a new signing key; the previous one stays published for 7 days. Asks you to confirm first. See [section 7](#signing-key-es256). | Yes. |
| Setup | API key and OAuth buttons | See [section 7](#7-authentication). | **No, not casually**: each one stops the current credential working immediately. |
| Products & feed | **Generate feed now** / **New feed URL** (under Advanced) | See [section 6](#6-supplementary-feed). | **Generate**: yes. **New feed URL**: only if you update Merchant Center straight away. |

The "Waiting for you" column on the Tools tab explains why a checkout needs you, for example "A payment for this checkout is disputed."

Locks older than the **Complete lock timeout** are also checked with Stripe automatically, every 5 minutes and on the next checkout attempt.

---

## 6. Supplementary feed

### What it is

Google only offers native checkout for products marked eligible in Merchant Center. Your main product feed (from your feed plugin) doesn't carry that flag, so the plugin builds a **supplementary feed**: one row per sellable product and variation, keyed by the same item id as your main feed, with:

- `native_commerce(checkout_eligibility)`: true when the product can be bought through Google checkout (eligible under the Products & feed tab rules **and** in stock);
- `cart_eligibility`: as set on the Products & feed tab (Advanced);
- optionally `variant_option`, `item_group_id`, `item_group_title`, and `price`, `sale_price` and `availability`.

Variable parent products get no row (Google uses the variations).

### The feed URL

Once **Feed** is on and saved, the Products & feed tab shows the **Fetch URL (secret)**, in the form:

```
https://your-site/?cucp_feed=<secret-token>
```

The token is what protects the feed: treat the URL like a password. Don't paste it into tickets or chat. Below the URL, the tab shows when the feed was last built and how many items are in it and eligible.

The feed is built in the background (Action Scheduler), in batches, into a protected folder under `wp-content/uploads/cucp-feed`. It's rebuilt:

- on the **Rebuild every (hours)** schedule;
- when you save the Products & feed tab, or the Setup tab (Fulfillment changes which products are eligible);
- when you select **Generate feed now**.

### Buttons

- **Generate feed now:** starts a rebuild in the background. Safe at any time.
- **New feed URL** (under **Advanced**, below **Generate feed now**): creates a new secret token and starts a rebuild. **The old URL stops working immediately.** Update the fetch URL in Merchant Center straight away. Use it if the URL has leaked.

### Adding the feed to Merchant Center

From the Products & feed tab's instructions and [Google's Merchant Center guide](https://developers.google.com/merchant/ucp/guides/overview/merchant-center):

1. In Merchant Center, turn on the **Advanced data source management** add-on.
2. Add a **supplemental data source**.
3. Choose **scheduled fetch** and paste the **Fetch URL**.
4. Link it to your main product data source, with the same feed label and language.
5. Set the fetch time to shortly after the plugin's rebuild.
6. Back on the **Overview** tab, tick **Supplementary feed added in Merchant Center**.

**TODO: confirm** the exact Merchant Center menu names against the current Merchant Center interface.

### Prices option

Turn **Prices** on only if your main feed doesn't send fresh prices. When on, the values in this feed override your main feed's price, sale price and availability.

---

## 7. Authentication

Every request from Google must prove it's from Google. The plugin accepts either an **API key** or an **OAuth access token**. With neither set up, **all** Google requests are refused. Optionally, it can also check Google's **request signatures**.

[Google: authentication](https://developers.google.com/merchant/ucp/guides/overview/authentication)

**TODO: confirm** with Google which credential its integration uses for this store (API key or OAuth).

### API key

- Google sends it in the `X-API-Key` header.
- **Create:** Setup tab > **Generate API key**. Copy the key: it's shown **once**. Only a hash is stored. Give it to Google in Merchant Center.
- **Rotate:** **Rotate API key**. The old key stops working **immediately**, so enter the new one in Merchant Center straight away.
- **Revoke:** there's no "remove" button for the API key; rotate it and don't share the new key. **TODO: confirm** whether a remove action is wanted.
- **In wp-config.php instead:** `define( 'CUCP_API_KEY', '<your-api-key>' );` (at least 32 characters; shorter keys are refused and all API-key requests fail). The Setup tab then says "Defined in wp-config.php" and hides the button. Change or remove it in `wp-config.php`.
- The status line shows the last four characters and the creation date.

### OAuth client credentials

- Google asks the **Token endpoint** (`https://your-site/wp-json/ucp/v1/oauth/token`) for an access token with a client ID and secret, then sends `Authorization: Bearer <token>` on each request.
- **Create:** **Create OAuth client**. Copy the client secret: it's shown **once**. Give Google the token endpoint, client ID and client secret in Merchant Center.
- **Rotate:** **Rotate client secret**. The old secret **and all issued access tokens** stop working immediately.
- **Revoke:** **Remove OAuth client**. Requests with access tokens stop working. The API key keeps working.
- **Token lifetime:** **Access token lifetime** (Setup tab, Advanced; default 3600 seconds). Expired tokens are deleted by the daily clean-up.
- **In wp-config.php instead:** `CUCP_OAUTH_CLIENT_ID` and `CUCP_OAUTH_CLIENT_SECRET` (the secret at least 32 characters). Both must be set, or they're ignored and an error shows on the tab.
- The API key and OAuth can be used side by side.

### Signature verification

Google can sign each request (HTTP Message Signatures, ES256). The plugin finds Google's public keys in the platform profile named in the request's `UCP-Agent` header, fetched only from the **Trusted platform hosts** (Setup tab, Advanced) and cached for up to 24 hours. If a key is unknown or a check fails, it fetches the profile once more before refusing the request.

| Mode | Unsigned request | Bad signature | Good signature |
|---|---|---|---|
| **Off** (default) | Allowed | Allowed (not checked) | Allowed |
| **Verify when present** | Allowed | Refused | Allowed |
| **Required** | Refused | Refused | Allowed |

The API key or OAuth token is still required in every mode. Try **Verify when present** first and watch the **Request signature verification** row on the Overview tab before choosing **Required**.

### Signing key (ES256)

This is the store's **own** key. It signs the order updates the plugin sends to Google. Its public part is published in your profile; the private part is stored encrypted and never shown.

- **Rotate:** Tools tab > **Rotate signing key** (it asks you to confirm). A new key is created; the previous one stays published for 7 days so Google can still check recent updates. Safe to do at any time.
- If no key can be created, the Tools tab and Overview say so: the server's OpenSSL support needs fixing.

### mTLS (mutual TLS)

The plugin doesn't handle mTLS. If Google requires client certificates, that's set up on the web server (Apache, Nginx) or the load balancer in front of it, not in WordPress. **TODO: confirm** whether Google requires or offers mTLS for UCP, and if so, document the server configuration with the host.

---

## 8. Orders

### Finding Google orders

**WooCommerce > Orders:** use the **Google UCP** option in the origin filter (next to the other filters at the top), then **Filter**. It finds every order placed through Google checkout, including those from older plugin versions.

When WooCommerce's Order Attribution feature is on (WooCommerce > Settings > Advanced > Features), the Orders list's **Origin** column shows **Source: Google UCP**.

### What the plugin adds to an order

- **Order notes:**
  - "Placed via Google UCP (session ...)": on every Google order.
  - "Google UCP payment authorized via stripe. Transaction ID: ...".
  - "SIMULATED PAYMENT: no card was charged": sandbox mode only.
  - Notes when an update is queued, when a payment outcome is unknown ("do not charge or cancel by hand"), and when a payment is recovered or linked.
- **Hidden order data** (names starting with `_cucp_`): the Google checkout session ID, the payment handler, attempt numbers, and flags such as "shipped without tracking". These are kept even if the plugin is deleted, as part of the order history.

The plugin adds no extra boxes (meta boxes) to the order screen.

### Order actions

On a Google order's edit screen, open the **Order actions** list (top right), choose the action, and select the arrow / **Update**.

| Action | Shown when | What it does |
|---|---|---|
| **Google UCP: send "delivered" to Google** | Any Google order (not simulated). | Sends "delivered". If "shipped" wasn't sent yet for a physical order, it's sent first (Google requires shipped before delivered). Sent only once per order. |
| **Google UCP: send "shipped" again with tracking** | The order was reported as shipped without tracking. | Sends "shipped" again with the tracking number and link. If neither can be found yet, adds a note asking you to add tracking first. |
| **Google UCP: payment after release handled (refunded or resolved), hide the alert** | The order has a payment that arrived after its checkout was released. | Hides the Overview alert for this order and adds a note. Use it only after you've refunded or resolved the payment in Stripe. |

### Which order changes send updates to Google

Updates are sent only while **Order webhooks** is on (Setup tab, Advanced; always on in the production build), only for real Google orders (never simulated ones), in the background, signed with the store's signing key.

| What happens in WooCommerce | Update sent | Required by Google? |
|---|---|---|
| Payment confirmed (order becomes Processing) | **Order created** (once) | Yes |
| Order set to **Completed**, order needs shipping | **Shipped**, with tracking from WooCommerce Shipment Tracking or the carrier templates | Yes |
| Order set to **Completed**, nothing to ship (virtual/downloadable) | **Delivered** | Yes |
| Order action **send "delivered"** | **Delivered** (and Shipped first, if needed) | Yes |
| Order set to **Cancelled** (after "order created" was sent) | **Canceled** | Optional (Events setting) |
| A refund is created (full or partial) | **Refund**, with the amount and refunded items | Optional |
| Return or dispute | **Return** / **Dispute**: only through developer hooks (`cucp_order_returned`, `cucp_order_disputed`), not from a WooCommerce screen | Optional |

Physical orders are **not** marked delivered automatically: use the order action, or have a developer connect your carrier's delivery notice to the `cucp_order_delivered` hook. **TODO: confirm** how delivery will be reported for this store.

### Tracking URL template

See **Tracking URL per carrier** on the Orders & logs tab ([section 3.3](#33-orders--logs)). Order of preference for the tracking link:

1. the custom link in WooCommerce Shipment Tracking;
2. the link Shipment Tracking builds for its own carriers;
3. the carrier template from the Orders & logs tab, filled in with the tracking number.

Only the **first** tracking entry on an order is used.

---

## 9. Payments

### The Google Pay handler

The plugin publishes one payment method in your profile: **Google Pay** (handler id `gpay`). Its settings come from the plugin, not from a form:

| Setting | Value |
|---|---|
| Environment | **TEST** in Sandbox, **PRODUCTION** in Production (follows the Environment on the Setup tab). |
| Merchant name | Your WordPress site title. |
| Merchant ID | **Google Pay merchant ID** (Setup tab). Required in PRODUCTION; ignored in TEST. |
| Merchant origin | Your site's domain. |
| Card networks | American Express, Discover, JCB, Mastercard, Visa. |
| Card authentication | `PAN_ONLY` (cards saved in the Google account), as Google's UCP handler requires. |
| Billing address | Required, full format, with phone number. A checkout completed without street, city, postal code and country is refused with a message asking for it. |
| Tokenization | Stripe (gateway `stripe`), with the Stripe publishable key of the current Stripe mode. |

A developer can change these with filters (`cucp_gpay_handler_config`, `cucp_gpay_tokenization_specification`). There are no dashboard fields for them.

[Google Pay: UCP payment handler](https://developers.google.com/pay/api/universal-commerce-protocol/google-pay-payment-handler)

### Stripe requirement

The **WooCommerce Stripe Gateway** plugin charges the Google Pay token. Set it up in **WooCommerce > Settings > Payments > Stripe**. Its mode must match the plugin's environment:

- **Sandbox** needs Stripe **test** mode (`pk_test_` / `sk_test_` keys).
- **Production** needs Stripe **live** mode.

A mismatch stops Google checkout (HTTP 503) until fixed. The Setup tab shows the current Stripe status.

### What happens on a decline

When the buyer's bank declines the card, or Stripe can't take the payment:

- **No money is taken**, and the unpaid order is deleted so failed attempts don't pile up.
- Google gets the checkout back with status `incomplete` and a message the buyer can act on:
  - declined by the bank: `payment_declined`, "Try a different payment method or contact your bank";
  - suspected fraud: `rejected_for_fraud`;
  - a technical failure where Stripe confirmed nothing was charged: `payment_failed`, "Try again".
- The checkout stays open, so the buyer can pay again with another card without starting over.
- The attempt is written to the log (without card or buyer details).

If the outcome is **unknown** (for example a Stripe timeout), the checkout stays locked and is checked with Stripe before any retry, so the buyer is never charged twice. Don't charge or cancel such an order by hand; see **Release stuck session** in [section 5](#5-diagnostics-and-tools).

---

## 10. Going to production

Use **[docs/production-checklist.md](production-checklist.md)**. It's the single step-by-step list for going live, and the Overview tab's **Production pre-flight** table checks most of it for you. In outline, it covers:

1. Plugin folder name.
2. Encryption key (`CUCP_ENCRYPTION_KEY`).
3. Stripe live keys.
4. Google Pay merchant ID.
5. Ship-to countries.
6. WP Rocket cache rules.
7. Server cron.
8. Firewall (Wordfence) allow rules.
9. Switching the environment to Production.
10. Post-switch checks, and how to roll back.

---

## 11. Troubleshooting

### Errors from other plugins

**Symptom:** the Overview row **Errors from other plugins** is a Notice, or Google checkouts fail with an error.

Other plugins often hook into WooCommerce orders and carts (emails, CRMs, shipping, tax). If one throws an error during a Google request, the plugin catches it, answers Google with a proper error instead of crashing, checks any payment with Stripe, and lists the error on the Overview tab with the plugin name, file and message.

**Fix:** send that information to the other plugin's developer, or check its settings. Test on staging with the other plugin turned off to confirm.

### Caching (WP Rocket, CDN, host cache)

**Symptom:** Google sees an old profile, a checkout shows another buyer's data, or changes don't appear.

**Fix:** never cache `/.well-known/ucp` or `/wp-json/ucp/...`.
- WP Rocket: **Settings > Advanced Rules > Never Cache URL(s)**: add `/.well-known/ucp` and `/wp-json/ucp/(.*)` (with the subfolder in front for a site in a subfolder), then clear the cache. The pre-flight row checks this.
- Cloudflare, Varnish, Nginx FastCGI cache or a host cache: exclude the same paths there. The plugin can't check these.

### Firewalls (Wordfence and others)

**Symptom:** Google requests get 403 or 429. **Google doesn't retry a 403 or 429 on checkout**, so one blocked request fails the buyer's checkout.

**Fix:**
- Don't put per-IP rate limits, CAPTCHAs, JavaScript challenges or country blocking on `/.well-known/ucp`, `/wp-json/ucp/v1/` and `/wp-json/ucp/v1/oauth/token`.
- Don't allowlist by IP address or by User-Agent: Google doesn't guarantee its IP addresses, and the plugin still checks the API key or OAuth token on every request.
- In Wordfence, find blocked requests in **Tools > Live Traffic**, and use **Add Param to Firewall Allowlist** for that path only.

Full Wordfence steps: [production-checklist.md, step 8](production-checklist.md#8-firewall-wordfence-allow-rules). Google's rules: [Network and WAF](https://developers.google.com/merchant/ucp/guides/overview/network-and-waf).

### Server cron

**Symptom:** order updates reach Google late, the feed is "not built recently", stuck checkouts aren't recovered, or the **Server cron** pre-flight row is a Notice.

WordPress's built-in cron only runs when someone visits the site.

**Fix:**
1. Ask the host for a server cron job every minute: `wp cron event run --due-now` (WP-CLI), or a request to `https://your-site/wp-cron.php?doing_wp_cron`.
2. Once it runs, add `define( 'DISABLE_WP_CRON', true );` to `wp-config.php`.
3. Check **WooCommerce > Status > Scheduled Actions**: pending actions in group `cucp` shouldn't pile up.

### The version doesn't change after uploading a new release

**Symptom:** you uploaded a new ZIP, but **Plugins** still shows the old version, or shows the plugin twice.

**Causes and fixes:**
- **Wrong folder name.** The production ZIP installs into `wordpress-google-ucp`. If the existing plugin is in another folder (for example `wordpress-google-ucp-main`), the upload creates a second copy. The pre-flight row **Plugin folder name** shows this. Deactivate, rename the folder by SFTP or file manager, activate again. **Never delete the plugin** to fix this ([section 12](#12-warnings)).
- **Didn't replace.** When WordPress says the plugin is already installed, choose **Replace current with uploaded**.
- **Cache.** An object cache or opcode cache may show the old version for a short time. Clear it, or ask the host.

Staging and production ZIPs use different folder names (`wordpress-google-ucp-main` for staging, `wordpress-google-ucp` for production). Upload the one built for that site. **TODO: confirm** the staging install's folder name before each staging upload.

### /.well-known/ucp returns 404

**Fix:** **Tools tab > Flush rewrite rules**. If it still fails, check that the web server passes `/.well-known/` requests to WordPress. Some hosts serve that folder themselves.

### "Google UCP is not ready" on every admin screen

No environment is chosen, or it doesn't match Stripe's mode. See **Environment** in [section 3.1](#31-setup).

### "The encryption key changed" on the Setup tab

The `CUCP_ENCRYPTION_KEY` or the WordPress salts changed, so stored secrets can't be read. Generate a new API key (and OAuth secret, if used), rotate the signing key, enter the Google webhook API key again, and update Merchant Center.

### No products are eligible

- The feed is off: turn on **Feed** (Products & feed tab).
- The **Preview** on the Products & feed tab shows "No (reason)": check the excluded types and categories, the **Google rules active** line, the product's own **Google UCP** checkbox, and any **Marked ineligible** line on its edit screen.
- The ids don't match Merchant Center: fix **ID format** / **ID source**.
- **Fulfillment** is off and the products need shipping.

---

## 12. Warnings

### Never delete the plugin

**Deleting** the plugin (Plugins > Delete) runs its uninstall routine, which **wipes all its data**:

- all settings;
- the API key, OAuth client and signing keys;
- the Google webhook API key;
- the checkout, order-update log, idempotency and OAuth token tables;
- the feed files and feed URL;
- the per-product "exclude" flags;
- its scheduled background jobs.

Only the order data on WooCommerce orders is kept. Google requests will fail until everything is set up again and Merchant Center is updated.

**Deactivating** is safe: it keeps everything.

If you really must delete and reinstall, first add this to `wp-config.php`:

```php
define( 'CUCP_KEEP_DATA_ON_UNINSTALL', true );
```

### Stripe test keys only on staging

- Staging must use **Sandbox** with Stripe **test** mode: test keys only (`pk_test_...`, `sk_test_...`) and Stripe test card tokens.
- **Never** put live Stripe keys on a staging or test site, and never use a real card there.
- Never paste any keys into tickets, chat, email or the repository.

### Set CUCP_ENCRYPTION_KEY

Without it, the plugin encrypts its secrets with a key derived from the WordPress salts. Changing the salts (a common step after a security incident) then breaks Google checkout until every key is re-created.

1. Generate at least 32 random characters (for example `openssl rand -hex 32`).
2. Add to `wp-config.php`: `define( 'CUCP_ENCRYPTION_KEY', '<your-random-value>' );`
3. Then re-create the keys, as in [production-checklist.md, step 2](production-checklist.md#2-encryption-key-cucp_encryption_key).
4. Keep the value in a password manager. Once set, **never change or remove it**.

Set it **before** you create the API key and OAuth client, so you don't have to do them twice.

---

## 13. Settings reference

Every settings-form field, with the tab it's on and the WordPress option it's stored in. A tab can hold several options (arrays); the field's key is shown after the option name. **Advanced** means the field is in the tab's collapsed Advanced section. Secrets (API key, OAuth client, webhook API key, signing keys) aren't settings fields: they're stored encrypted or hashed in the `cucp_security` and signing-key options.

| Tab | Field | Option name | Default |
|---|---|---|---|
| Setup | Environment | `cucp_general[environment]` | empty (not chosen) |
| Setup | Merchant Center account ID | `cucp_general[partner_id]` | empty |
| Setup | Google Pay merchant ID | `cucp_payments[gpay_merchant_id]` | empty |
| Setup | Ship to countries | `cucp_checkout[allowed_countries]` | none (WooCommerce shipping countries) |
| Setup | Privacy policy URL | `cucp_checkout[privacy_policy_url]` | WordPress privacy page at activation |
| Setup | Terms of service URL | `cucp_checkout[terms_of_service_url]` | empty (WooCommerce terms page) |
| Setup (staging build only) | Sandbox mode | `cucp_payments[sandbox_mode]` | `no` |
| Setup, Advanced | UCP version | `cucp_general[ucp_version]` | `2026-04-08` (read-only) |
| Setup, Advanced | Profile cache (seconds) | `cucp_general[profile_cache_seconds]` | 3600 |
| Setup, Advanced | Platform version check | `cucp_general[agent_profile_check]` | `when_sent` |
| Setup, Advanced | Trusted platform hosts | `cucp_general[agent_profile_hosts]` | `ucp.goog, *.ucp.goog, google.com, *.google.com, *.googleapis.com` |
| Setup, Advanced | Require Idempotency-Key | `cucp_general[idempotency_required]` | `no` |
| Setup, Advanced | Fulfillment | `cucp_capabilities[cap_fulfillment]` | `yes` |
| Setup, Advanced | Discounts | `cucp_capabilities[cap_discount]` | `yes` |
| Setup, Advanced | Order webhooks | `cucp_capabilities[cap_order]` | `yes` (locked on in the production build) |
| Setup, Advanced | Session lifetime (hours) | `cucp_checkout[session_ttl_hours]` | 24 |
| Setup, Advanced | Complete lock timeout (seconds) | `cucp_checkout[complete_lock_timeout]` | 180 |
| Setup, Advanced | Access token lifetime (seconds) | `cucp_auth[oauth_token_lifetime]` | 3600 |
| Setup, Advanced | Request signature verification | `cucp_auth[signature_verification]` | `off` |
| Products & feed | ID format | `cucp_products[item_id_format]` | `{id}` |
| Products & feed (not shown; listed as **Google rules active**) | Ineligible categories (Google) | `cucp_products[exclusion_rules]` | none |
| Products & feed | Feed | `cucp_feed[feed_enabled]` | `no` |
| Products & feed, Advanced | ID source | `cucp_products[product_id_mapping]` | `format` |
| Products & feed, Advanced | Custom meta key | `cucp_products[custom_meta_field]` | empty |
| Products & feed, Advanced | Excluded product types | `cucp_products[excluded_product_types]` | grouped, external, subscription, variable-subscription, booking, accommodation-booking |
| Products & feed, Advanced | Excluded categories | `cucp_products[excluded_categories]` | none |
| Products & feed, Advanced | Format | `cucp_feed[feed_format]` | `tsv` |
| Products & feed, Advanced | variant_option | `cucp_feed[feed_variant_options]` | `yes` |
| Products & feed, Advanced | item_group_id / item_group_title | `cucp_feed[feed_item_group]` | `yes` |
| Products & feed, Advanced | cart_eligibility | `cucp_feed[feed_cart_eligibility]` | `true` |
| Products & feed, Advanced | Prices | `cucp_feed[feed_price]` | `no` |
| Products & feed, Advanced | Rebuild every (hours) | `cucp_feed[feed_interval_hours]` | 24 |
| Orders & logs | Tracking URL per carrier | `cucp_webhooks[tracking_url_templates]` | UPS, USPS, FedEx, DHL templates |
| Orders & logs, Advanced | Order webhook URL | `cucp_webhooks[webhook_url]` | empty (Google's endpoint) |
| Orders & logs, Advanced | Retry for (hours) | `cucp_webhooks[webhook_retry_hours]` | 24 |
| Orders & logs, Advanced | Events | `cucp_webhooks[webhook_events]` | cancellation, refund, return, dispute |
| Orders & logs, Advanced | Debug logging | `cucp_logs[debug_logging]` | `no` in the production build, `yes` in the staging build |
| Orders & logs, Advanced | Data retention (days) | `cucp_logs[log_retention_days]` | 30 |
| Overview | Merchant Center setup checklist | `cucp_mc_checklist` | nothing ticked |

`wp-config.php` constants:

| Constant | Purpose |
|---|---|
| `CUCP_ENCRYPTION_KEY` | Encryption key for stored secrets (at least 32 characters). |
| `CUCP_API_KEY` | The API key, instead of generating one in the dashboard (at least 32 characters). |
| `CUCP_OAUTH_CLIENT_ID`, `CUCP_OAUTH_CLIENT_SECRET` | The OAuth client, instead of creating one in the dashboard (secret at least 32 characters). |
| `CUCP_WEBHOOK_API_KEY` | The Google webhook API key, instead of the form on the Setup tab. |
| `CUCP_KEEP_DATA_ON_UNINSTALL` | Keep all plugin data when the plugin is deleted. |
| `CUCP_OPENSSL_CONFIG` | Path to `openssl.cnf`, for Windows servers where OpenSSL can't find it. |
| `DISABLE_WP_CRON` | WordPress constant: set once a server cron runs. |
