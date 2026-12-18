# AGENTS.md: UCP for WooCommerce plugin

Standing instructions for any AI coding agent working in this repo.
Claude Code reads `CLAUDE.md`, so create one containing `@AGENTS.md` (or symlink it).

## Project

A custom WooCommerce plugin that implements Google's Universal Commerce
Protocol (UCP), for Google only (Gemini / Google AI Mode via Merchant Center). It lets AI agents (Google AI Mode, Gemini, other UCP
platforms) discover products and complete purchases. The store stays the
merchant of record. The plugin is an adapter between UCP payloads and
WooCommerce.

- Plugin: `wordpress-google-ucp/` (main file `coalition-google-ucp.php`)
- Target UCP version: `2026-04-08` (also track `2026-08-25` / latest for differences)
- Minimum PHP / WP / WC: PHP 8.2 · WordPress 6.5 · WooCommerce 11.0
  (WooCommerce 11.0 because the WooCommerce Stripe Gateway used for Google Pay requires 11.x)
  (develop and test on PHP 8.4; the minimum is planned to rise to PHP 8.3 in early 2027)
- Prefix: `cucp` (tables `wp_cucp_*`, e.g. `wp_cucp_sessions`; options, hooks and
  transients `cucp_*`; constants `CUCP_*`; namespace `Coalition\GoogleUCP`)
- Text domain: `coalition-google-ucp`
- Progress tracker: `docs/ucp-status.md` (single source of truth)
- Requirements and reference URLs per area: `UCP_AUDIT_PROMPT.md`

## Scope

Google UCP only. Follow ucp.dev only where Google's docs at
developers.google.com/merchant/ucp require it.

- **In scope:** `/.well-known/ucp` profile, native checkout (create, get, update,
  complete, cancel), fulfillment, promo codes/discounts, order lifecycle webhooks,
  Google's authentication and RFC 9421 signing, Google error codes, Google Pay
  payment handler, Merchant Center supplementary feed, SLOs, and admin settings
  for all of these.
