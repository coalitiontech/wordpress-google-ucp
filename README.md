# Coalition Google UCP for WooCommerce

A custom WordPress plugin that integrates Google Universal Commerce
Protocol (UCP) with WooCommerce for AI-driven checkout and order management.

## Features

- UCP discovery profile
- Checkout session management
- Google Pay and Stripe payment integration
- Shipping and tax calculations
- API authentication
- RSA key generation and webhook signing
- Order lifecycle webhooks
- Automatic webhook retries
- WooCommerce HPOS compatibility
- Admin settings and diagnostics
- Sandbox and Production environments

## Requirements

- PHP 8.2+ (developed and tested on 8.4)
- WordPress 6.5+
- WooCommerce 11.0+ (required by the WooCommerce Stripe Gateway, which charges Google Pay)
- WooCommerce Stripe Gateway (connected; test or live keys)
- WooCommerce Stripe Payment Gateway
- OpenSSL, JSON and mbstring PHP extensions
- HTTPS for production

## Installation

1. Clone or download the repository.
2. Place the plugin folder in `/wp-content/plugins/`.
3. Activate the plugin from WordPress Admin > Plugins.
4. Navigate to WooCommerce > Google UCP.

## Configuration

Configure the following settings:

- Environment (Sandbox or Production)
- UCP Protocol Version (2026-04-08)
- Google Partner ID
- API key (Security tab; sent by Google in the `X-API-Key` header, stored as a hash, shown once)
- Google Pay Merchant ID
- Session expiration
- Privacy Policy URL
- Terms of Service URL

Save the settings.

## Discovery Endpoint

```
https://yourdomain.com/.well-known/ucp
```

Alternative REST endpoint:

```
https://yourdomain.com/wp-json/ucp/v1/discovery
```

Server rewrite configuration may be required for the
`.well-known/ucp` endpoint.

## API Endpoints

Base URL: `/wp-json/ucp/v1`

| Method | Endpoint | Description |
|---|---|---|
| GET | /discovery | Discovery profile |
| POST | /checkout-sessions | Create session |
| GET | /checkout-sessions/{id} | Retrieve session |
| PATCH | /checkout-sessions/{id} | Update session |
| POST | /checkout-sessions/{id}/complete | Complete checkout |
| POST | /checkout-sessions/{id}/cancel | Cancel checkout |

Checkout endpoints require the `X-API-Key` header (Google UCP API-key authentication). The old `Authorization: Bearer <key>` form is no longer accepted.

## Plugin Structure

```
coalition-google-ucp/
├── admin/
├── includes/
├── tests/
├── coalition-google-ucp.php
└── README.md
```

## Testing

```bash
composer install
composer test      # PHPUnit + WP_UnitTestCase (needs the ucp_test database, see AGENTS.md)
composer lint      # PHPCS (WordPress Coding Standards)
composer analyse   # PHPStan
composer test:coverage   # coverage report (needs Xdebug)
```

End-to-end checkout and payment processing should be verified
in the sandbox environment.
