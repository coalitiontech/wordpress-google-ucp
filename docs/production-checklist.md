# Production checklist: going live with Google UCP

Follow these steps in order on the production site, then switch the environment and run the post-switch checks.
The Overview tab's **Production pre-flight** table checks most of them for you (version 1.1.7 and later). Every row should be Pass before you switch, apart from "Environment and Stripe mode", which only passes after the switch.

You need:
- WordPress admin access with the `manage_woocommerce` capability.
- Access to `wp-config.php` (SFTP or the host's file manager).
- The Stripe account owner, for the live keys.
- The Google Pay & Wallet Console and Merchant Center accounts.
- The host, for the server cron and the firewall.

Do the switch (step 9) at a quiet time. Between the Stripe change and the environment change, the UCP endpoints answer 503.

---

## 1. Plugin folder name

The plugin must be installed in `wp-content/plugins/wordpress-google-ucp`. Production release ZIPs use this folder. If the folder has another name (for example `wordpress-google-ucp-main` from a GitHub download), uploading a release ZIP installs a second copy instead of updating the plugin.

To rename it:
1. **Plugins:** deactivate "Coalition Google UCP".
2. Rename the folder to `wordpress-google-ucp` with the file manager or SFTP.
3. **Plugins:** activate it again. WordPress drops it from the active plugins when the folder changes.

Settings, keys, tables and sessions are kept: deactivating only flushes the rewrite rules.

**Never delete the plugin to do this.** Deleting runs `uninstall.php`, which removes every plugin setting, the API key, the OAuth client, the signing keys and the plugin's tables. Order data is kept. If you must delete it, first add `define( 'CUCP_KEEP_DATA_ON_UNINSTALL', true );` to `wp-config.php`.

Pre-flight row: **Plugin folder name**.

## 2. Encryption key (`CUCP_ENCRYPTION_KEY`)

The plugin encrypts the following:
- the signing key;
- the Google webhook API key;
- checkout sessions;
- stored idempotent responses.

It also hashes the API key and the OAuth secret with this key. Without `CUCP_ENCRYPTION_KEY`, the key is derived from the WordPress salts. Changing the salts, a common step after a security incident, then makes all of these unreadable, and Google requests fail.

1. Generate at least 32 random characters, for example `openssl rand -hex 32`.
2. Add this line to `wp-config.php`, above `/* That's all, stop editing! */`:
   ```php
   define( 'CUCP_ENCRYPTION_KEY', 'paste-the-random-value-here' );
   ```
   Keep the value in your password manager. Never commit it or send it by email.
3. Adding the key changes the encryption key. **Security tab:** a red notice says the encryption key changed. Then:
   - **Security tab:** select **Rotate API key** and **Rotate client secret** (if OAuth is used), then **Rotate signing key**.
   - **Webhooks tab:** enter the Google webhook API key again.
   - **Merchant Center:** enter the new API key or OAuth client secret.
   - Open checkout sessions are lost. That's harmless before go-live.
4. **Overview tab:** "Secrets encryption key" and the pre-flight row should both be Pass.

Do this before go-live. Once the key is set, never change or remove it. If you do, repeat step 3.

Pre-flight row: **Encryption key (CUCP_ENCRYPTION_KEY)**.

## 3. Stripe live keys

Google Pay tokens are charged through the WooCommerce Stripe Gateway. Production needs it in **live** mode.

1. **WooCommerce > Settings > Payments > Stripe:** connect the merchant's live Stripe account, or enter the live publishable key (`pk_live_...`) and secret key (`sk_live_...`). The Stripe account owner does this. Never paste live keys into tickets, chat or the repository.
2. Don't turn test mode off yet. Step 9 switches the Stripe mode and the UCP environment together.
3. In the Stripe Dashboard (live mode), check that the account can accept card payments and that payouts are set up.

## 4. Google Pay merchant ID

Google Pay needs a merchant ID with production access in the PRODUCTION environment. Without it, buyers cannot pay.

1. In the Google Pay & Wallet Console (pay.google.com/business/console), complete the business profile and request production access for the Google Pay API.
2. Copy the **Merchant ID**.
3. **Payments tab:** paste it into **Google Pay merchant ID** and save.

Pre-flight row: **Google Pay merchant ID** (Fail in Production while it is empty).

## 5. Ship-to countries

Google UCP checkout serves buyers in the United States. Every country the store ships to must have working shipping rates and tax. Limit Google checkout to the US in one of these two ways:
- **Checkout tab > Ship to countries:** United States. This limits Google checkout only; the website keeps its own countries.
- **WooCommerce > Settings > General > Shipping location(s):** "Ship to specific countries only", with United States. This limits the whole store.

Then check that a US address gets the expected shipping options and tax, for example with a Sandbox checkout on staging.

Pre-flight row: **Ship-to countries**.

## 6. WP Rocket cache rules

Skip this step if WP Rocket isn't installed. A cached UCP response can give Google an old profile, or another buyer's checkout.

1. **WP Rocket > Settings > Advanced Rules > Never Cache URL(s):** add these two lines:
   ```
   /.well-known/ucp
   /wp-json/ucp/(.*)
   ```
   For a site in a subfolder, add the subfolder in front, for example `/shop/.well-known/ucp`.
2. Save, then **WP Rocket > Dashboard > Clear and preload cache**.
3. If a CDN or a host-level page cache (Cloudflare, Varnish, Nginx FastCGI cache) sits in front of the site, exclude the same paths there.

Pre-flight row: **WP Rocket cache exclusions** (Fail in Production when the paths are not excluded).

## 7. Server cron

These jobs run through WP-Cron and Action Scheduler:
- order updates to Google (created, shipped, delivered, canceled, refunded);
- the Stripe order details;
- the Merchant Center feed;
- stuck-checkout recovery;
- data retention.

WP-Cron only runs when someone visits the site, so at quiet times these jobs are late.

1. Ask the host for a server cron job that runs every minute. Use one of these:
   ```
   * * * * * cd /path/to/site && wp cron event run --due-now >/dev/null 2>&1
   ```
   or
   ```
   * * * * * curl -s https://www.example.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1
   ```
2. Once it runs, add this line to `wp-config.php`:
   ```php
   define( 'DISABLE_WP_CRON', true );
   ```
3. After 15 minutes, check the Overview tab. If events are more than 15 minutes late, the pre-flight row says the server cron does not seem to run.
4. **WooCommerce > Status > Scheduled Actions:** pending actions in group `cucp` should not pile up.

Pre-flight row: **Server cron**.

## 8. Firewall: Wordfence allow rules

Google's rules are in its Network and WAF guide: https://developers.google.com/merchant/ucp/guides/overview/network-and-waf

The parts that matter for Wordfence:
- **Google does not retry a 403 or 429** on checkout calls. One blocked request fails the buyer's checkout.
- **Don't allowlist by IP address.** Google doesn't guarantee static source IPs. Don't use the Googlebot or crawler IP lists either: they do not apply to UCP. UCP traffic comes from Google's own network (AS15169), and Wordfence can't match on that.
- **Don't allowlist by User-Agent alone.** That applies to `Google-Shopping-Merchant-Integration`, `Google/UCP*` and `Google-UCP-Prober/1.0`, and to the `UCP-Agent` header.
- **Do** keep exemptions limited to the UCP paths. Each of them is still authenticated by the plugin: the X-API-Key or OAuth token, and the optional request signature.
- **Don't** put per-IP rate limits, CAPTCHAs, JavaScript challenges or geo-blocking on these paths:
  - `/.well-known/ucp`
  - `/wp-json/ucp/v1/` (checkout sessions)
  - `/wp-json/ucp/v1/oauth/token`

In Wordfence:

> Menu names below are from Wordfence 7/8. Wordfence's help site could not be read while this was written, so check the names against the installed version.

1. **Rate limiting** (Wordfence > Firewall > All Firewall Options > Rate Limiting). These limits apply per IP to every request, including the REST API, and have no per-path exemption.
   - Set **If anyone's requests exceed** high enough for Google's checkout traffic (for example 960 per minute), or **Unlimited**, with the action **throttle** rather than block.
   - "Verified Google crawlers have unlimited access" covers Googlebot, not UCP.
2. **Country blocking** (Premium, Wordfence > Firewall > Blocking). Google requests can come from data centers in any country. If country blocking is on for "the rest of the site", it can block Google checkout. Keep it to the login form only, or turn it off.
3. **Web Application Firewall.** Google's JSON requests should not trigger firewall rules. If one does:
   - Find it in **Wordfence > Tools > Live Traffic**: a 403 on `/wp-json/ucp/...` or `/.well-known/ucp`.
   - Use **Add Param to Firewall Allowlist** on that entry. This allowlists only that path and parameter.
   - Don't add Google IP addresses to "Allowlisted IP addresses that bypass all rules".
4. **Brute force and login security** settings only cover the login form; they don't affect UCP.
5. Leave **Learning mode** off on production. Use it only on staging, if needed.

**Other firewalls** (Cloudflare, Sucuri, the host's WAF) need the same rules: exempt the paths above from bot fights, challenges, per-IP rate limits and geo-blocking, and don't cache them.

## 9. Switch the environment to Production

Do this at a quiet time. The endpoints answer 503 for the minute between the two changes.

1. Check the **Production pre-flight** table: everything is Pass apart from "Environment and Stripe mode".
2. **WooCommerce > Settings > Payments > Stripe:** turn test mode off (live mode) and save.
3. **General tab > Environment:** choose **Production** and save. The plugin refuses Production while Stripe is still in test mode. When it saves, it also turns simulated payments off and warns if the Google Pay merchant ID or the Merchant Center account ID is missing.
4. In Merchant Center, set the UCP integration to production, as Google's onboarding says.

## 10. Post-switch checks

1. **Overview tab:** every Production pre-flight row and health check is Pass. Notices are understood and accepted.
2. Open `https://www.example.com/.well-known/ucp` in a browser and check:
   - the Google Pay handler shows `"environment": "PRODUCTION"`;
   - the publishable key starts with `pk_live_`;
   - the merchant ID is the one from step 4;
   - `allowed_auth_methods` is `["PAN_ONLY"]`.
3. Run the Merchant Center UCP validation (integration hub) against the production endpoint.
4. Optional, with the owner's agreement: place one small real order through Google checkout with the owner's own card, then refund it in WooCommerce. Check that:
   - the order shows the origin "Google UCP";
   - the Stripe payment has the "Google UCP order #..." description (added in the background within a few minutes);
   - the order emails arrive;
   - **Logs & debugging:** the order webhooks were delivered.
5. Watch **Logs & debugging** and **Wordfence > Tools > Live Traffic** for 403, 429 and 5xx responses on UCP paths during the first days.

---

## Rollback

**Stop Google checkout quickly.** Turn the store's UCP checkout off in Merchant Center. Google stops sending buyers; the website is not affected.

**Back to Sandbox (test payments).**
1. **WooCommerce > Settings > Payments > Stripe:** turn test mode on and save. The UCP endpoints answer 503 until the next step.
2. **General tab > Environment:** choose **Sandbox** and save.

Live orders already placed stay in WooCommerce and Stripe. Refund or cancel them there as usual; order updates to Google keep working.

**Previous plugin version.**
1. **Plugins > Add New > Upload Plugin:** upload the previous release ZIP. It must have the same top folder, `wordpress-google-ucp`.
2. Choose **Replace current with uploaded**.

Settings, keys and sessions are kept. Version 1.1.7 changes no database tables, so 1.1.6 runs on the same data. Never delete the plugin to downgrade (see step 1).

**wp-config.php changes.**
- `DISABLE_WP_CRON` can be removed at any time; WP-Cron takes over again.
- **Don't remove `CUCP_ENCRYPTION_KEY`.** Removing or changing it makes the stored secrets unreadable. If it happens, repeat step 2.3.

**WP Rocket and firewall rules.** Leave them in place: they are harmless in Sandbox.