- **Out of scope** (remove from profile and settings, don't build): catalog, AP2
  mandates, MCP, A2A, identity linking, loyalty, cart, unless Google's docs say one
  is required for checkout.

## Golden rules

1. **Spec first.** Before working on an area, open its reference URLs in
   `UCP_AUDIT_PROMPT.md` for the target version. Do not rely on memory: UCP
   changes often. Cite the URL in the PR/commit notes.
2. **One item at a time.** Take one row from `docs/ucp-status.md`, finish it
   (code + tests + docs), then stop and report. Do not start the next item
   until asked.
3. **Ask, don't guess,** when the spec is unclear, versions conflict, or a
   change affects payments, orders, or stored data.
4. **Never trust the agent.** Recalculate prices, totals, tax, shipping and
   stock from WooCommerce on every request.
5. **No hardcoding.** Anything a merchant might change goes into a setting,
   in the right dashboard section, with a safe default.
6. **Don't break existing behavior.** Run the full test suite before you
   call any work done.

## Development flow (per item)

1. **Pick:** choose the next row in `docs/ucp-status.md` (must-have items first).
2. **Research:** read the reference URLs for that area and note the exact
   requirements (fields, status codes, headers, limits).
3. **Plan:** write a short plan: files to change, data/schema changes,
   settings to add, tests to write. Wait for approval if it touches payments,
   orders, DB schema, or security.
4. **Test first, where practical:** write failing PHPUnit tests from the spec.
5. **Implement:** keep the code small and focused. Follow the architecture below.
6. **Verify:**
   - `composer test` (PHPUnit / WP_UnitTestCase; needs the `ucp_test` database, see Testing)
   - `composer lint` (PHPCS with WordPress Coding Standards)
   - `composer analyse` (PHPStan; new problems fail, old ones are in `phpstan-baseline.neon`)
   - optional: `composer test:coverage` (needs Xdebug; the other scripts switch Xdebug off)
   - ucp-schema validation on the profile and responses
   - conformance suite against local/staging, if endpoints changed
7. **Document:** update `docs/ucp-status.md` (status, file:line, reference),
   `CHANGELOG.md`, and the settings help text.
8. **Report:** summarize what changed, the test results, and any open
   questions. Then stop.

## Definition of done

- Matches the spec for the target version, with the reference cited
- Unit/integration tests added and passing; lint and static analysis clean
- Configurable in the dashboard, where it makes sense
- Security checklist passed (below), except inbound RFC 9421 signature verification
  (see the note below)
- `docs/ucp-status.md` and `CHANGELOG.md` updated

Inbound RFC 9421 verification is **deferred post-launch** (decision 2026-12-18, see
`docs/ucp-status.md` section 5): Google lists request signing as optional and the launch
authentication is the `X-API-Key` header. Until it is built, a change is not blocked by that
checklist item, but it must not make it harder to add (keep auth in `Auth::validate_rest_request`).

## Architecture

```
coalition-google-ucp.php        bootstrap, constants, autoloader, Plugin coordinator
includes/
  class-activator.php           tables, rewrite rules, default options
  class-discovery.php           /.well-known/ucp rewrite + profile builder
  class-auth.php                request auth, signing keys (JWK), RFC 9421 (to build)
  class-rest-api.php            REST routes (thin: validate → call manager → respond)
  class-session-manager.php     sessions, line items, totals, fulfillment, state machine
  class-payment-handler.php     gateway adapters, order creation
  class-order-webhooks.php      signed order events via Action Scheduler
  class-logger.php              WooCommerce logger wrapper
  (new classes go here as class-<kebab-name>.php; the autoloader in the main file
   maps Coalition\GoogleUCP\SomeName to includes/class-some-name.php, and
   Coalition\GoogleUCP\Admin\X to admin/class-x.php)
admin/                          settings page, diagnostics
tests/phpunit/                  PHPUnit tests (test-*.php) + shared base case and fakes
tests/bootstrap.php             loads WordPress (wp-phpunit), WooCommerce and the plugin
tests/wp-tests-config.php       test DB config (name must end with _test)
docs/                           ucp-status.md, architecture notes
```

- Keep business logic out of REST controllers; the REST class validates and delegates.
- Payloads are built by versioned serializers, one per spec version (to build).
- Use WooCommerce CRUD APIs only; no direct post/postmeta queries for orders (HPOS).
- Background work (webhooks, feed regeneration) runs through Action Scheduler.

## Coding standards

- PHP: the plugin's own autoloader (see main file), strict types, typed properties.
  Composer is only used for dev tooling (PHPUnit, PHPCS, PHPStan) once added.
- WordPress Coding Standards (PHPCS); PHPStan at the agreed level.
- Prefix every hook, option, table, and transient with `cucp_`
  (constants: `CUCP_`; classes: namespace `Coalition\GoogleUCP`).
- All user-facing strings translatable with the text domain `coalition-google-ucp`.
- Keep functions small; add docblocks to public methods.

## Testing

- `composer install`, then `composer test`. Real WordPress + WooCommerce + the plugin, in the
  dedicated database `ucp_test` (the site database is never used; the suite drops all tables).
- Create it once: `CREATE DATABASE ucp_test CHARACTER SET utf8mb4;` on the same MySQL server as the site.
- Run one suite at a time: two runs (e.g. `composer test` and `composer test:coverage`) share `ucp_test` and break each other's tests.
- Windows (XAMPP/WAMP): if OpenSSL cannot find `openssl.cnf`, key generation fails. The test
  bootstrap finds it automatically; on a real Windows host define `CUCP_OPENSSL_CONFIG` in wp-config.php.
- Tests extend `Cucp_Test_Case` (helpers: settings, fake gateways, real REST dispatch). Add REST-level
  tests for every endpoint change; do not mock WooCommerce.
- Stripe: `composer test` uses offline stubs of the WooCommerce Stripe Gateway classes
  (`tests/phpunit/stubs/`). Real Stripe TEST mode only on demand:
  `CUCP_STRIPE_TEST_SK=sk_test_... CUCP_STRIPE_TEST_PK=pk_test_... composer test:stripe-live`
  (group `stripe-live`; live keys are refused; never commit keys).
- Lint and static-analysis debt is tracked in `.phpcs.xml.dist` and `phpstan-baseline.neon`:
  do not add to the baseline; fix new findings.

## Security checklist (every change)

- Inbound UCP requests: authenticated (`X-API-Key`, HTTPS outside localhost),
  Idempotency-Key handled on POST/PUT. RFC 9421 signature (ES256 baseline) and
  Content-Digest verification: deferred post-launch (see Definition of done)
- Admin: `manage_woocommerce` capability check, nonce, sanitized input,
  escaped output
- Secrets: never logged, encrypted at rest or kept in wp-config constants,
  masked in the UI
- Private signing keys are never exposed in the UI, API, or logs
- Logs mask PII (names, emails, addresses, phones, tokens)
- No raw card data stored or logged; only gateway tokens
- SQL via `$wpdb->prepare()`; no `eval`; no remote code includes

## Settings structure (dashboard tabs)

Overview · General · Capabilities (checkout, fulfillment, discount, order only) ·
Products & eligibility · Checkout · Payments · Security · Webhooks ·
Merchant Center feed · Logs & debugging · Tools

One option group per tab. Each field gets a sanitize callback, a default,
and help text linking to its reference URL.

## Don'ts

- Don't edit WooCommerce core or other plugins.
- Don't change the DB schema without a migration and a version bump.
- Don't commit secrets, keys, or `.env` files.
- Don't mark an item done in `docs/ucp-status.md` without passing tests.
- Don't push, deploy, or run destructive commands unless asked.

## Commits

- Every commit is authored by the repo owner's own git account only (the configured
  `git config user.name` / `user.email`). Don't change the author or committer.
- No AI attribution anywhere: no `Co-Authored-By: Claude` (or any AI co-author) trailer,
  no "Generated with Claude Code" line, and no similar note in commit messages, PR
  bodies or docs.

## Status tracker format (`docs/ucp-status.md`)

| Area | Requirement | Status | Evidence (file:line) | Reference URL | Notes |
|------|-------------|--------|----------------------|---------------|-------|

Status values: Done · Partial · Missing · Wrong · Blocked
